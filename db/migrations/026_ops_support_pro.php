<?php
/**
 * Migration 026 — Wave 3: Operations, Status Page, Ticket Triage, Broadcasts & Calendar Reset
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

    $addCol('product', 'calendar_reset_day', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');
    $addCol('invoice', 'last_calendar_reset_ym', 'VARCHAR(7) DEFAULT NULL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `service_health_history` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `panel_id` INT UNSIGNED NOT NULL,
            `panel_name` VARCHAR(120) NOT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT 'up',
            `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `detail` VARCHAR(200) DEFAULT NULL,
            `checked_at` INT UNSIGNED NOT NULL,
            KEY `idx_shh_panel_time` (`panel_id`, `checked_at`),
            KEY `idx_shh_time` (`checked_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `support_macros` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(140) NOT NULL,
            `category` VARCHAR(48) NOT NULL DEFAULT 'general',
            `body` TEXT NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `broadcast_jobs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(160) NOT NULL,
            `message_html` TEXT NOT NULL,
            `segment_json` TEXT DEFAULT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'scheduled',
            `scheduled_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `total_targets` INT UNSIGNED NOT NULL DEFAULT 0,
            `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_by` VARCHAR(64) NOT NULL DEFAULT 'admin',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_bj_status` (`status`, `scheduled_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `broadcast_deliveries` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `job_id` INT UNSIGNED NOT NULL,
            `user_id` VARCHAR(64) NOT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
            `error_msg` VARCHAR(200) DEFAULT NULL,
            `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY `uniq_bd_job_user` (`job_id`, `user_id`),
            KEY `idx_bd_job_status` (`job_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
