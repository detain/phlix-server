-- Migration: 134_webhook_logs_fk.sql
-- Description: make webhook_logs' advertised parent edge real — FK ON DELETE CASCADE on 018's webhook_id (finding phlix-server-plugins-009, step S-server-plugins-14).
--
-- WHY: migration 018 declared `webhook_id CHAR(36) NOT NULL` with only an
-- index and no foreign key. Deleting a webhook outside the dispatcher path
-- (a bare `DELETE FROM webhooks`, a restore, an operator's manual cleanup)
-- therefore left its webhook_logs rows behind FOREVER — dangling PII-bearing
-- history (response bodies, error strings) with no parent to attribute it to
-- and no cascade to ever remove it. The cure is referential integrity the
-- server itself enforces: ON DELETE CASCADE so the documented parent-child
-- meaning (a webhook's dispatch log dies with the webhook) becomes executable
-- fact, exactly the prune-then-constrain shape of migration 122.
--
-- ORDER: prune first, constrain second. Adding the FK while orphans exist
-- would fail 1452 on MySQL's integrity check over existing rows, so every
-- dangling edge is deleted BEFORE the constraint is added (122's law).
--
-- IDEMPOTENCY (replay law): the prune deletes what no longer exists on
-- replay (zero-row no-op); the ADD CONSTRAINT is guarded by an
-- INFORMATION_SCHEMA.TABLE_CONSTRAINTS count on its EXPLICIT name (a
-- duplicate constraint name raises 1826, which is NOT on the runner's
-- idempotent-error list — the guard is load-bearing, not cosmetic).
--
-- SCOPE: exactly one edge — webhook_logs.webhook_id -> webhooks.id. Index
-- coverage needs no new index: the composite idx_webhook_triggered
-- (webhook_id, triggered_at) from 018 answers the FK with its leftmost
-- column. The delivery tables' retention is handled code-side by
-- \Phlix\Webhooks\WebhookRetentionSweep (same step); this migration is the
-- delete-cascade leg only.

SET @dbname = DATABASE();

-- (A) Prune dispatch-log rows whose webhook is gone (pre-134 residue).
DELETE wl FROM webhook_logs wl
    LEFT JOIN webhooks w ON wl.webhook_id = w.id
    WHERE w.id IS NULL;

-- (B) webhook_logs.webhook_id -> webhooks.id, CASCADE (deleting a webhook —
-- by any path, including a bare DELETE the dispatcher never sees — takes its
-- dispatch history with it instead of orphaning it).
SET @webhookLogsWebhookFkCount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @dbname AND TABLE_NAME = 'webhook_logs'
      AND CONSTRAINT_NAME = 'fk_webhook_logs_webhook' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @addWebhookLogsWebhookFk = (SELECT IF(
    @webhookLogsWebhookFkCount = 0,
    'ALTER TABLE webhook_logs ADD CONSTRAINT fk_webhook_logs_webhook FOREIGN KEY (webhook_id) REFERENCES webhooks(id) ON DELETE CASCADE',
    'SELECT 1'
));
PREPARE addWebhookLogsWebhookFk FROM @addWebhookLogsWebhookFk;
EXECUTE addWebhookLogsWebhookFk;
DEALLOCATE PREPARE addWebhookLogsWebhookFk;
