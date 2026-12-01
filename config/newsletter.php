<?php

declare(strict_types=1);

/**
 * Newsletter configuration.
 *
 * Controls weekly newsletter email delivery settings including
 * scheduling, batch processing, and sender information.
 */

return [
    /**
     * Enable or disable the newsletter system.
     *
     * @var bool
     */
    'enabled' => false,

    /**
     * Day of the week to send newsletters (0=Sunday through 6=Saturday).
     *
     * @var int
     */
    'send_day' => 0,

    /**
     * Hour of the day to send newsletters (0-23, server timezone).
     *
     * @var int
     */
    'send_hour' => 9,

    /**
     * Number of emails to process per batch.
     *
     * @var int
     */
    'batch_size' => 50,

    /**
     * Sender email address for newsletters.
     *
     * No shipped default (platform-051): a placeholder like the old
     * phlix@example.com is an address nobody controls, so enabled-but-
     * unconfigured boxes sent campaigns that bounced silently while the
     * queue reported them delivered. The send path now REFUSES to run while
     * this stays unset — an operator must set a real sender address before
     * enabling the newsletter.
     *
     * @var string|null
     */
    'from_email' => null,

    /**
     * Sender name for newsletters.
     *
     * @var string
     */
    'from_name' => 'Phlix Media Server',

    /**
     * Email subject template.
     *
     * The tokens {$week_start} and {$week_end} are substituted with the
     * report window dates (SRV-M11; NewsletterGenerator::renderSubject).
     *
     * @var string
     */
    'subject_template' => 'Your Phlix Weekly Watch Report',

    /**
     * Number of days after last login to consider a user active.
     *
     * @var int
     */
    'active_user_days' => 30,

    /**
     * Maximum number of top media items to include in newsletter.
     *
     * @var int
     */
    'top_media_limit' => 5,

    /**
     * Absolute public base URL the newsletter's links are rendered against
     * (e.g. https://phlix.example.com). Empty means "derive": the wiring
     * falls back to hub.public_url (the same public hostname pairing uses),
     * and when that is empty too the email ships with NO links at all —
     * never dead anchors (M-SERVER-02).
     *
     * @var string
     */
    'base_url' => '',
];
