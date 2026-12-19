<?php
/**
 * Migration 024 — Wave 1: Customer Retention & Smart Billing
 * - Auto-renewal + Grace Period + Proration Credit + Sales Channel Attribution
 * - Account Merge OTPs + Self-Service Reset Cooldown
 * - Split Payment Reservations + 15-min FX Rate Locks
 * - Abandoned Cart Nudges + Gateway Outage Waitlist
 */
return static function (PDO $pdo, $schema = null): void {
    $addCol = static function (string $table, string $column, string $definition) use ($pdo): void {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
        );
        $stmt->execute([$table, $column]);
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    };

    $addCol('invoice', 'auto_renew', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addCol('invoice', 'grace_until', 'INT UNSIGNED NOT NULL DEFAULT 0');
    $addCol('invoice', 'sales_channel', "VARCHAR(24) NOT NULL DEFAULT 'bot'");
    $addCol('invoice', 'proration_credit', 'BIGINT NOT NULL DEFAULT 0');
    $addCol('invoice', 'renew_attempts', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');

    $addCol('payment_report', 'wallet_reserved', 'BIGINT NOT NULL DEFAULT 0');
    $addCol('payment_report', 'abandoned_nudged_at', 'INT UNSIGNED NOT NULL DEFAULT 0');
    $addCol('payment_report', 'sales_channel', "VARCHAR(24) NOT NULL DEFAULT 'bot'");
    $addCol('payment_report', 'fx_lock_id', 'INT UNSIGNED DEFAULT NULL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `auto_renew_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `id_invoice` VARCHAR(100) NOT NULL,
            `user_id` VARCHAR(64) NOT NULL,
            `cycle_key` VARCHAR(120) NOT NULL,
            `amount` BIGINT NOT NULL DEFAULT 0,
            `status` VARCHAR(32) NOT NULL,
            `detail` VARCHAR(255) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_cycle_key` (`cycle_key`),
            KEY `idx_arl_user` (`user_id`),
            KEY `idx_arl_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `account_merge_codes` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `source_user_id` VARCHAR(64) NOT NULL,
            `code` VARCHAR(16) NOT NULL,
            `target_user_id` VARCHAR(64) DEFAULT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `expires_at` INT UNSIGNED NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_merge_code` (`code`),
            KEY `idx_merge_src` (`source_user_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_self_actions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` VARCHAR(64) NOT NULL,
            `id_invoice` VARCHAR(100) NOT NULL,
            `action_type` VARCHAR(40) NOT NULL,
            `created_at` INT UNSIGNED NOT NULL,
            KEY `idx_usa_lookup` (`user_id`, `id_invoice`, `action_type`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `fx_rate_locks` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `order_ref` VARCHAR(100) NOT NULL,
            `currency` VARCHAR(16) NOT NULL DEFAULT 'USDT',
            `rate_toman` DECIMAL(18, 2) NOT NULL,
            `amount_foreign` DECIMAL(18, 6) NOT NULL DEFAULT 0,
            `amount_toman` BIGINT NOT NULL DEFAULT 0,
            `expires_at` INT UNSIGNED NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_fx_order_ref` (`order_ref`),
            KEY `idx_fx_exp` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `gateway_waitlist` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` VARCHAR(64) NOT NULL,
            `gateway_key` VARCHAR(64) NOT NULL,
            `notified_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_gw_pending` (`gateway_key`, `notified_at`),
            KEY `idx_gw_user` (`user_id`, `gateway_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
