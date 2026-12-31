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
use Smarty\Smarty;
use Phlix\Media\Library\LibraryManager;
use Phlix\Stats\StatsCollector;
use Workerman\MySQL\Connection;

/**
 * NewsletterGenerator generates weekly newsletter email content for users.
 *
 * This class aggregates watch statistics, new media items, and top media
 * into a personalized HTML email using Smarty templates.
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Generates weekly newsletter email content
 */
class NewsletterGenerator
{
    /** Default subject line — the single source for config merge and SRV-M11 fallback. */
    private const DEFAULT_SUBJECT = 'Your Phlix Weekly Watch Report';

    /** @var StatsCollector Statistics collector for watch data */
    private StatsCollector $stats;

    /** @var LibraryManager Media library manager */
    private LibraryManager $library;

    /** @var Connection Database connection */
    private Connection $db;

    /** @var string Smarty template directory path */
    private string $templateDir;

    /** @var array<string, mixed> Newsletter configuration */
    private array $config;

    /**
     * Create a new NewsletterGenerator instance.
     *
     * @param StatsCollector $stats Statistics collector service
     * @param LibraryManager $library Library manager service
     * @param Connection $db Database connection
     * @param string $templateDir Smarty template directory path
     * @param array<string, mixed> $config Newsletter configuration array
     */
    public function __construct(
        StatsCollector $stats,
        LibraryManager $library,
        Connection $db,
        string $templateDir,
        array $config = []
    ) {
        $this->stats = $stats;
        $this->library = $library;
        $this->db = $db;
        $this->templateDir = $templateDir;
        $this->config = array_merge([
            'active_user_days' => 30,
            'top_media_limit' => 5,
            'subject_template' => self::DEFAULT_SUBJECT,
            // No placeholder default (phlix-server-once-106): this key was
            // never read on this side — a sender address is resolved solely by
            // NewsletterSender::configuredFromEmail(), which refuses an unset
            // one (platform-051). Mirroring that null default here so no
            // address nobody controls survives in src/.
            'from_email' => null,
            'from_name' => 'Phlix Media Server',
            'base_url' => '',
        ], $config);
    }

    /**
     * Resolve the absolute base URL the newsletter's links are rendered against.
     *
     * M-SERVER-02: the template used to ship literal `href="#"` anchors, so
     * every mailed button — including a fake "Unsubscribe" — went out dead.
     * Links now render only when the deployment provides a public base URL
     * (newsletter.base_url, falling back to hub.public_url at the wiring
     * site); an empty/foreign value means the template omits the anchors
     * entirely rather than linking nowhere.
     *
     * @return string Absolute http(s) origin without a trailing slash, '' = no links
     */
    private function resolveLinksBase(): string
    {
        $base = $this->config['base_url'] ?? '';
        if (!is_string($base)) {
            return '';
        }

        $base = rtrim(trim($base), '/');

        return preg_match('#^https?://#i', $base) === 1 ? $base : '';
    }

    /**
     * Get the stats collector instance.
     *
     * Exposed for testing and external access to statistics data.
     * Note: Internal implementation queries DB directly for per-user
     * per-week stats rather than using the collector's aggregated methods.
     *
     * @return StatsCollector
     */
    public function getStatsCollector(): StatsCollector
    {
        return $this->stats;
    }

    /**
     * Get the library manager instance.
     *
     * Exposed for testing and external access to library operations.
     *
     * @return LibraryManager
     */
    public function getLibraryManager(): LibraryManager
    {
        return $this->library;
    }

    /**
     * Generate email content for a specific user and week.
     *
     * @param string $userId User UUID to generate newsletter for
     * @param DateTimeInterface $weekStart Start date of the week to report on
     *
     * @return array{
     *     subject: string,
     *     html_body: string,
     *     plain_text: string,
     *     week_watch_time_minutes: int,
     *     new_items_count: int,
     *     top_media: array<int, array{
     *         media_item_id: string,
     *         name: string,
     *         poster_initial: string,
     *         poster_url: string|null,
     *         play_count: int
     *     }>
     * }
     */
    public function generateForUser(string $userId, DateTimeInterface $weekStart): array
    {
        $weekEnd = clone $weekStart;
        if ($weekEnd instanceof \DateTime) {
            $weekEnd->modify('+7 days');
        }

        $watchTimeMinutes = $this->getUserWatchTimeMinutes($userId, $weekStart, $weekEnd);
        $newItemsCount = $this->getNewItemsCount($weekStart);
        $topMedia = $this->getTopMedia($userId, $weekStart, $weekEnd);

        $smarty = $this->createSmarty();
        $smarty->assign([
            'week_start' => $weekStart->format('M j, Y'),
            'week_end' => $weekEnd->format('M j, Y'),
            'week_watch_time_minutes' => $watchTimeMinutes,
            'week_watch_time_hours' => round($watchTimeMinutes / 60, 1),
            'new_items_count' => $newItemsCount,
            'top_media' => $topMedia,
            'user_id' => $userId,
            'year' => (int) date('Y'),
            'links_base' => $this->resolveLinksBase(),
        ]);

        $subject = $this->renderSubject($smarty);
        // SH-014 (review server__fedev #6): the template's <title>/<h1>
        // print {$subject}, which used to be never assigned — the body always
        // shipped the default while the envelope carried the custom subject.
        // Assign before fetch; the template html-escapes both sites.
        $smarty->assign('subject', $subject);
        $htmlBody = $smarty->fetch('emails/newsletter.tpl');

        return [
            'subject' => $subject,
            'html_body' => $htmlBody,
            'plain_text' => $this->generatePlainText($watchTimeMinutes, $newItemsCount, $topMedia),
            'week_watch_time_minutes' => $watchTimeMinutes,
            'new_items_count' => $newItemsCount,
            'top_media' => $topMedia,
        ];
    }

    /**
     * Get list of user IDs eligible for newsletter delivery.
     *
     * Returns users who have logged in within the configured active period.
     *
     * @return array<int, string> Array of user UUIDs
     */
    public function getRecipientUserIds(): array
    {
        $activeDays = $this->config['active_user_days'] ?? 30;

        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT DISTINCT user_id
             FROM stats_user_activity
             WHERE activity_type = 'login'
               AND occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             ORDER BY user_id",
            [$activeDays]
        );

        return array_map(function (array $row): string {
            $userId = $row['user_id'] ?? null;
            return is_string($userId) || is_numeric($userId) ? (string) $userId : '';
        }, $rows);
    }

    /**
     * Get total watch time in minutes for a user in a date range.
     *
     * @param string $userId User UUID
     * @param DateTimeInterface $from Start date
     * @param DateTimeInterface $to End date
     *
     * @return int Total watch time in minutes
     */
    private function getUserWatchTimeMinutes(
        string $userId,
        DateTimeInterface $from,
        DateTimeInterface $to
    ): int {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT COALESCE(SUM(duration_seconds), 0) AS total_seconds
             FROM stats_playback_events
             WHERE user_id = ?
               AND started_at >= ?
               AND started_at <= ?",
            [$userId, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]
        );

        $totalSeconds = 0;
        if (isset($rows[0]['total_seconds']) && is_numeric($rows[0]['total_seconds'])) {
            $totalSeconds = (int) $rows[0]['total_seconds'];
        }
        return (int) ceil($totalSeconds / 60);
    }

    /**
     * Get count of new media items added since a date.
     *
     * @param DateTimeInterface $since Count items added after this date
     *
     * @return int Number of new items
     */
    private function getNewItemsCount(DateTimeInterface $since): int
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT COUNT(*) AS item_count
             FROM media_items
             WHERE created_at >= ?
               AND library_id IS NOT NULL",
            [$since->format('Y-m-d H:i:s')]
        );

        $count = 0;
        if (isset($rows[0]['item_count']) && is_numeric($rows[0]['item_count'])) {
            $count = (int) $rows[0]['item_count'];
        }
        return $count;
    }

    /**
     * Get top media items for a user in a date range.
     *
     * @param string $userId User UUID
     * @param DateTimeInterface $from Start date
     * @param DateTimeInterface $to End date
     *
     * @return array<int, array{
     *     media_item_id: string,
     *     name: string,
     *     poster_initial: string,
     *     poster_url: string|null,
     *     play_count: int
     * }>
     */
    private function getTopMedia(
        string $userId,
        DateTimeInterface $from,
        DateTimeInterface $to
    ): array {
        $limit = $this->config['top_media_limit'] ?? 5;

        // S220 — the S14 HIDE decision, finished on this missed surface. This
        // query used `LEFT JOIN media_items` + `COALESCE(m.name, 'Unknown')`, so a
        // deleted item's historical plays rendered as a literal "Unknown" row in
        // the newsletter — the exact placeholder S14 rejected for the dashboard
        // cards. INNER JOIN drops orphaned events at the query level; the
        // consumer-side null-skip below is the same TOCTOU defense-in-depth the
        // S14 guards use (a row cannot appear between JOIN and map either way).
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT
                 p.media_item_id,
                 m.name AS name,
                 COALESCE(JSON_UNQUOTE(JSON_EXTRACT(m.metadata_json, '$.poster')), NULL) AS poster_url,
                 COUNT(*) AS play_count
             FROM stats_playback_events p
             INNER JOIN media_items m ON m.id = p.media_item_id
             WHERE p.user_id = ?
               AND p.started_at >= ?
               AND p.started_at <= ?
             GROUP BY p.media_item_id, m.name, poster_url
             ORDER BY play_count DESC
             LIMIT ?",
            [$userId, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), $limit]
        );

        $named = array_values(array_filter(
            $rows,
            // E-09 cohort 5a: RowMap call-swap — nullableNonEmptyStr(...)!==null
            // is value-identical to the pre-fold is_string && !== '' predicate.
            // Pinned by the legacy-oracle vectors in
            // tests/Unit/Admin/NewsletterGeneratorTest.php.
            static fn (array $row): bool => RowMap::nullableNonEmptyStr(RowMap::fromMixed($row), 'name') !== null
        ));

        return array_map(function (array $row): array {
            $row = RowMap::fromMixed($row);
            $posterUrl = $row['poster_url'] ?? null;
            if (is_string($posterUrl) && str_starts_with($posterUrl, '"')) {
                $decoded = json_decode($posterUrl, true);
                $posterUrl = is_string($decoded) ? $decoded : $posterUrl;
            }

            $name = RowMap::str($row, 'name', '');

            return [
                'media_item_id' => RowMap::str($row, 'media_item_id', ''),
                'name' => $name,
                // S-once-11 (review server once-046): the template used to cut
                // the initial with byte substr/strlen, splicing multibyte titles
                // mid-sequence (mojibake placeholders). The precomputed leg is
                // mb_-typed; the template consumes it verbatim.
                'poster_initial' => self::posterInitial($name),
                'poster_url' => is_string($posterUrl) ? $posterUrl : null,
                'play_count' => RowMap::intFromNumeric($row, 'play_count', 0),
            ];
        }, $named);
    }

    /**
     * First character of a media title for the poster placeholder cell.
     *
     * S-once-11 (review server once-046): character-domain cut with the house
     * explicit-'UTF-8' mb discipline (the MediaScanner::streamLanguage()
     * pattern) — substr() would return half of a multibyte sequence and MySQL
     * 1366-class mojibake reached the rendered email. Names one character or
     * shorter print '?' (the pre-cure template's {else} arm, kept verbatim).
     *
     * @param string $name Media item title
     *
     * @return string Upper-cased initial, or '?' when the name is empty/single-char
     */
    private static function posterInitial(string $name): string
    {
        if (mb_strlen($name, 'UTF-8') <= 1) {
            return '?';
        }

        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    }

    /**
     * Render the email subject line.
     *
     * SRV-M11: this seam used to assign `week_start` to Smarty and return the
     * config string verbatim — an admin who wrote `{$week_start}` (the only
     * reason the assign existed) got the literal token in every recipient's
     * subject line. The two advertised date tokens are now interpolated by
     * plain substitution. Deliberately NOT Smarty `string:` evaluation: a
     * deployment config string is not template code, and executing it would
     * widen the trust boundary for no real gain.
     *
     * @param Smarty $smarty Configured Smarty instance (vars already assigned)
     *
     * @return string Rendered subject
     */
    private function renderSubject(Smarty $smarty): string
    {
        $template = $this->config['subject_template'] ?? self::DEFAULT_SUBJECT;
        if (!is_string($template)) {
            return self::DEFAULT_SUBJECT;
        }

        $weekStart = $smarty->getTemplateVars('week_start');
        $weekEnd = $smarty->getTemplateVars('week_end');

        return str_replace(
            ['{$week_start}', '{$week_end}'],
            [
                is_string($weekStart) ? $weekStart : '',
                is_string($weekEnd) ? $weekEnd : '',
            ],
            $template
        );
    }

    /**
     * Create a configured Smarty instance.
     *
     * @return Smarty Configured Smarty instance
     */
    private function createSmarty(): Smarty
    {
        $smarty = new Smarty();
        $smarty->setTemplateDir($this->templateDir);

        $compileDir = sys_get_temp_dir() . '/smarty/templates_c';
        if (!is_dir($compileDir)) {
            mkdir($compileDir, 0755, true);
        }
        $smarty->setCompileDir($compileDir);

        $cacheDir = sys_get_temp_dir() . '/smarty/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }
        $smarty->setCacheDir($cacheDir);

        $smarty->setForceCompile(false);

        return $smarty;
    }

    /**
     * Generate plain text version of the newsletter.
     *
     * @param int $watchTimeMinutes Total watch time in minutes
     * @param int $newItemsCount Number of new items added
     * @param array<int, array{
     *     media_item_id: string,
     *     name: string,
     *     poster_initial: string,
     *     play_count: int,
     *     poster_url: string|null
     * }> $topMedia
     *        Top media items. The shape mirrors getTopMedia()'s @return —
     *        every row the only caller builds carries both poster keys.
     *
     * @return string Plain text email body
     */
    private function generatePlainText(
        int $watchTimeMinutes,
        int $newItemsCount,
        array $topMedia
    ): string {
        $hours = round($watchTimeMinutes / 60, 1);

        // M21 (dba-doc minor cluster / review M21): the HTML leg (tpl :306)
        // already declines one play as "1 play"; the text leg said
        // "1 plays" and "New Items Added: 0" in the same email. Same grammar
        // rule now rides both parts. SH-010 (review server__srphp): the word
        // rule used to loose-== a float (the estate's last loose comparison
        // in src/) — grammar now reads the number the reader actually sees:
        // singular only when the rendered value is exactly "1".
        $hoursText = (string)$hours;
        $hourWord = $hoursText === '1' ? 'hour' : 'hours';
        $text = "Your Phlix Weekly Watch Report\n";
        $text .= str_repeat('=', 40) . "\n\n";
        $text .= "Watch Time: {$hoursText} {$hourWord}\n";
        $text .= $newItemsCount === 1
            ? "New Items Added: 1\n\n"
            : ($newItemsCount === 0
                ? "No new items this week\n\n"
                : "New Items Added: {$newItemsCount}\n\n");

        if (!empty($topMedia)) {
            $text .= "Top Media This Week:\n";
            foreach ($topMedia as $index => $media) {
                $num = $index + 1;
                $playCount = (int) $media['play_count'];
                $playWord = $playCount === 1 ? 'play' : 'plays';
                $text .= "  {$num}. {$media['name']} ({$playCount} {$playWord})\n";
            }
        }

        $text .= "\n---\n";
        $text .= "Sent by Phlix Media Server\n";

        return $text;
    }
}
