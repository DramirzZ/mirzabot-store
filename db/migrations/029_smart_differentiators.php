<?php
/**
 * Migration 029 — Wave 6: Smart Market Differentiators
 * - SLA Guarantee Runs (linked to OutageRadar)
 * - Node Health & Auto-Pause State
 * - Smart Bundle Co-occurrence Suggestions
 */
return static function (PDO $pdo, $schema = null): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `sla_credit_runs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `radar_status` VARCHAR(32) NOT NULL DEFAULT 'major_outage',
            `outage_hours` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `mode` VARCHAR(20) NOT NULL DEFAULT 'approval',
            `bonus_days` INT UNSIGNED NOT NULL DEFAULT 1,
            `bonus_gb` DECIMAL(8,2) NOT NULL DEFAULT 2.00,
            `affected_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `status` VARCHAR(24) NOT NULL DEFAULT 'pending_approval',
            `approved_by` VARCHAR(80) DEFAULT NULL,
            `note` VARCHAR(255) DEFAULT NULL,
            `applied_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_sla_status` (`status`, `created_at`),
            KEY `idx_sla_applied` (`applied_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `node_pause_state` (
            `panel_id` INT UNSIGNED NOT NULL PRIMARY KEY,
            `panel_name` VARCHAR(140) NOT NULL DEFAULT '',
            `consecutive_failures` INT UNSIGNED NOT NULL DEFAULT 0,
            `is_paused` TINYINT(1) NOT NULL DEFAULT 0,
            `manual_override` TINYINT(1) NOT NULL DEFAULT 0,
            `last_status` VARCHAR(24) NOT NULL DEFAULT 'unknown',
            `last_latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `paused_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `resumed_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
            KEY `idx_nps_paused` (`is_paused`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bundle_suggestions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `item_a_id` INT UNSIGNED NOT NULL,
            `item_a_name` VARCHAR(160) NOT NULL DEFAULT '',
            `item_b_id` INT UNSIGNED NOT NULL,
            `item_b_name` VARCHAR(160) NOT NULL DEFAULT '',
            `co_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `support_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `combined_price` BIGINT NOT NULL DEFAULT 0,
            `suggested_price` BIGINT NOT NULL DEFAULT 0,
            `published_bundle_id` INT UNSIGNED DEFAULT NULL,
            `computed_at` INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY `uniq_bundle_pair` (`item_a_id`, `item_b_id`),
            KEY `idx_bs_count` (`co_count`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
