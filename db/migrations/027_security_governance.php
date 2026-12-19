<?php
/**
 * Migration 027 — Wave 4: Security, RBAC, Passkeys, IP Allowlist, Device Guard,
 * Encrypted Cloud Backups, Scoped Expiring API Keys & Shared Blacklist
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

    $addCol('shop_api_keys', 'scopes', "VARCHAR(255) NOT NULL DEFAULT 'catalog:read,orders:write,balance:read'");
    $addCol('shop_api_keys', 'expires_at', 'INT UNSIGNED NOT NULL DEFAULT 0');
    $addCol('shop_api_keys', 'rotated_from_id', 'INT UNSIGNED DEFAULT NULL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `admin_permissions` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `resource` VARCHAR(48) NOT NULL,
            `scope` VARCHAR(16) NOT NULL DEFAULT 'none',
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_ap_user_res` (`username`, `resource`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `admin_passkeys` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `credential_id` VARCHAR(255) NOT NULL,
            `public_key_pem` TEXT NOT NULL,
            `sign_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `label` VARCHAR(120) NOT NULL DEFAULT 'Passkey',
            `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_pk_cred` (`credential_id`),
            KEY `idx_pk_user` (`username`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `admin_ip_allowlist` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `cidr` VARCHAR(64) NOT NULL,
            `label` VARCHAR(120) NOT NULL DEFAULT '',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_ip_cidr` (`cidr`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `device_guard_events` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `id_invoice` VARCHAR(100) NOT NULL,
            `user_id` VARCHAR(64) NOT NULL,
            `username` VARCHAR(120) NOT NULL,
            `observed_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `max_allowed` INT UNSIGNED NOT NULL DEFAULT 3,
            `action_taken` VARCHAR(32) NOT NULL DEFAULT 'warn_admin',
            `detail` VARCHAR(255) DEFAULT NULL,
            `created_at` INT UNSIGNED NOT NULL,
            KEY `idx_dge_inv_time` (`id_invoice`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `cloud_backup_runs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `destination` VARCHAR(32) NOT NULL,
            `filename` VARCHAR(180) NOT NULL,
            `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `sha256_hex` VARCHAR(64) NOT NULL DEFAULT '',
            `encrypted` TINYINT(1) NOT NULL DEFAULT 1,
            `verified` TINYINT(1) NOT NULL DEFAULT 0,
            `status` VARCHAR(24) NOT NULL DEFAULT 'ok',
            `detail` VARCHAR(255) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `shared_blacklist` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `identifier` VARCHAR(120) NOT NULL,
            `id_type` VARCHAR(24) NOT NULL DEFAULT 'telegram_id',
            `source` VARCHAR(80) NOT NULL DEFAULT 'manual',
            `reason` VARCHAR(200) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_sbl_id_type` (`identifier`, `id_type`),
            KEY `idx_sbl_type` (`id_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
