-- PayMongo WHMCS Gateway - Database Setup Script
-- Run this manually if the automatic migration via hooks does not run.

-- Table: Maps WHMCS invoice IDs to PayMongo checkout session / payment intent IDs.
-- Used by the webhook handler to look up the invoice from async payment events.
CREATE TABLE IF NOT EXISTS `mod_paymongo_sessions` (
    `id`                 INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `invoice_id`         INT UNSIGNED    NOT NULL COMMENT 'WHMCS tblInvoices.id',
    `session_id`         VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'PayMongo cs_xxxxxx',
    `payment_intent_id`  VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'PayMongo pi_xxxxxx',
    `created_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_invoice` (`invoice_id`),
    KEY `idx_session_id` (`session_id`),
    KEY `idx_payment_intent_id` (`payment_intent_id`),
    KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='PayMongo checkout session to WHMCS invoice mapping';

-- Table: Records processed webhook event IDs for idempotency.
-- Prevents the same webhook event from being processed twice
-- (PayMongo may retry events up to 3 times if they don't get a 200 response).
CREATE TABLE IF NOT EXISTS `mod_paymongo_events` (
    `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `event_id`     VARCHAR(255)    NOT NULL COMMENT 'PayMongo evt_xxxxxx',
    `event_type`   VARCHAR(100)    NOT NULL DEFAULT '',
    `processed_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_event_id` (`event_id`),
    KEY `idx_processed_at` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Processed PayMongo webhook events (idempotency table)';
