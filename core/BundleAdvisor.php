<?php
declare(strict_types=1);

/**
 * Wave 6 — Smart Bundle Advisor (Basket Co-occurrence Analyzer)
 * Finds pairs of store products purchased by the same customer within a rolling window (default 7 days),
 * caches profitable suggestions in `bundle_suggestions`, and publishes to `shop_bundles` in 1 click.
 */

function bundle_advisor_compute(PDO $pdo, int $windowDays = 7, int $discountPct = 10, int $maxPairs = 15): array
{
    $windowDays = max(1, min(90, $windowDays));
    $discountPct = max(0, min(50, $discountPct));
    $now = time();

    $totalBuyers = 0;
    try {
        $totalBuyers = (int) $pdo->query("SELECT COUNT(DISTINCT user_id) FROM shop_orders WHERE status IN ('completed','delivered','paid')")->fetchColumn();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'shop_orders_unavailable', 'pairs' => []];
    }

    $stmt = $pdo->prepare("
        SELECT
            a.product_id AS item_a_id,
            b.product_id AS item_b_id,
            COUNT(DISTINCT a.user_id) AS co_count
        FROM shop_orders a
        INNER JOIN shop_orders b
            ON a.user_id = b.user_id
           AND a.product_id < b.product_id
           AND ABS(TIMESTAMPDIFF(DAY, a.created_at, b.created_at)) <= ?
        WHERE a.status IN ('completed','delivered','paid')
          AND b.status IN ('completed','delivered','paid')
        GROUP BY a.product_id, b.product_id
        HAVING co_count >= 1
        ORDER BY co_count DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $windowDays, PDO::PARAM_INT);
    $stmt->bindValue(2, max(1, min(50, $maxPairs)), PDO::PARAM_INT);
    $stmt->execute();
    $rawPairs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $prodMap = [];
    try {
        foreach ($pdo->query("SELECT id, name, price FROM shop_products")->fetchAll(PDO::FETCH_ASSOC) as $pr) {
            $prodMap[(int) $pr['id']] = ['name' => (string) $pr['name'], 'price' => (int) $pr['price']];
        }
    } catch (Throwable $e) {
    }

    $saved = [];
    foreach ($rawPairs as $rp) {
        $aId = (int) $rp['item_a_id'];
        $bId = (int) $rp['item_b_id'];
        $cnt = (int) $rp['co_count'];
        $aInfo = $prodMap[$aId] ?? ['name' => "Product #{$aId}", 'price' => 0];
        $bInfo = $prodMap[$bId] ?? ['name' => "Product #{$bId}", 'price' => 0];
        $combined = $aInfo['price'] + $bInfo['price'];
        $suggested = (int) round($combined * ((100 - $discountPct) / 100));
        $supportPct = $totalBuyers > 0 ? round(($cnt / $totalBuyers) * 100, 2) : 0.0;

        $pdo->prepare("
            INSERT INTO bundle_suggestions (item_a_id, item_a_name, item_b_id, item_b_name, co_count, support_pct, combined_price, suggested_price, computed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                item_a_name = VALUES(item_a_name),
                item_b_name = VALUES(item_b_name),
                co_count = VALUES(co_count),
                support_pct = VALUES(support_pct),
                combined_price = VALUES(combined_price),
                suggested_price = VALUES(suggested_price),
                computed_at = VALUES(computed_at)
        ")->execute([$aId, $aInfo['name'], $bId, $bInfo['name'], $cnt, $supportPct, $combined, $suggested, $now]);

        $saved[] = [
            'item_a_id'       => $aId,
            'item_a_name'     => $aInfo['name'],
            'item_b_id'       => $bId,
            'item_b_name'     => $bInfo['name'],
            'co_count'        => $cnt,
            'support_pct'     => $supportPct,
            'combined_price'  => $combined,
            'suggested_price' => $suggested,
        ];
    }

    return ['ok' => true, 'total_buyers' => $totalBuyers, 'pairs' => $saved];
}

/**
 * 1-Click publish a cached suggestion into `shop_bundles` + `shop_bundle_items`.
 */
function bundle_advisor_publish(PDO $pdo, int $suggestionId, ?int $customPrice = null, string $actor = 'admin'): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM bundle_suggestions WHERE id = ? FOR UPDATE");
        $stmt->execute([$suggestionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'suggestion_not_found'];
        }
        if (!empty($row['published_bundle_id'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_published', 'bundle_id' => (int) $row['published_bundle_id']];
        }

        $price = $customPrice !== null && $customPrice >= 0 ? $customPrice : (int) $row['suggested_price'];
        $name = mb_substr($row['item_a_name'] . ' + ' . $row['item_b_name'], 0, 145);
        $desc = "Smart Bundle (Co-purchased {$row['co_count']}x)";

        $pdo->prepare("INSERT INTO shop_bundles (name, description, bundle_price, is_active) VALUES (?, ?, ?, 1)")
            ->execute([$name, $desc, $price]);
        $bundleId = (int) $pdo->lastInsertId();

        $itemStmt = $pdo->prepare("INSERT INTO shop_bundle_items (bundle_id, product_id, quantity) VALUES (?, ?, 1)");
        $itemStmt->execute([$bundleId, (int) $row['item_a_id']]);
        $itemStmt->execute([$bundleId, (int) $row['item_b_id']]);

        $pdo->prepare("UPDATE bundle_suggestions SET published_bundle_id = ? WHERE id = ?")
            ->execute([$bundleId, $suggestionId]);

        $pdo->commit();
        return ['ok' => true, 'bundle_id' => $bundleId, 'name' => $name, 'price' => $price];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
