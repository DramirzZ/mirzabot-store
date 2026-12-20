<?php
/**
 * Migration 030 — Payment Delivery Atomicity (`delivery_status`)
 * Separates `delivery_status` (`pending` | `claiming` | `done` | `failed`) from `payment_Status`
 * so webhook/callback retries can safely recover transient `DirectPayment()` failures
 * without double-delivering or losing paid orders.
 */
return static function (PDO $pdo, $schema = null): void {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_report' AND COLUMN_NAME = 'delivery_status'"
    );
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `payment_report` ADD COLUMN `delivery_status` VARCHAR(20) NOT NULL DEFAULT 'pending'");
        // Mark historical already-paid records as done so they are not re-delivered
        $pdo->exec("UPDATE `payment_report` SET `delivery_status` = 'done' WHERE `payment_Status` = 'paid'");
    }
};
