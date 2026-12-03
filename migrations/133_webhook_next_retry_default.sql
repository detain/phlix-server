-- Phlix media server migration 133: Webhook delivery durability (S-server-plugins-10)
--
-- Two schema legs behind the delivery-durability fix (findings
-- phlix-server-plugins-007 and -008):
--
-- 1. `status` gains the 'processing' member — the atomic-claim marker.
--    {@see \Phlix\Webhooks\WebhookService::claimDelivery()} now transitions a
--    due row pending/failed -> processing with a conditional UPDATE whose
--    rowcount IS the claim; a second concurrent claimer observes rowCount 0
--    and stands down, so one delivery is POSTed exactly once per attempt
--    across processes (the read-check-act race this cures previously let the
--    in-process retry timer and any restarter POST the same row twice).
--    A claimed row carries a lease in `next_retry_at` (claim time + lease
--    window); an executor that dies mid-attempt leaves the row in
--    'processing' until the lease expires, at which point the sweeper worker
--    lawfully re-claims it — at-least-once for a crashed executor, exactly-
--    once for concurrent ones. 'processing' rows are terminal-invisible to
--    the listing query {@see \Phlix\Webhooks\WebhookService::getPendingRetries()}.
--
-- 2. `next_retry_at` gains DEFAULT CURRENT_TIMESTAMP(6). Fresh pending rows
--    were inserted with next_retry_at NULL, and the old recovery query
--    required `next_retry_at IS NOT NULL` — a crash before the first tick
--    therefore left rows invisible to every picker-upper (finding -007).
--    Insert-time default now makes every row DUE-at-birth: even a process
--    that dies before arming its in-process timer leaves a row the
--    WebhookRetrySweeperWorker picks up on its next poll. The sweeper's
--    predicate still treats NULL as due (belt for rows restored from
--    pre-default dumps). `idx_status_retry (status, next_retry_at)` — dead
--    since 066 shipped — is finally the access path for that poll.
--
-- ENUM widening: MODIFY re-declares the full member set with 'processing'
-- inserted SECOND, not appended — MySQL stores ENUM by ordinal, so the stored
-- indices of 'delivered' and 'failed' DO shift (+1 each) relative to 066.
-- The shift is benign: a superset MODIFY converts existing stored values by
-- STRING (documented MySQL behavior — a value equal to a member that still
-- exists keeps its meaning), and nothing in the estate compares enum
-- ordinals: every reader, writer, and index predicate speaks status as a
-- string literal. Future widenings that must preserve ordinals should append
-- at the END instead; do not copy this mid-list placement for that purpose.
-- The column stays NOT NULL and the DEFAULT stays 'pending'.
--
-- @copyright 2026 Joe Huss <detain@interserver.net>
-- @license   MPL-2.0
-- @author    Phlix Development Team
-- @since     1.11

ALTER TABLE webhook_deliveries
    MODIFY COLUMN status ENUM('pending','processing','delivered','failed')
        NOT NULL DEFAULT 'pending'
        COMMENT 'Delivery status (processing = an executor holds the claim lease)';

-- Re-declared in full (MODIFY, not ALTER SET DEFAULT): the same shape as the
-- status leg above, which is the proven-executed form across the fleet's
-- MySQL 8 end-state gate. The column type, nullability, and the 066 COMMENT
-- prose are preserved — only the default moves (NULL, the pre-133 column
-- default today -> CURRENT_TIMESTAMP(6)); existing rows keep their stored
-- values (NULL stays NULL, and the sweeper/claim predicates treat NULL as
-- due, so any pre-default dump row remains recoverable).
ALTER TABLE webhook_deliveries
    MODIFY COLUMN next_retry_at DATETIME(6) NULL
        DEFAULT CURRENT_TIMESTAMP(6)
        COMMENT 'Next retry timestamp (exponential backoff: 30s, 300s, 1800s); DEFAULT CURRENT_TIMESTAMP(6) since 133: fresh rows are due-at-birth (S-server-plugins-10, finding -007)';
