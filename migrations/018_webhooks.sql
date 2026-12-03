-- Migration: 018_webhooks.sql
-- Step L.1: Webhook plugin framework
-- Creates tables for webhook registration and dispatch logging
--
-- CANONICAL-SUBSYSTEM NOTE (135 / S-server-plugins-15): this `webhooks` table backs
-- the LEGACY signed-registry path (\Phlix\Webhooks\WebhookDispatcher, managed at
-- /api/v1/admin/webhooks). The canonical webhook subsystem is 066's
-- `webhook_subscriptions` (every domain event flows through
-- \Phlix\Webhooks\WebhookEventSubscriber -> \Phlix\Webhooks\WebhookService).
-- Since 135 gave subscriptions a `secret`, BOTH paths stamp every delivery with
-- X-Phlix-Signature-V2; this table keeps its own per-row secrets unchanged.
-- 135 also adds idx_webhooks_active below for this table's is_active column.

CREATE TABLE IF NOT EXISTS webhooks (
    id CHAR(36) PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    url VARCHAR(2048) NOT NULL,
    secret VARCHAR(255) NOT NULL,
    events_json TEXT NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_triggered_at TIMESTAMP NULL,
    failure_count INT DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_logs (
    id CHAR(36) PRIMARY KEY,
    webhook_id CHAR(36) NOT NULL,
    event_type VARCHAR(100) NOT NULL,
    response_code INT,
    response_body TEXT,
    error_message TEXT,
    triggered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_webhook_triggered (webhook_id, triggered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
