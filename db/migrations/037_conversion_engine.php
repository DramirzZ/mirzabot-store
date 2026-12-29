<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS conversion_nudges (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            stage VARCHAR(40) NOT NULL,
            voucher_code VARCHAR(64) NOT NULL DEFAULT '',
            discount_pct INT NOT NULL DEFAULT 0,
            sent_at INT UNSIGNED NOT NULL DEFAULT 0,
            converted_at INT UNSIGNED NOT NULL DEFAULT 0,
            converted_order_id VARCHAR(64) NOT NULL DEFAULT '',
            converted_amount BIGINT NOT NULL DEFAULT 0,
            meta TEXT NULL,
            UNIQUE KEY uniq_user_stage (user_id, stage),
            KEY idx_stage_sent (stage, sent_at),
            KEY idx_conv_pending (converted_at, sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
