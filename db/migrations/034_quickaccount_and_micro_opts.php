<?php
declare(strict_types=1);

/**
 * Migration 034: Quick Account columns on invoice + operational micro-options
 * (card_protect_content, wallet_preset_amounts, auto_pause_fail_threshold).
 */
return static function (PDO $pdo, $schema = null): void {
    $addCol = static function (string $table, string $col, string $def) use ($pdo): void {
        try {
            $chk = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($col));
            if ($chk && $chk->rowCount() === 0) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
            }
        } catch (Throwable $e) {
            error_log("Migration 034 addCol {$table}.{$col}: " . $e->getMessage());
        }
    };

    $addCol('invoice', 'issued_by_admin_id', "VARCHAR(64) NULL DEFAULT NULL");
    $addCol('invoice', 'billing_mode', "VARCHAR(32) NULL DEFAULT NULL");

    $seed = [
        'card_protect_content'      => '0',
        'wallet_preset_amounts'     => '50000,100000,200000,500000',
        'auto_pause_fail_threshold' => '3',
    ];
    try {
        if (function_exists('config_get') && function_exists('config_set')) {
            foreach ($seed as $k => $v) {
                if (config_get('setting', $k, null) === null) {
                    config_set('setting', $k, $v);
                }
            }
        }
    } catch (Throwable $e) {
        error_log("Migration 034 seed setting: " . $e->getMessage());
    }
};
