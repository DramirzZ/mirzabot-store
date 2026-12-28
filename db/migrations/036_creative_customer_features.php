<?php
declare(strict_types=1);

/**
 * Migration 036 — 9 Creative Customer-Facing Features
 * - order_reward_boxes (Feature 1: No-lose post-purchase reward box)
 * - service_usage_samples (Feature 2: Volume depletion forecast & monthly recap)
 * - isp_pulse_votes (Feature 3: Crowdsourced live ISP pulse)
 * - invoice freeze columns (Feature 4: Travel mode / temporary freeze)
 * - group_buys (Feature 5: 24h two-person group buy deep-link)
 * - family_pools & family_pool_members (Feature 9: Shared family volume pool)
 */
return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS order_reward_boxes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_invoice VARCHAR(128) NOT NULL,
            user_id VARCHAR(64) NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'unopened',
            reward_type VARCHAR(32) NOT NULL DEFAULT '',
            reward_value VARCHAR(64) NOT NULL DEFAULT '',
            reward_label VARCHAR(255) NOT NULL DEFAULT '',
            voucher_code VARCHAR(64) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            opened_at INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_reward_invoice (id_invoice),
            KEY idx_reward_user (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS service_usage_samples (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            id_invoice VARCHAR(128) NOT NULL,
            username VARCHAR(191) NOT NULL,
            used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            limit_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sampled_at INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_usage_inv_time (id_invoice, sampled_at),
            KEY idx_usage_user_time (username, sampled_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS isp_pulse_votes (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            isp_key VARCHAR(32) NOT NULL,
            rating VARCHAR(16) NOT NULL,
            panel_location VARCHAR(128) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_isp_time (isp_key, created_at),
            KEY idx_isp_user_time (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS group_buys (
            id INT AUTO_INCREMENT PRIMARY KEY,
            token VARCHAR(32) NOT NULL,
            creator_user_id VARCHAR(64) NOT NULL,
            product_code VARCHAR(128) NOT NULL,
            panel_location VARCHAR(128) NOT NULL DEFAULT '',
            discount_pct TINYINT UNSIGNED NOT NULL DEFAULT 20,
            cashback_amount INT UNSIGNED NOT NULL DEFAULT 0,
            partner_user_id VARCHAR(64) NOT NULL DEFAULT '',
            creator_invoice_id VARCHAR(128) NOT NULL DEFAULT '',
            partner_invoice_id VARCHAR(128) NOT NULL DEFAULT '',
            status VARCHAR(24) NOT NULL DEFAULT 'open',
            expires_at INT UNSIGNED NOT NULL DEFAULT 0,
            completed_at INT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_gb_token (token),
            KEY idx_gb_creator (creator_user_id, status),
            KEY idx_gb_partner (partner_user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS family_pools (
            id INT AUTO_INCREMENT PRIMARY KEY,
            owner_user_id VARCHAR(64) NOT NULL,
            root_invoice_id VARCHAR(128) NOT NULL,
            panel_location VARCHAR(128) NOT NULL DEFAULT '',
            total_gb DECIMAL(10,2) NOT NULL DEFAULT 0,
            max_members TINYINT UNSIGNED NOT NULL DEFAULT 5,
            status VARCHAR(24) NOT NULL DEFAULT 'active',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_fp_invoice (root_invoice_id),
            KEY idx_fp_owner (owner_user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS family_pool_members (
            id INT AUTO_INCREMENT PRIMARY KEY,
            pool_id INT NOT NULL,
            label VARCHAR(64) NOT NULL,
            member_username VARCHAR(191) NOT NULL,
            quota_gb DECIMAL(10,2) NOT NULL DEFAULT 0,
            used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sub_url TEXT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'active',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_fpm_username (member_username),
            KEY idx_fpm_pool (pool_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Invoice columns for Travel Mode / Temporary Freeze
    $cols = [];
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM invoice")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) $c['Field']] = true;
        }
    } catch (Throwable $e) {
        return;
    }

    $addCols = [
        'frozen_until'         => "ALTER TABLE invoice ADD COLUMN frozen_until INT UNSIGNED NOT NULL DEFAULT 0",
        'freeze_days_used'     => "ALTER TABLE invoice ADD COLUMN freeze_days_used INT UNSIGNED NOT NULL DEFAULT 0",
        'freeze_quota_days'    => "ALTER TABLE invoice ADD COLUMN freeze_quota_days INT UNSIGNED NOT NULL DEFAULT 7",
        'frozen_remaining_sec' => "ALTER TABLE invoice ADD COLUMN frozen_remaining_sec INT UNSIGNED NOT NULL DEFAULT 0",
        'freeze_month'         => "ALTER TABLE invoice ADD COLUMN freeze_month VARCHAR(7) NOT NULL DEFAULT ''",
    ];
    foreach ($addCols as $col => $sql) {
        if (!isset($cols[$col])) {
            $pdo->exec($sql);
        }
    }

    // Track group receipt photo message_id so SMS auto-approval edits it in-place (no duplicate card)
    try {
        $prCols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM payment_report")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $prCols[(string) $c['Field']] = true;
        }
        if (!isset($prCols['group_message_id'])) {
            $pdo->exec("ALTER TABLE payment_report ADD COLUMN group_message_id BIGINT DEFAULT NULL");
        }
    } catch (Throwable $e) {
    }
};
