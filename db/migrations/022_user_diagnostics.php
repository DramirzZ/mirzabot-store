<?php
/**
 * Migration 022: User Diagnostics & Privacy-Minimized Subscription Telemetry
 *
 * Adds:
 * - sub_fetch_telemetry: parsed client/OS/ISP fetch metadata (no raw IPs or full UA strings)
 * - xray_diag_summaries: opt-in, TTL-bound coarse Xray diagnostic aggregates (no URLs/paths/queries)
 */

return static function (PDO $pdo, $schema = null): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sub_fetch_telemetry (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(191) NOT NULL,
            id_invoice VARCHAR(128) NOT NULL DEFAULT '',
            panel_name VARCHAR(128) NOT NULL DEFAULT '',
            client_app VARCHAR(64) NOT NULL DEFAULT 'unknown',
            client_version VARCHAR(32) NOT NULL DEFAULT '',
            client_update_status ENUM('current', 'outdated', 'unknown') NOT NULL DEFAULT 'unknown',
            os_class VARCHAR(32) NOT NULL DEFAULT 'unknown',
            isp_label VARCHAR(96) NULL DEFAULT NULL,
            fetch_count INT UNSIGNED NOT NULL DEFAULT 1,
            first_fetch_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_fetch_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_user_client_os (username, panel_name, client_app, client_version, os_class),
            KEY idx_diag_username (username),
            KEY idx_diag_last_fetch (last_fetch_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS xray_diag_summaries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(191) NOT NULL,
            source_mode ENUM('paste', 'file') NOT NULL DEFAULT 'paste',
            categories_json JSON NOT NULL,
            connectivity_json JSON NOT NULL,
            sample_lines INT UNSIGNED NOT NULL DEFAULT 0,
            created_by VARCHAR(128) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            KEY idx_xray_user (username),
            KEY idx_xray_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
