<?php
/**
 * Migration 025 — Wave 2: Growth, Attribution, Auto-Receipt Matching & Onboarding
 * - Gift Subscriptions, 3-Level Referral Ledger & Contests
 * - Ad Campaign Attribution (first-touch campaign_slug + CPA/ROI)
 * - Automated Card-to-Card Receipt Matches (SMS + OCR dedupe)
 * - 2-Hour Not-Connected Onboarding Nudge column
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

    $addCol('user', 'campaign_slug', 'VARCHAR(64) DEFAULT NULL');
    $addCol('invoice', 'onboard_nudged_at', 'INT UNSIGNED NOT NULL DEFAULT 0');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `gift_subscriptions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `code` VARCHAR(32) NOT NULL,
            `buyer_user_id` VARCHAR(64) NOT NULL,
            `recipient_user_id` VARCHAR(64) DEFAULT NULL,
            `product_code` VARCHAR(100) NOT NULL,
            `panel_location` VARCHAR(100) NOT NULL,
            `price_paid` BIGINT NOT NULL DEFAULT 0,
            `status` VARCHAR(24) NOT NULL DEFAULT 'active',
            `redeemed_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_gift_code` (`code`),
            KEY `idx_gift_buyer` (`buyer_user_id`),
            KEY `idx_gift_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `referral_ledger` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `buyer_user_id` VARCHAR(64) NOT NULL,
            `referrer_user_id` VARCHAR(64) NOT NULL,
            `level` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `order_ref` VARCHAR(120) NOT NULL,
            `base_amount` BIGINT NOT NULL DEFAULT 0,
            `reward_type` VARCHAR(16) NOT NULL DEFAULT 'balance',
            `reward_amount` BIGINT NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_ref_order_lvl` (`order_ref`, `level`),
            KEY `idx_ref_referrer` (`referrer_user_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `referral_contests` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(160) NOT NULL,
            `starts_at` INT UNSIGNED NOT NULL,
            `ends_at` INT UNSIGNED NOT NULL,
            `prize_pool` VARCHAR(160) NOT NULL DEFAULT '',
            `status` VARCHAR(20) NOT NULL DEFAULT 'active',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_rc_status` (`status`, `ends_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `ad_campaigns` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `slug` VARCHAR(64) NOT NULL,
            `name` VARCHAR(140) NOT NULL,
            `spend_toman` BIGINT NOT NULL DEFAULT 0,
            `channel_url` VARCHAR(255) DEFAULT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_camp_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `receipt_matches` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `receipt_hash` VARCHAR(64) NOT NULL,
            `source` VARCHAR(24) NOT NULL DEFAULT 'sms',
            `amount_toman` BIGINT NOT NULL DEFAULT 0,
            `tracking_code` VARCHAR(80) DEFAULT NULL,
            `card_last4` VARCHAR(8) DEFAULT NULL,
            `matched_order_id` VARCHAR(100) DEFAULT NULL,
            `matched_user_id` VARCHAR(64) DEFAULT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'manual_review',
            `raw_excerpt` VARCHAR(255) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_receipt_hash` (`receipt_hash`),
            KEY `idx_rm_status` (`status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
