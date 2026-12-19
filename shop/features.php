<?php

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/supplier_client.php';

function shopEnsureFeatureSchema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    shopEnsureSchema($pdo);
    $migrationFile = __DIR__ . '/../db/migrations/020_shop_pro_features.php';
    if (is_file($migrationFile)) {
        $fn = require $migrationFile;
        if (is_callable($fn)) {
            try {
                $fn($pdo, null);
            } catch (Throwable $e) {
                error_log('shopEnsureFeatureSchema warning: ' . $e->getMessage());
            }
        }
    }
}

function panel_audit_log(PDO $pdo, string $adminUser, string $action, string $targetType, string $targetId = '', array $meta = []): void
{
    try {
        shopEnsureFeatureSchema($pdo);
        $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        $ip = ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP))
            ? $cfIp
            : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $stmt = $pdo->prepare("
            INSERT INTO admin_audit_log (admin_user, action, target_type, target_id, metadata, ip_address)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $adminUser,
            $action,
            $targetType,
            $targetId,
            empty($meta) ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $ip,
        ]);
    } catch (Throwable $e) {
        error_log('panel_audit_log error: ' . $e->getMessage());
    }
}

function csv_safe_cell($value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

function shopGetEffectivePrice(PDO $pdo, array $product, ?string $userId = null): array
{
    shopEnsureFeatureSchema($pdo);
    $basePrice = max(0, (int) ($product['price'] ?? 0));
    $unitPrice = $basePrice;
    $flashTitle = null;
    $tierName = null;
    $tierPercent = 0.0;

    $prodId = (int) ($product['id'] ?? 0);
    $catId = (int) ($product['category_id'] ?? 0);

    $fStmt = $pdo->prepare("
        SELECT title, discount_type, discount_value
        FROM shop_flash_sales
        WHERE is_active = 1
          AND starts_at <= NOW()
          AND ends_at >= NOW()
          AND (product_id = ? OR (product_id IS NULL AND category_id = ?) OR (product_id IS NULL AND category_id IS NULL))
        ORDER BY (product_id IS NOT NULL) DESC, (category_id IS NOT NULL) DESC, id DESC
        LIMIT 1
    ");
    $fStmt->execute([$prodId, $catId]);
    $flash = $fStmt->fetch(PDO::FETCH_ASSOC);
    if ($flash) {
        $flashTitle = (string) $flash['title'];
        $fVal = (float) $flash['discount_value'];
        if ($flash['discount_type'] === 'fixed') {
            $unitPrice = max(0, $unitPrice - (int) round($fVal));
        } else {
            $pct = max(0.0, min(95.0, $fVal));
            $unitPrice = max(0, (int) round($unitPrice * (1.0 - $pct / 100.0)));
        }
    }

    if ($userId !== null && $userId !== '') {
        $tStmt = $pdo->prepare("
            SELECT tier_name, discount_percent
            FROM shop_reseller_tiers
            WHERE user_id = ? AND is_active = 1
            LIMIT 1
        ");
        $tStmt->execute([$userId]);
        $tier = $tStmt->fetch(PDO::FETCH_ASSOC);
        if ($tier && (float) $tier['discount_percent'] > 0) {
            $tierName = (string) $tier['tier_name'];
            $tierPercent = max(0.0, min(80.0, (float) $tier['discount_percent']));
            $unitPrice = max(0, (int) round($unitPrice * (1.0 - $tierPercent / 100.0)));
        }
    }

    return [
        'base_price' => $basePrice,
        'unit_price' => $unitPrice,
        'flash_sale' => $flashTitle,
        'reseller_tier' => $tierName,
        'reseller_discount_percent' => $tierPercent,
    ];
}

function shopValidateCoupon(PDO $pdo, string $rawCode, array $product, int $subtotal): array
{
    shopEnsureFeatureSchema($pdo);
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Empty coupon code'];
    }
    $stmt = $pdo->prepare("SELECT * FROM shop_coupons WHERE code = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
    $stmt->execute([$code]);
    $coupon = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$coupon) {
        return ['ok' => false, 'error' => 'Invalid coupon code'];
    }
    if (!empty($coupon['expires_at']) && strtotime((string) $coupon['expires_at']) < time()) {
        return ['ok' => false, 'error' => 'Coupon expired'];
    }
    if ((int) $coupon['max_uses'] > 0 && (int) $coupon['used_count'] >= (int) $coupon['max_uses']) {
        return ['ok' => false, 'error' => 'Coupon usage limit reached'];
    }
    if ((int) $coupon['min_order_amount'] > 0 && $subtotal < (int) $coupon['min_order_amount']) {
        return ['ok' => false, 'error' => 'Order subtotal below minimum for this coupon'];
    }
    if (!empty($coupon['product_id']) && (int) $coupon['product_id'] !== (int) ($product['id'] ?? 0)) {
        return ['ok' => false, 'error' => 'Coupon does not apply to this product'];
    }
    if (!empty($coupon['category_id']) && (int) $coupon['category_id'] !== (int) ($product['category_id'] ?? 0)) {
        return ['ok' => false, 'error' => 'Coupon does not apply to this category'];
    }

    $val = (float) $coupon['discount_value'];
    if ($coupon['discount_type'] === 'fixed') {
        $discount = min($subtotal, max(0, (int) round($val)));
    } else {
        $pct = max(0.0, min(100.0, $val));
        $discount = min($subtotal, max(0, (int) round($subtotal * ($pct / 100.0))));
    }

    return [
        'ok' => true,
        'coupon_id' => (int) $coupon['id'],
        'code' => $code,
        'discount_amount' => $discount,
    ];
}

function shopEmitOrderWebhook(PDO $pdo, array $order, string $event): void
{
    try {
        shopEnsureFeatureSchema($pdo);
        $userId = (string) ($order['user_id'] ?? '');
        if ($userId === '') {
            return;
        }
        $stmt = $pdo->prepare("
            SELECT webhook_url, webhook_secret
            FROM shop_reseller_tiers
            WHERE user_id = ? AND is_active = 1 AND webhook_url IS NOT NULL AND webhook_url != ''
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $tier = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$tier || !supplierIsSafeUrl((string) $tier['webhook_url'])) {
            return;
        }

        $payload = json_encode([
            'event' => $event,
            'timestamp' => time(),
            'order' => [
                'order_code' => $order['order_code'] ?? '',
                'product_id' => (int) ($order['product_id'] ?? 0),
                'product_name' => $order['product_name'] ?? '',
                'quantity' => (int) ($order['quantity'] ?? 1),
                'total_price' => (int) ($order['total_price'] ?? 0),
                'status' => $order['status'] ?? '',
                'delivery' => $order['delivery_data'] ?? '',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type: application/json'];
        $secret = (string) ($tier['webhook_secret'] ?? '');
        if ($secret !== '') {
            $ts = (string) time();
            $sig = hash_hmac('sha256', $ts . '.' . $payload, $secret);
            $headers[] = "X-Shop-Signature: t={$ts},v1={$sig}";
        }

        $ch = curl_init((string) $tier['webhook_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        curl_close($ch);
    } catch (Throwable $e) {
        error_log('shopEmitOrderWebhook error: ' . $e->getMessage());
    }
}

function shopPurchaseBundle(PDO $pdo, string $userId, int $bundleId, string $source = 'bot'): array
{
    shopEnsureFeatureSchema($pdo);
    $bStmt = $pdo->prepare("SELECT * FROM shop_bundles WHERE id = ? AND is_active = 1 LIMIT 1");
    $bStmt->execute([$bundleId]);
    $bundle = $bStmt->fetch(PDO::FETCH_ASSOC);
    if (!$bundle) {
        return ['ok' => false, 'error' => 'Bundle not found'];
    }
    $items = $pdo->prepare("
        SELECT bi.product_id, bi.quantity, p.name, p.product_type
        FROM shop_bundle_items bi
        INNER JOIN shop_products p ON p.id = bi.product_id
        WHERE bi.bundle_id = ?
    ");
    $items->execute([$bundleId]);
    $bundleItems = $items->fetchAll(PDO::FETCH_ASSOC);
    if (empty($bundleItems)) {
        return ['ok' => false, 'error' => 'Bundle has no items'];
    }

    $bundlePrice = max(0, (int) $bundle['bundle_price']);
    $orderCode = 'BND-' . strtoupper(bin2hex(random_bytes(4)));

    $pdo->beginTransaction();
    try {
        $uStmt = $pdo->prepare("SELECT id, Balance FROM user WHERE id = ? FOR UPDATE");
        $uStmt->execute([$userId]);
        $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$userRow || (int) $userRow['Balance'] < $bundlePrice) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Insufficient balance'];
        }

        $deliveredParts = [];
        foreach ($bundleItems as $item) {
            $qty = max(1, (int) $item['quantity']);
            if ($item['product_type'] !== 'stock') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Bundles support auto-stock products only'];
            }
            $sStmt = $pdo->prepare("SELECT id, item_data FROM shop_stock_items WHERE product_id = ? AND is_sold = 0 ORDER BY id ASC LIMIT ? FOR UPDATE");
            $sStmt->bindValue(1, (int) $item['product_id'], PDO::PARAM_INT);
            $sStmt->bindValue(2, $qty, PDO::PARAM_INT);
            $sStmt->execute();
            $rows = $sStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) < $qty) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Out of stock for ' . $item['name']];
            }
            $ids = array_map(fn($r) => (int) $r['id'], $rows);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE shop_stock_items SET is_sold = 1, order_code = ?, sold_at = NOW() WHERE id IN ($ph)")
                ->execute(array_merge([$orderCode], $ids));
            $deliveredParts[] = $item['name'] . ":\n" . implode("\n", array_map(fn($r) => $r['item_data'], $rows));
        }

        $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ?")->execute([$bundlePrice, $userId]);
        $deliveryText = implode("\n\n", $deliveredParts);
        $pdo->prepare("
            INSERT INTO shop_orders (order_code, user_id, product_id, product_name, product_type, quantity, unit_price, total_price, status, delivery_data, source)
            VALUES (?, ?, 0, ?, 'bundle', 1, ?, ?, 'completed', ?, ?)
        ")->execute([$orderCode, $userId, (string) $bundle['name'], $bundlePrice, $bundlePrice, $deliveryText, $source]);

        $pdo->commit();
        return ['ok' => true, 'order_code' => $orderCode, 'total_price' => $bundlePrice, 'delivery_data' => $deliveryText];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('shopPurchaseBundle error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Bundle purchase failed'];
    }
}

function shopRedeemVoucher(PDO $pdo, string $userId, string $rawCode): array
{
    shopEnsureFeatureSchema($pdo);
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Voucher code required'];
    }

    $pdo->beginTransaction();
    try {
        $vStmt = $pdo->prepare("SELECT * FROM shop_vouchers WHERE code = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
        $vStmt->execute([$code]);
        $voucher = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!$voucher) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Invalid voucher'];
        }
        if (!empty($voucher['expires_at']) && strtotime((string) $voucher['expires_at']) < time()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Voucher expired'];
        }
        if ((int) $voucher['max_uses'] > 0 && (int) $voucher['used_count'] >= (int) $voucher['max_uses']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Voucher limit reached'];
        }
        $chk = $pdo->prepare("SELECT id FROM shop_voucher_redemptions WHERE voucher_id = ? AND user_id = ? LIMIT 1");
        $chk->execute([(int) $voucher['id'], $userId]);
        if ($chk->fetchColumn()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'You already redeemed this voucher'];
        }

        $amount = max(0, (int) $voucher['amount']);
        $pdo->prepare("INSERT INTO shop_voucher_redemptions (voucher_id, user_id) VALUES (?, ?)")->execute([(int) $voucher['id'], $userId]);
        $pdo->prepare("UPDATE shop_vouchers SET used_count = used_count + 1 WHERE id = ?")->execute([(int) $voucher['id']]);
        $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$amount, $userId]);
        $pdo->commit();
        return ['ok' => true, 'amount' => $amount, 'code' => $code];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('shopRedeemVoucher error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Voucher redemption failed'];
    }
}

function shopClaimDailyCheckin(PDO $pdo, string $userId, int $baseReward = 500, int $streakBonus = 200): array
{
    shopEnsureFeatureSchema($pdo);
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));

    $pdo->beginTransaction();
    try {
        $chk = $pdo->prepare("SELECT id FROM shop_checkins WHERE user_id = ? AND checkin_date = ? LIMIT 1");
        $chk->execute([$userId, $today]);
        if ($chk->fetchColumn()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Already checked in today'];
        }
        $prev = $pdo->prepare("SELECT streak FROM shop_checkins WHERE user_id = ? AND checkin_date = ? LIMIT 1");
        $prev->execute([$userId, $yesterday]);
        $prevStreak = (int) ($prev->fetchColumn() ?: 0);
        $streak = $prevStreak + 1;
        $reward = $baseReward + (min(7, $streak - 1) * $streakBonus);

        $pdo->prepare("INSERT INTO shop_checkins (user_id, checkin_date, streak, reward_amount) VALUES (?, ?, ?, ?)")
            ->execute([$userId, $today, $streak, $reward]);
        $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$reward, $userId]);
        $pdo->commit();
        return ['ok' => true, 'streak' => $streak, 'reward' => $reward];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('shopClaimDailyCheckin error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Check-in failed'];
    }
}
