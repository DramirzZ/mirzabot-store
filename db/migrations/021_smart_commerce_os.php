<?php

return static function (PDO $pdo, $schema = null): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_product_costs (
            product_id INT PRIMARY KEY,
            cost_price BIGINT NOT NULL DEFAULT 0,
            min_margin_percent DECIMAL(5,2) NOT NULL DEFAULT 10.00,
            dead_stock_days INT NOT NULL DEFAULT 21,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_trust_scores (
            user_id VARCHAR(64) PRIMARY KEY,
            trust_score INT NOT NULL DEFAULT 50,
            vip_tier VARCHAR(24) NOT NULL DEFAULT 'standard',
            cashback_multiplier DECIMAL(4,2) NOT NULL DEFAULT 1.00,
            failed_coupon_attempts INT NOT NULL DEFAULT 0,
            last_attempt_at DATETIME NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_winback_campaigns (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(150) NOT NULL,
            inactive_days INT NOT NULL DEFAULT 30,
            coupon_code VARCHAR(64) NULL,
            message_template TEXT NOT NULL,
            estimated_count INT NOT NULL DEFAULT 0,
            status ENUM('draft','queued','sent') NOT NULL DEFAULT 'draft',
            created_by VARCHAR(100) NOT NULL DEFAULT 'admin',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
