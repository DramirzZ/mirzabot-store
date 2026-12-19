<?php

require_once __DIR__ . '/features.php';

function shopEnsureSmartSchema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    shopEnsureFeatureSchema($pdo);
    $file = __DIR__ . '/../db/migrations/021_smart_commerce_os.php';
    if (is_file($file)) {
        $fn = require $file;
        if (is_callable($fn)) {
            try {
                $fn($pdo, null);
            } catch (Throwable $e) {
                error_log('shopEnsureSmartSchema warning: ' . $e->getMessage());
            }
        }
    }
}

function shopEvaluateMargin(PDO $pdo, array $product, int $proposedTotal, int $quantity): array
{
    shopEnsureSmartSchema($pdo);
    $prodId = (int) ($product['id'] ?? 0);
    $qty = max(1, $quantity);

    $stmt = $pdo->prepare("SELECT cost_price, min_margin_percent FROM shop_product_costs WHERE product_id = ? LIMIT 1");
    $stmt->execute([$prodId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $unitCost = $row ? max(0, (int) $row['cost_price']) : 0;
    $minMarginPct = $row ? max(0.0, (float) $row['min_margin_percent']) : 0.0;
    $totalCost = $unitCost * $qty;

    if ($totalCost <= 0) {
        return [
            'has_cost' => false,
            'allowed' => true,
            'unit_cost' => 0,
            'gross_profit' => $proposedTotal,
            'margin_percent' => null,
            'safe_floor_total' => 0,
        ];
    }

    $grossProfit = $proposedTotal - $totalCost;
    $marginPct = $proposedTotal > 0 ? round(($grossProfit / $proposedTotal) * 100.0, 2) : -100.0;
    $safeFloorTotal = (int) ceil($totalCost / max(0.05, 1.0 - ($minMarginPct / 100.0)));
    $allowed = $proposedTotal >= $safeFloorTotal;

    return [
        'has_cost' => true,
        'allowed' => $allowed,
        'unit_cost' => $unitCost,
        'gross_profit' => $grossProfit,
        'margin_percent' => $marginPct,
        'safe_floor_total' => $safeFloorTotal,
    ];
}

function shopComputeTrustScore(PDO $pdo, string $userId): array
{
    shopEnsureSmartSchema($pdo);

    $oStmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_cnt,
            SUM(CASE WHEN status = 'refunded' THEN 1 ELSE 0 END) AS refunded_cnt
        FROM shop_orders
        WHERE user_id = ?
    ");
    $oStmt->execute([$userId]);
    $orders = $oStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $completed = (int) ($orders['completed_cnt'] ?? 0);
    $refunded = (int) ($orders['refunded_cnt'] ?? 0);

    $cStmt = $pdo->prepare("SELECT COALESCE(MAX(streak), 0) FROM shop_checkins WHERE user_id = ?");
    $cStmt->execute([$userId]);
    $streak = (int) $cStmt->fetchColumn();

    $tStmt = $pdo->prepare("SELECT failed_coupon_attempts, last_attempt_at FROM shop_trust_scores WHERE user_id = ? LIMIT 1");
    $tStmt->execute([$userId]);
    $prev = $tStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $failedAttempts = (int) ($prev['failed_coupon_attempts'] ?? 0);
    $lastAttempt = $prev['last_attempt_at'] ?? null;

    $recentAbuse = $lastAttempt && (time() - strtotime((string) $lastAttempt)) < 3600 ? $failedAttempts : 0;

    $score = 45 + min(35, $completed * 5) + min(15, $streak * 2) - min(30, $refunded * 8) - min(25, $recentAbuse * 5);
    $score = max(0, min(100, $score));

    if ($score >= 85) {
        $tier = 'platinum';
        $mult = 1.60;
    } elseif ($score >= 70) {
        $tier = 'gold';
        $mult = 1.35;
    } elseif ($score >= 55) {
        $tier = 'silver';
        $mult = 1.15;
    } else {
        $tier = 'standard';
        $mult = 1.00;
    }

    $pdo->prepare("
        INSERT INTO shop_trust_scores (user_id, trust_score, vip_tier, cashback_multiplier, failed_coupon_attempts, last_attempt_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            trust_score = VALUES(trust_score),
            vip_tier = VALUES(vip_tier),
            cashback_multiplier = VALUES(cashback_multiplier)
    ")->execute([$userId, $score, $tier, $mult, $failedAttempts, $lastAttempt]);

    return [
        'trust_score' => $score,
        'vip_tier' => $tier,
        'cashback_multiplier' => $mult,
        'throttled' => $recentAbuse >= 8,
    ];
}

function shopRecordCouponFailure(PDO $pdo, string $userId): void
{
    try {
        shopEnsureSmartSchema($pdo);
        $pdo->prepare("
            INSERT INTO shop_trust_scores (user_id, failed_coupon_attempts, last_attempt_at)
            VALUES (?, 1, NOW())
            ON DUPLICATE KEY UPDATE
                failed_coupon_attempts = IF(last_attempt_at IS NULL OR TIMESTAMPDIFF(SECOND, last_attempt_at, NOW()) >= 3600, 1, failed_coupon_attempts + 1),
                last_attempt_at = NOW()
        ")->execute([$userId]);
    } catch (Throwable $e) {
        error_log('shopRecordCouponFailure error: ' . $e->getMessage());
    }
}

function shopGetCommercePulse(PDO $pdo, int $churnDays = 30, int $deadStockDays = 21): array
{
    shopEnsureSmartSchema($pdo);
    $churnDays = max(7, min(365, $churnDays));
    $deadStockDays = max(7, min(365, $deadStockDays));

    $days = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $days[$d] = ['rev' => 0, 'profit' => 0];
    }

    $orderRows = $pdo->query("
        SELECT DATE(o.created_at) AS d, o.total_price, o.quantity, COALESCE(c.cost_price, 0) AS cost_price
        FROM shop_orders o
        LEFT JOIN shop_product_costs c ON c.product_id = o.product_id
        WHERE o.status IN ('completed','manual_pending')
          AND o.created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    ")->fetchAll(PDO::FETCH_ASSOC);

    $totalRev14 = 0;
    $totalProfit14 = 0;
    foreach ($orderRows as $r) {
        $d = (string) $r['d'];
        $rev = max(0, (int) $r['total_price']);
        $cost = max(0, (int) $r['cost_price']) * max(1, (int) $r['quantity']);
        $profit = $rev - $cost;
        $totalRev14 += $rev;
        $totalProfit14 += $profit;
        if (isset($days[$d])) {
            $days[$d]['rev'] += $rev;
            $days[$d]['profit'] += $profit;
        }
    }

    $avgMargin = $totalRev14 > 0 ? round(($totalProfit14 / $totalRev14) * 100.0, 1) : 0.0;

    $deadStock = $pdo->prepare("
        SELECT p.id, p.name, p.price, COALESCE(c.cost_price, 0) AS cost_price,
               (SELECT COUNT(*) FROM shop_stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS avail,
               (SELECT MAX(o.created_at) FROM shop_orders o WHERE o.product_id = p.id AND o.status = 'completed') AS last_sold
        FROM shop_products p
        LEFT JOIN shop_product_costs c ON c.product_id = p.id
        WHERE p.is_active = 1 AND p.product_type = 'stock'
        HAVING avail > 0 AND (last_sold IS NULL OR last_sold < DATE_SUB(NOW(), INTERVAL ? DAY))
        ORDER BY avail DESC
        LIMIT 12
    ");
    $deadStock->bindValue(1, $deadStockDays, PDO::PARAM_INT);
    $deadStock->execute();

    $churnRisk = $pdo->prepare("
        SELECT o.user_id, MAX(u.username) AS username, COUNT(*) AS past_orders,
               COALESCE(SUM(o.total_price), 0) AS lifetime_value, MAX(o.created_at) AS last_order
        FROM shop_orders o
        LEFT JOIN user u ON u.id = o.user_id
        WHERE o.status = 'completed'
        GROUP BY o.user_id
        HAVING MAX(o.created_at) < DATE_SUB(NOW(), INTERVAL ? DAY)
        ORDER BY lifetime_value DESC
        LIMIT 15
    ");
    $churnRisk->bindValue(1, $churnDays, PDO::PARAM_INT);
    $churnRisk->execute();

    $marginRows = $pdo->query("
        SELECT p.id, p.name, p.price, COALESCE(c.cost_price, 0) AS cost_price,
               COALESCE(c.min_margin_percent, 10) AS min_margin_percent
        FROM shop_products p
        LEFT JOIN shop_product_costs c ON c.product_id = p.id
        WHERE p.is_active = 1
        ORDER BY p.id DESC
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'series' => $days,
        'rev_14d' => $totalRev14,
        'profit_14d' => $totalProfit14,
        'avg_margin_pct' => $avgMargin,
        'dead_stock' => $deadStock->fetchAll(PDO::FETCH_ASSOC),
        'churn_risk' => $churnRisk->fetchAll(PDO::FETCH_ASSOC),
        'margins' => $marginRows,
    ];
}

function renderSvgSparkline(array $values, string $stroke = '#22c55e'): string
{
    $vals = array_values(array_map('floatval', $values));
    if (empty($vals)) {
        $vals = [0, 0];
    }
    if (count($vals) === 1) {
        $vals[] = $vals[0];
    }
    $w = 240;
    $h = 54;
    $pad = 4;
    $min = min($vals);
    $max = max($vals);
    $span = max(1.0, $max - $min);
    $n = count($vals);
    $pts = [];
    foreach ($vals as $i => $v) {
        $x = $pad + ($i / ($n - 1)) * ($w - 2 * $pad);
        $y = ($h - $pad) - (($v - $min) / $span) * ($h - 2 * $pad);
        $pts[] = round($x, 1) . ',' . round($y, 1);
    }
    $poly = implode(' ', $pts);
    return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;height:54px;display:block" aria-hidden="true">'
        . '<polyline fill="none" stroke="' . htmlspecialchars($stroke, ENT_QUOTES, 'UTF-8') . '" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" points="' . $poly . '"/>'
        . '</svg>';
}
