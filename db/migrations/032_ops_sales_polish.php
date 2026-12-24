<?php
declare(strict_types=1);

/**
 * Migration 032 — Operational Controls, Anti-Fraud, Custom Gateways & MiniApp Ticket Polish
 * Idempotent: safe to re-run multiple times.
 */

function migration_032_ops_sales_polish(PDO $pdo): void
{
    $addCol = static function (string $table, string $col, string $def) use ($pdo): void {
        try {
            $exists = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($col))->fetch();
            if (!$exists) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
            }
        } catch (Throwable $e) {
            error_log("Migration 032 addCol {$table}.{$col}: " . $e->getMessage());
        }
    };

    // P0.5, P1.4, P2.3: Per-panel proxy, config/sub button toggles, secondary subscription domain
    $addCol('marzban_panel', 'proxy_url', 'VARCHAR(255) NULL DEFAULT NULL');
    $addCol('marzban_panel', 'show_config_btn', 'TINYINT(1) NOT NULL DEFAULT 1');
    $addCol('marzban_panel', 'show_sub_btn', 'TINYINT(1) NOT NULL DEFAULT 1');
    $addCol('marzban_panel', 'sub_domain_2', 'VARCHAR(255) NULL DEFAULT NULL');

    // P1.4: Per-user hidden gateways (JSON array of gateway keys)
    $addCol('user', 'hidden_gateways', 'TEXT NULL DEFAULT NULL');

    // P1.3: Auto-delete unpaid/expired payment messages
    $addCol('payment_report', 'bot_message_id', 'BIGINT NULL DEFAULT NULL');

    // P1.7: Custom gateway builder (generic API/webhook template)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS custom_gateways (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(64) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            api_url VARCHAR(500) NOT NULL,
            api_key VARCHAR(255) NULL,
            webhook_secret VARCHAR(255) NULL,
            http_method VARCHAR(10) NOT NULL DEFAULT 'POST',
            payload_template TEXT NULL,
            response_url_key VARCHAR(120) NOT NULL DEFAULT 'payment_url',
            min_amount BIGINT NOT NULL DEFAULT 0,
            max_amount BIGINT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // P2.3: MiniApp ticket dual-tick read receipts & reactions
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ticket_meta (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            ticket_id BIGINT NOT NULL,
            message_id BIGINT NULL,
            read_by_user_at INT NULL,
            read_by_admin_at INT NULL,
            reaction VARCHAR(32) NULL,
            updated_at INT NOT NULL,
            UNIQUE KEY uniq_ticket_msg (ticket_id, message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

if (isset($pdo) && $pdo instanceof PDO) {
    migration_032_ops_sales_polish($pdo);
}
