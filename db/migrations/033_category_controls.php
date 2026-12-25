<?php
declare(strict_types=1);

/**
 * Migration 033 — Per-Category Sales & Renew Controls
 * Supports active | renew_only | paused status, custom pause message,
 * hide_in_buy flag, allow_discount toggle, and max_buy_per_user cap.
 */
return static function (PDO $pdo, $schema = null): void {
    $addCol = static function (string $col, string $def) use ($pdo): void {
        try {
            $exists = $pdo->query("SHOW COLUMNS FROM `category` LIKE " . $pdo->quote($col))->fetch();
            if (!$exists) {
                $pdo->exec("ALTER TABLE `category` ADD COLUMN `{$col}` {$def}");
            }
        } catch (Throwable $e) {
            error_log("Migration 033 category.{$col}: " . $e->getMessage());
        }
    };

    $addCol('sales_status', "VARCHAR(20) NOT NULL DEFAULT 'active'");
    $addCol('pause_message', 'VARCHAR(500) NULL DEFAULT NULL');
    $addCol('hide_in_buy', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addCol('allow_discount', 'TINYINT(1) NOT NULL DEFAULT 1');
    $addCol('max_buy_per_user', 'INT NOT NULL DEFAULT 0');
};
