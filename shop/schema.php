<?php

function shopEnsureSchema(PDO $pdo): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            parent_id INT NOT NULL DEFAULT 0,
            description TEXT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_suppliers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            base_url VARCHAR(255) NOT NULL,
            api_key VARCHAR(255) NOT NULL,
            category_id INT NULL,
            currency_rate DECIMAL(18,4) NOT NULL DEFAULT 1.0000,
            rate_mode ENUM('manual','auto_usdt') NOT NULL DEFAULT 'manual',
            default_markup_type ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
            default_markup_value DECIMAL(18,4) NOT NULL DEFAULT 20.0000,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_sync_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category_id INT NOT NULL,
            name VARCHAR(200) NOT NULL,
            description TEXT NULL,
            product_type ENUM('stock','manual','supplier_api') NOT NULL DEFAULT 'stock',
            price BIGINT NOT NULL DEFAULT 0,
            supplier_id INT NULL,
            supplier_product_id VARCHAR(128) NULL,
            supplier_base_price DECIMAL(18,4) NULL,
            supplier_stock INT NOT NULL DEFAULT 0,
            markup_type ENUM('percent','fixed') NULL,
            markup_value DECIMAL(18,4) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_shop_prod_cat (category_id),
            INDEX idx_shop_prod_sup (supplier_id, supplier_product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_stock_items (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            item_data TEXT NOT NULL,
            is_sold TINYINT(1) NOT NULL DEFAULT 0,
            order_code VARCHAR(40) NULL,
            sold_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_shop_stock_avail (product_id, is_sold)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_orders (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            order_code VARCHAR(40) NOT NULL UNIQUE,
            user_id VARCHAR(64) NOT NULL,
            product_id INT NOT NULL,
            product_name VARCHAR(200) NOT NULL,
            product_type VARCHAR(32) NOT NULL,
            quantity INT NOT NULL DEFAULT 1,
            unit_price BIGINT NOT NULL DEFAULT 0,
            total_price BIGINT NOT NULL DEFAULT 0,
            discount_code VARCHAR(64) NULL,
            discount_amount BIGINT NOT NULL DEFAULT 0,
            status ENUM('pending','completed','manual_pending','refunded','failed') NOT NULL DEFAULT 'pending',
            delivery_data MEDIUMTEXT NULL,
            customer_input TEXT NULL,
            supplier_order_id VARCHAR(128) NULL,
            source ENUM('bot','api') NOT NULL DEFAULT 'bot',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_shop_orders_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shop_api_keys (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL UNIQUE,
            api_key VARCHAR(128) NOT NULL UNIQUE,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Lightweight forward migration for existing installs
    try {
        $col = $pdo->query("SHOW COLUMNS FROM shop_suppliers LIKE 'rate_mode'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE shop_suppliers ADD COLUMN rate_mode ENUM('manual','auto_usdt') NOT NULL DEFAULT 'manual' AFTER currency_rate");
        }
        $catCol = $pdo->query("SHOW COLUMNS FROM shop_categories LIKE 'parent_id'")->fetch();
        if (!$catCol) {
            $pdo->exec("ALTER TABLE shop_categories ADD COLUMN parent_id INT NOT NULL DEFAULT 0 AFTER name");
        }
    } catch (Throwable $e) {
        // Ignore if table lacks privileges; schema above handles fresh installs
    }
}
