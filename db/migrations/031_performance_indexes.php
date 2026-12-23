<?php
/**
 * Migration 031 — Performance Composite Indexes
 * Adds idempotent composite indexes for hot webhook/cron queries (invoice, payment_report, product, category).
 */
return static function (PDO $pdo, $schema = null): void {
    $indexes = [
        ['invoice',        'idx_invoice_user_status',      '(`id_user`, `Status`)'],
        ['invoice',        'idx_invoice_autorenew_status', '(`auto_renew`, `Status`)'],
        ['payment_report', 'idx_payreport_status_delivery','(`payment_Status`, `delivery_status`)'],
        ['product',        'idx_product_loc_status',       '(`Location`, `status_product`)'],
        ['category',       'idx_category_parent',          '(`parent_id`)'],
    ];

    foreach ($indexes as [$table, $idxName, $cols]) {
        try {
            $tChk = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
            $tChk->execute([$table]);
            if ((int) $tChk->fetchColumn() === 0) {
                continue;
            }
            $iChk = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
            $iChk->execute([$table, $idxName]);
            if ((int) $iChk->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$idxName}` {$cols}");
            }
        } catch (Throwable $e) {
            error_log("Migration 031 index {$table}.{$idxName} skipped: " . $e->getMessage());
        }
    }
};
