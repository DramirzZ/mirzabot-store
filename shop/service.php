<?php

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/supplier_client.php';
require_once __DIR__ . '/features.php';
require_once __DIR__ . '/pricing_engine.php';

function shopProductStockCount(PDO $pdo, array $product): int
{
    $type = (string) ($product['product_type'] ?? 'stock');
    if ($type === 'manual') {
        return 999999;
    }
    if ($type === 'supplier_api') {
        return max(0, (int) ($product['supplier_stock'] ?? 0));
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM shop_stock_items WHERE product_id = ? AND is_sold = 0");
    $stmt->execute([(int) $product['id']]);
    return (int) $stmt->fetchColumn();
}

function shopGenerateOrderCode(): string
{
    return 'SHP-' . strtoupper(bin2hex(random_bytes(4)));
}

function shopGetOrCreateApiKey(PDO $pdo, string $userId, bool $regenerate = false): string
{
    shopEnsureSchema($pdo);
    $stmt = $pdo->prepare("SELECT api_key FROM shop_api_keys WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $existing = $stmt->fetchColumn();
    if ($existing && !$regenerate) {
        return (string) $existing;
    }

    $newKey = 'SHOP_' . bin2hex(random_bytes(16));
    $hashedKey = 'sha256:' . hash('sha256', $newKey);
    if ($existing) {
        $upd = $pdo->prepare("UPDATE shop_api_keys SET api_key = ?, is_active = 1, created_at = NOW() WHERE user_id = ?");
        $upd->execute([$hashedKey, $userId]);
    } else {
        $ins = $pdo->prepare("INSERT INTO shop_api_keys (user_id, api_key, is_active) VALUES (?, ?, 1)");
        $ins->execute([$userId, $hashedKey]);
    }
    return $newKey;
}

function shopFindUserByApiKey(PDO $pdo, string $apiKey): ?array
{
    shopEnsureSchema($pdo);
    $hashedKey = 'sha256:' . hash('sha256', $apiKey);
    $stmt = $pdo->prepare("SELECT user_id, api_key FROM shop_api_keys WHERE api_key = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$hashedKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        // Backwards-compatible lookup for legacy plaintext keys; auto-upgrade to hashed on first valid hit.
        $legacyStmt = $pdo->prepare("SELECT user_id, api_key FROM shop_api_keys WHERE api_key = ? AND is_active = 1 LIMIT 1");
        $legacyStmt->execute([$apiKey]);
        $legacyRow = $legacyStmt->fetch(PDO::FETCH_ASSOC);
        if ($legacyRow && hash_equals((string) $legacyRow['api_key'], $apiKey)) {
            $row = $legacyRow;
            $pdo->prepare("UPDATE shop_api_keys SET api_key = ? WHERE user_id = ? AND api_key = ?")->execute([$hashedKey, $legacyRow['user_id'], $apiKey]);
        }
    }
    if (!$row) {
        return null;
    }
    $userId = $row['user_id'];
    $pdo->prepare("UPDATE shop_api_keys SET last_used_at = NOW() WHERE user_id = ?")->execute([$userId]);
    $uStmt = $pdo->prepare("SELECT * FROM user WHERE id = ? LIMIT 1");
    $uStmt->execute([$userId]);
    $user = $uStmt->fetch(PDO::FETCH_ASSOC);
    return $user ?: null;
}

function shopPurchaseProduct(
    PDO $pdo,
    string $userId,
    int $productId,
    int $quantity = 1,
    string $customerInput = '',
    string $source = 'bot',
    string $couponCode = ''
): array {
    shopEnsureSchema($pdo);
    $quantity = max(1, min(50, $quantity));

    $pStmt = $pdo->prepare("SELECT * FROM shop_products WHERE id = ? AND is_active = 1 LIMIT 1");
    $pStmt->execute([$productId]);
    $product = $pStmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        return ['ok' => false, 'code' => 'NOT_FOUND', 'error' => 'Product not found'];
    }

    $pricing = shopGetEffectivePrice($pdo, $product, $userId);
    $unitPrice = (int) $pricing['unit_price'];
    $subtotal = $unitPrice * $quantity;
    $totalPrice = $subtotal;
    $appliedCouponCode = null;
    $discountAmount = 0;
    $orderCode = shopGenerateOrderCode();
    $type = (string) $product['product_type'];

    $pdo->beginTransaction();
    try {
        // Lock user row BEFORE coupon row to maintain consistent lock order and avoid deadlocks
        $uStmt = $pdo->prepare("SELECT id, Balance, username FROM user WHERE id = ? FOR UPDATE");
        $uStmt->execute([$userId]);
        $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$userRow) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'USER_NOT_FOUND', 'error' => 'User not found'];
        }
        if (trim($couponCode) !== '') {
            $couponRes = shopValidateCoupon($pdo, $couponCode, $product, $subtotal);
            if (empty($couponRes['ok'])) {
                $pdo->rollBack();
                shopRecordCouponFailure($pdo, $userId);
                return ['ok' => false, 'code' => 'INVALID_COUPON', 'error' => $couponRes['error'] ?? 'Invalid coupon'];
            }
            $appliedCouponCode = (string) $couponRes['code'];
            $discountAmount = (int) $couponRes['discount_amount'];
            $totalPrice = max(0, $subtotal - $discountAmount);
            $marginCheck = shopEvaluateMargin($pdo, $product, $totalPrice, $quantity);
            if (!$marginCheck['allowed']) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'MARGIN_FLOOR', 'error' => 'Discount exceeds minimum allowed margin floor'];
            }
            $pdo->prepare("UPDATE shop_coupons SET used_count = used_count + 1 WHERE id = ?")->execute([(int) $couponRes['coupon_id']]);
        }

        $balance = (int) ($userRow['Balance'] ?? 0);
        if ($balance < $totalPrice) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'code' => 'INSUFFICIENT_BALANCE',
                'error' => 'Insufficient balance',
                'need' => $totalPrice,
                'have' => $balance,
            ];
        }

        $deliveryData = '';
        $status = 'completed';

        if ($type === 'stock') {
            $sStmt = $pdo->prepare("SELECT id, item_data FROM shop_stock_items WHERE product_id = ? AND is_sold = 0 ORDER BY id ASC LIMIT ? FOR UPDATE");
            $sStmt->bindValue(1, $productId, PDO::PARAM_INT);
            $sStmt->bindValue(2, $quantity, PDO::PARAM_INT);
            $sStmt->execute();
            $rows = $sStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) < $quantity) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'OUT_OF_STOCK', 'error' => 'Out of stock'];
            }
            $ids = array_map(fn($r) => (int) $r['id'], $rows);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $updStock = $pdo->prepare("UPDATE shop_stock_items SET is_sold = 1, order_code = ?, sold_at = NOW() WHERE id IN ($placeholders)");
            $updStock->execute(array_merge([$orderCode], $ids));
            $deliveryData = implode("\n", array_map(fn($r) => $r['item_data'], $rows));
            $status = 'completed';
        } elseif ($type === 'manual') {
            $status = 'manual_pending';
            $deliveryData = '';
        } elseif ($type === 'supplier_api') {
            if ((int) ($product['supplier_stock'] ?? 0) < $quantity) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'OUT_OF_STOCK', 'error' => 'Supplier product out of stock'];
            }
            $status = 'pending';
        }

        // Deduct wallet balance atomically
        $newBalance = $balance - $totalPrice;
        $pdo->prepare("UPDATE user SET Balance = ? WHERE id = ?")->execute([$newBalance, $userId]);

        $insOrder = $pdo->prepare("
            INSERT INTO shop_orders
            (order_code, user_id, product_id, product_name, product_type, quantity, unit_price, total_price, discount_code, discount_amount, status, delivery_data, customer_input, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insOrder->execute([
            $orderCode,
            $userId,
            $productId,
            $product['name'],
            $type,
            $quantity,
            $unitPrice,
            $totalPrice,
            $appliedCouponCode,
            $discountAmount,
            $status,
            $deliveryData,
            $customerInput,
            $source,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'code' => 'DB_ERROR', 'error' => $e->getMessage()];
    }

    // For supplier_api: execute external HTTP order outside DB lock; refund automatically on failure
    if ($type === 'supplier_api') {
        $supStmt = $pdo->prepare("SELECT * FROM shop_suppliers WHERE id = ? LIMIT 1");
        $supStmt->execute([(int) $product['supplier_id']]);
        $supplier = $supStmt->fetch(PDO::FETCH_ASSOC);

        if (!$supplier) {
            shopRefundOrder($pdo, $orderCode, 'Supplier configuration missing');
            return ['ok' => false, 'code' => 'SUPPLIER_ERROR', 'error' => 'Supplier not configured', 'refunded' => true, 'total_price' => $totalPrice];
        }

        $supRes = supplierPlaceOrder($supplier, (string) $product['supplier_product_id'], $quantity);
        if (empty($supRes['ok'])) {
            shopRefundOrder($pdo, $orderCode, (string) ($supRes['error'] ?? 'Upstream order failed'));
            return [
                'ok' => false,
                'code' => 'SUPPLIER_ERROR',
                'error' => (string) ($supRes['error'] ?? 'Upstream order failed'),
                'refunded' => true,
                'total_price' => $totalPrice,
            ];
        }

        $deliveryData = (string) ($supRes['delivery_data'] ?? '');
        $supOrderId = (string) ($supRes['supplier_order_id'] ?? '');
        $pdo->prepare("UPDATE shop_orders SET status = 'completed', delivery_data = ?, supplier_order_id = ? WHERE order_code = ?")
            ->execute([$deliveryData, $supOrderId, $orderCode]);
        $pdo->prepare("UPDATE shop_products SET supplier_stock = GREATEST(0, supplier_stock - ?) WHERE id = ?")
            ->execute([$quantity, $productId]);
        $status = 'completed';
    }

    return [
        'ok' => true,
        'order_code' => $orderCode,
        'product_name' => $product['name'],
        'product_type' => $type,
        'quantity' => $quantity,
        'total_price' => $totalPrice,
        'status' => $status,
        'delivery_data' => $deliveryData,
    ];
}

function shopRefundOrder(PDO $pdo, string $orderCode, string $reason = ''): bool
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM shop_orders WHERE order_code = ? FOR UPDATE");
        $stmt->execute([$orderCode]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['status'] === 'refunded') {
            $pdo->rollBack();
            return false;
        }
        $pdo->prepare("UPDATE shop_orders SET status = 'refunded', delivery_data = ? WHERE order_code = ?")
            ->execute([$reason, $orderCode]);
        $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")
            ->execute([(int) $order['total_price'], $order['user_id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function shopCompleteManualOrder(PDO $pdo, string $orderCode, string $deliveryText): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM shop_orders WHERE order_code = ? LIMIT 1");
    $stmt->execute([$orderCode]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order || $order['status'] !== 'manual_pending') {
        return null;
    }
    $pdo->prepare("UPDATE shop_orders SET status = 'completed', delivery_data = ? WHERE order_code = ?")
        ->execute([$deliveryText, $orderCode]);
    $order['status'] = 'completed';
    $order['delivery_data'] = $deliveryText;
    return $order;
}

function shopRecoverOrder(PDO $pdo, string $userId, string $orderCode): ?array
{
    shopEnsureSchema($pdo);
    $stmt = $pdo->prepare("SELECT * FROM shop_orders WHERE order_code = ? AND user_id = ? LIMIT 1");
    $stmt->execute([trim($orderCode), $userId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return null;
    }

    // If it was a supplier API order and delivery_data is empty, try live recovery from supplier
    if ($order['product_type'] === 'supplier_api' && !empty($order['supplier_order_id']) && trim((string) $order['delivery_data']) === '') {
        $pStmt = $pdo->prepare("SELECT supplier_id FROM shop_products WHERE id = ? LIMIT 1");
        $pStmt->execute([(int) $order['product_id']]);
        $supId = (int) $pStmt->fetchColumn();
        if ($supId > 0) {
            $sStmt = $pdo->prepare("SELECT * FROM shop_suppliers WHERE id = ? LIMIT 1");
            $sStmt->execute([$supId]);
            $supplier = $sStmt->fetch(PDO::FETCH_ASSOC);
            if ($supplier) {
                $remote = supplierFetchOrderDetails($supplier, (string) $order['supplier_order_id']);
                if (empty($remote['error']) && !empty($remote['data'])) {
                    $delivery = json_encode($remote['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                    $pdo->prepare("UPDATE shop_orders SET delivery_data = ? WHERE order_code = ?")->execute([$delivery, $order['order_code']]);
                    $order['delivery_data'] = $delivery;
                }
            }
        }
    }

    return $order;
}
