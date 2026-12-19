<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../shop/features.php';

shopEnsureFeatureSchema($pdo);

$lowStockThreshold = 5;
$manualWaitMinutes = 15;
$cooldownSeconds = 3600;

$shouldSendAlert = function (string $key) use ($pdo, $cooldownSeconds): bool {
    $stmt = $pdo->prepare("SELECT last_sent_at FROM shop_alert_state WHERE alert_key = ? LIMIT 1");
    $stmt->execute([$key]);
    $last = $stmt->fetchColumn();
    if ($last && (time() - strtotime((string) $last)) < $cooldownSeconds) {
        return false;
    }
    $pdo->prepare("
        INSERT INTO shop_alert_state (alert_key, last_sent_at) VALUES (?, NOW())
        ON DUPLICATE KEY UPDATE last_sent_at = NOW()
    ")->execute([$key]);
    return true;
};

$lines = [];

$lowProducts = $pdo->query("
    SELECT p.id, p.name,
           (SELECT COUNT(*) FROM shop_stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS avail
    FROM shop_products p
    WHERE p.is_active = 1 AND p.product_type = 'stock'
    HAVING avail <= {$lowStockThreshold}
    ORDER BY avail ASC
    LIMIT 20
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($lowProducts as $p) {
    if ($shouldSendAlert('low_stock:' . (int) $p['id'])) {
        $lines[] = "📦 Low stock: <b>" . htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8') . "</b> (" . (int) $p['avail'] . " left)";
    }
}

$pendingManual = $pdo->query("
    SELECT order_code, product_name, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS wait_min
    FROM shop_orders
    WHERE status = 'manual_pending' AND created_at <= DATE_SUB(NOW(), INTERVAL {$manualWaitMinutes} MINUTE)
    ORDER BY created_at ASC
    LIMIT 20
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($pendingManual as $o) {
    if ($shouldSendAlert('manual_order:' . (string) $o['order_code'])) {
        $lines[] = "⏳ Pending manual order <code>" . htmlspecialchars((string) $o['order_code'], ENT_QUOTES, 'UTF-8') . "</code> (" . (int) $o['wait_min'] . "m)";
    }
}

if (!empty($lines)) {
    $msg = "<b>Shop Alerts</b>\n\n" . implode("\n", $lines);
    $admins = $pdo->query("SELECT id_admin FROM admin WHERE rule = 'administrator'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($admins as $adminId) {
        if (is_numeric($adminId)) {
            sendmessage($adminId, $msg, null, 'HTML');
        }
    }
}
