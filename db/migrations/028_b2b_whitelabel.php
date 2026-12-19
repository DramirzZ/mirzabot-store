<?php
/**
 * Migration 028 — Wave 5: B2B Reseller Ecosystem, Multi-Tenant White-Label,
 * Monthly Traffic Quotas & Multipliers, Payout Queue, Site Review & Webhook DLQ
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

    $addCol('user', 'monthly_gb_quota', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
    $addCol('user', 'monthly_gb_used', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
    $addCol('user', 'quota_reset_ym', 'VARCHAR(7) DEFAULT NULL');
    $addCol('user', 'traffic_multiplier', 'DECIMAL(6,2) NOT NULL DEFAULT 1.00');
    $addCol('marzban_panel', 'traffic_multiplier', 'DECIMAL(6,2) NOT NULL DEFAULT 1.00');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `tenants` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `slug` VARCHAR(64) NOT NULL,
            `owner_user_id` VARCHAR(64) NOT NULL DEFAULT '0',
            `brand_name` VARCHAR(140) NOT NULL,
            `custom_domain` VARCHAR(180) DEFAULT NULL,
            `accent_color` VARCHAR(16) NOT NULL DEFAULT '#E11D48',
            `bot_token_enc` TEXT DEFAULT NULL,
            `commission_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_tenant_slug` (`slug`),
            UNIQUE KEY `uniq_tenant_domain` (`custom_domain`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `payout_requests` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` VARCHAR(64) NOT NULL,
            `amount_toman` BIGINT NOT NULL DEFAULT 0,
            `fee_toman` BIGINT NOT NULL DEFAULT 0,
            `net_toman` BIGINT NOT NULL DEFAULT 0,
            `destination_card` VARCHAR(120) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `tracking_ref` VARCHAR(120) DEFAULT NULL,
            `admin_note` VARCHAR(255) DEFAULT NULL,
            `processed_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_pr_status` (`status`, `created_at`),
            KEY `idx_pr_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `webhook_dlq` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `target_url` VARCHAR(255) NOT NULL,
            `event_type` VARCHAR(64) NOT NULL DEFAULT 'order.completed',
            `payload_json` LONGTEXT NOT NULL,
            `last_http_code` INT NOT NULL DEFAULT 0,
            `last_error` VARCHAR(255) DEFAULT NULL,
            `attempts` INT UNSIGNED NOT NULL DEFAULT 1,
            `status` VARCHAR(20) NOT NULL DEFAULT 'failed',
            `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_dlq_status` (`status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
