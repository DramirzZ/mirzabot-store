<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../shop/schema.php';
require_once __DIR__ . '/../shop/supplier_client.php';

shopEnsureSchema($pdo);

$suppliers = $pdo->query("SELECT id, name FROM shop_suppliers WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
foreach ($suppliers as $supplier) {
    $res = supplierSyncProducts($pdo, (int) $supplier['id']);
    if (!empty($res['ok'])) {
        error_log("[shop_sync] {$supplier['name']}: synced {$res['synced']} products");
    } else {
        error_log("[shop_sync] {$supplier['name']} error: " . ($res['error'] ?? 'unknown'));
    }
}
