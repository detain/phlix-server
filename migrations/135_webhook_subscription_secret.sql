-- Migration: 135_webhook_subscription_secret.sql
-- Description: give the subscription path a signing secret — nullable `secret` column on 066's webhook_subscriptions (minted code-side at create, backfilled here for existing rows) plus an index on 018's legacy `webhooks.is_active` (findings phlix-server-plugins-033/-035, step S-server-plugins-15).
--
-- WHY: the server runs two webhook subsystems and only one of them signed.
-- WebhookDispatcher (018's `webhooks` table) stamped every attempt with the
-- dual-scheme headers; WebhookService (066's `webhook_subscriptions` table —
-- fed by EVERY domain event through WebhookEventSubscriber) delivered
-- UNSIGNED because its table had no secret to sign with. Receivers of
-- subscription-path POSTs could not authenticate origin at all: the URL was
-- the whole capability. This migration supplies the missing material — the
-- service path now stamps `X-Phlix-Signature-V2` over every delivery body
-- with the subscription's secret, and deliveries are refused outright when no
-- secret is on record (never sent unsigned).
--
-- CANONICAL SUBSYSTEM: `webhook_subscriptions` (this table, via
-- \Phlix\Webhooks\WebhookService) is the canonical webhook subsystem — it is
-- the one all domain events flow through. 018's `webhooks` table remains live
-- for the signed-registry admin path (dispatcher + test button); both now
-- sign with the same V2 scheme. Leg (C) indexes 018's is_active because the
-- legacy table survives (the dispatcher selects on it per event).
--
-- BACKFILL: rows created before this migration had no secret; mint one
-- row-unique and deterministic-per-row via SHA2(CONCAT(id, '-', UUID()), 256)
-- so a receiver that already stored the URL can rotate onto a real secret
-- instead of being stuck on an unsigned history. (UUID() makes the value
-- per-row random; the SHA2 digest keeps the 64-hex shape the code's minted
-- secrets share.) New rows always mint code-side (random_bytes(32) hex).
--
-- IDEMPOTENCY (replay law): both DDL legs are guarded by
-- INFORMATION_SCHEMA counts on their EXPLICIT names (duplicate column/index
-- errors are NOT on the runner's idempotent-error list — the guards are
-- load-bearing, not cosmetic, matching 134's pattern). The backfill UPDATE
-- deletes nothing and re-mints nothing: `WHERE secret IS NULL` makes replay a
-- zero-row no-op.

SET @dbname = DATABASE();

-- (A) webhook_subscriptions.secret — nullable: NULL means "no signing secret
-- on record", which the service treats as a delivery refusal, never as
-- "send unsigned". VARCHAR(255) mirrors 018's secret column width.
SET @webhookSubscriptionSecretCount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'webhook_subscriptions'
      AND COLUMN_NAME = 'secret');
SET @addWebhookSubscriptionSecret = (SELECT IF(
    @webhookSubscriptionSecretCount = 0,
    'ALTER TABLE webhook_subscriptions ADD COLUMN secret VARCHAR(255) NULL COMMENT ''HMAC signing secret for X-Phlix-Signature-V2 delivery stamps (minted at create; never on the read wire)''',
    'SELECT 1'
));
PREPARE addWebhookSubscriptionSecret FROM @addWebhookSubscriptionSecret;
EXECUTE addWebhookSubscriptionSecret;
DEALLOCATE PREPARE addWebhookSubscriptionSecret;

-- (B) Backfill pre-134 rows with row-unique 64-hex secrets (zero-row no-op on
-- replay once every row carries a secret).
UPDATE webhook_subscriptions
    SET secret = SHA2(CONCAT(id, '-', UUID()), 256)
    WHERE secret IS NULL;

-- (C) Legacy 018 table survives (dispatcher is live): index its is_active
-- because getMatchingWebhooks selects `WHERE is_active = TRUE` on every
-- domain event of the signed-registry path.
SET @webhooksActiveIndexCount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'webhooks'
      AND INDEX_NAME = 'idx_webhooks_active');
SET @addWebhooksActiveIndex = (SELECT IF(
    @webhooksActiveIndexCount = 0,
    'CREATE INDEX idx_webhooks_active ON webhooks (is_active)',
    'SELECT 1'
));
PREPARE addWebhooksActiveIndex FROM @addWebhooksActiveIndex;
EXECUTE addWebhooksActiveIndex;
DEALLOCATE PREPARE addWebhooksActiveIndex;
