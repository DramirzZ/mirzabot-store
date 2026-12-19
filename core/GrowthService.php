<?php
declare(strict_types=1);

/**
 * Wave 2 — Growth, Attribution, Gift Subscriptions, 3-Level Referrals & Inactive Cleanup
 */

function growth_create_gift_sub(PDO $pdo, string $buyerId, string $productCode, string $location, int $price): array
{
    $price = max(0, $price);
    $code = 'GIFT-' . strtoupper(bin2hex(random_bytes(4)));

    try {
        $pdo->beginTransaction();
        if ($price > 0) {
            $uStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
            $uStmt->execute([$buyerId]);
            $bal = $uStmt->fetchColumn();
            if ($bal === false || (int) $bal < $price) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'insufficient_balance'];
            }
            $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")
                ->execute([$price, $buyerId, $price]);
        }

        $pdo->prepare("
            INSERT INTO gift_subscriptions (code, buyer_user_id, product_code, panel_location, price_paid, status)
            VALUES (?, ?, ?, ?, ?, 'active')
        ")->execute([$code, $buyerId, $productCode, $location, $price]);

        $pdo->commit();
        return ['ok' => true, 'code' => $code, 'price_paid' => $price];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Redeem a gift subscription code atomically (idempotent — can never be redeemed twice).
 *
 * @param callable(array $gift, string $recipientId): array{ok:bool,error?:string,username?:string} $provisionFn
 */
function growth_redeem_gift_sub(PDO $pdo, string $code, string $recipientId, callable $provisionFn): array
{
    $code = strtoupper(trim($code));
    if ($code === '' || $recipientId === '') {
        return ['ok' => false, 'error' => 'invalid_input'];
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM gift_subscriptions WHERE code = ? FOR UPDATE");
        $stmt->execute([$code]);
        $gift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$gift || ($gift['status'] ?? '') !== 'active') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'invalid_or_used_gift'];
        }

        $prov = $provisionFn($gift, $recipientId);
        if (empty($prov['ok'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string) ($prov['error'] ?? 'provision_failed')];
        }

        $pdo->prepare("UPDATE gift_subscriptions SET status = 'redeemed', recipient_user_id = ?, redeemed_at = ? WHERE id = ?")
            ->execute([$recipientId, time(), (int) $gift['id']]);
        $pdo->commit();

        return ['ok' => true, 'gift' => $gift, 'provision' => $prov];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Award 3-level referral commissions (L1 / L2 / L3) with strict cycle & duplicate protection.
 */
function growth_award_multilevel_referral(PDO $pdo, string $buyerId, int $orderAmount, string $orderRef): array
{
    $awarded = [];
    if ($buyerId === '' || $orderAmount <= 0 || $orderRef === '') {
        return $awarded;
    }

    $pcts = [
        1 => max(0, min(50, (int) (function_exists('config_get') ? config_get('setting', 'ref_l1_pct', 10) : 10))),
        2 => max(0, min(30, (int) (function_exists('config_get') ? config_get('setting', 'ref_l2_pct', 4) : 4))),
        3 => max(0, min(20, (int) (function_exists('config_get') ? config_get('setting', 'ref_l3_pct', 2) : 2))),
    ];

    $visited = [$buyerId => true];
    $currentUser = $buyerId;

    for ($level = 1; $level <= 3; $level++) {
        $stmt = $pdo->prepare("SELECT affiliates FROM user WHERE id = ? LIMIT 1");
        $stmt->execute([$currentUser]);
        $refId = trim((string) ($stmt->fetchColumn() ?: ''));
        if ($refId === '' || $refId === '0' || isset($visited[$refId])) {
            break;
        }
        $visited[$refId] = true;
        $currentUser = $refId;

        $pct = $pcts[$level];
        if ($pct <= 0) {
            continue;
        }
        $reward = (int) floor(($orderAmount * $pct) / 100);
        if ($reward <= 0) {
            continue;
        }

        try {
            $pdo->beginTransaction();
            $ins = $pdo->prepare("
                INSERT IGNORE INTO referral_ledger (buyer_user_id, referrer_user_id, level, order_ref, base_amount, reward_type, reward_amount)
                VALUES (?, ?, ?, ?, ?, 'balance', ?)
            ");
            $ins->execute([$buyerId, $refId, $level, $orderRef, $orderAmount, $reward]);
            if ($ins->rowCount() > 0) {
                $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$reward, $refId]);
                $awarded[] = ['level' => $level, 'referrer_id' => $refId, 'reward' => $reward, 'pct' => $pct];
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    return $awarded;
}

/**
 * Contest leaderboard for a given referral contest window.
 */
function growth_contest_leaderboard(PDO $pdo, int $startsAt, int $endsAt, int $limit = 15): array
{
    $stmt = $pdo->prepare("
        SELECT referrer_user_id, COUNT(DISTINCT buyer_user_id) AS invited_buyers,
               COUNT(*) AS total_events, COALESCE(SUM(reward_amount), 0) AS total_earned
        FROM referral_ledger
        WHERE level = 1 AND UNIX_TIMESTAMP(created_at) BETWEEN ? AND ?
        GROUP BY referrer_user_id
        ORDER BY invited_buyers DESC, total_earned DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $startsAt, PDO::PARAM_INT);
    $stmt->bindValue(2, $endsAt, PDO::PARAM_INT);
    $stmt->bindValue(3, max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * First-touch Ad Campaign attribution on /start cmp_<slug>.
 */
function growth_attribute_user(PDO $pdo, string $userId, string $slug): bool
{
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', $slug));
    if ($userId === '' || $slug === '') {
        return false;
    }
    $chk = $pdo->prepare("SELECT 1 FROM ad_campaigns WHERE slug = ? AND is_active = 1 LIMIT 1");
    $chk->execute([$slug]);
    if ($chk->fetchColumn() === false) {
        return false;
    }
    $upd = $pdo->prepare("UPDATE user SET campaign_slug = ? WHERE id = ? AND (campaign_slug IS NULL OR campaign_slug = '') LIMIT 1");
    $upd->execute([$slug, $userId]);
    return $upd->rowCount() > 0;
}

/**
 * Compute real Signups, Paid Buyers, Conversion %, Revenue, CPA & ROI per Ad Campaign.
 */
function growth_campaign_metrics(PDO $pdo): array
{
    $campaigns = $pdo->query("SELECT * FROM ad_campaigns ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($campaigns as $c) {
        $slug = (string) $c['slug'];
        $spend = max(0, (int) $c['spend_toman']);

        $sStmt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE campaign_slug = ?");
        $sStmt->execute([$slug]);
        $signups = (int) $sStmt->fetchColumn();

        $bStmt = $pdo->prepare("
            SELECT COUNT(DISTINCT i.id_user) AS buyers, COALESCE(SUM(i.price_product), 0) AS rev
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.campaign_slug = ?
              AND i.Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')
        ");
        $bStmt->execute([$slug]);
        $bRow = $bStmt->fetch(PDO::FETCH_ASSOC) ?: ['buyers' => 0, 'rev' => 0];
        $buyers = (int) $bRow['buyers'];
        $rev = (int) $bRow['rev'];

        try {
            $shStmt = $pdo->prepare("
                SELECT COALESCE(SUM(o.total_price), 0)
                FROM shop_orders o
                INNER JOIN user u ON u.id = o.user_id
                WHERE u.campaign_slug = ? AND o.status IN ('completed','manual_pending')
            ");
            $shStmt->execute([$slug]);
            $rev += (int) $shStmt->fetchColumn();
        } catch (Throwable $e) {
        }

        $convPct = $signups > 0 ? round(($buyers / $signups) * 100, 1) : 0.0;
        $cpa = $buyers > 0 ? (int) round($spend / $buyers) : 0;
        $roiPct = $spend > 0 ? round((($rev - $spend) / $spend) * 100, 1) : ($rev > 0 ? 100.0 : 0.0);

        $out[] = [
            'id'             => (int) $c['id'],
            'slug'           => $slug,
            'name'           => (string) $c['name'],
            'spend_toman'    => $spend,
            'channel_url'    => (string) ($c['channel_url'] ?? ''),
            'is_active'      => !empty($c['is_active']),
            'signups'        => $signups,
            'buyers'         => $buyers,
            'conversion_pct' => $convPct,
            'revenue'        => $rev,
            'cpa'            => $cpa,
            'roi_pct'        => $roiPct,
        ];
    }
    return $out;
}

/**
 * Preview safely prunable inactive users (0 balance, 0 invoices, 0 paid payments, 0 shop orders).
 */
function growth_preview_inactive_users(PDO $pdo, int $inactiveDays = 90): int
{
    $cutoff = time() - (max(14, $inactiveDays) * 86400);
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM user u
        WHERE COALESCE(u.Balance, 0) <= 0
          AND CAST(COALESCE(NULLIF(u.last_message_time, ''), u.register, '0') AS UNSIGNED) > 0
          AND CAST(COALESCE(NULLIF(u.last_message_time, ''), u.register, '0') AS UNSIGNED) < ?
          AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)
          AND NOT EXISTS (SELECT 1 FROM payment_report p WHERE p.id_user = u.id AND p.payment_Status = 'paid')
    ");
    $stmt->execute([$cutoff]);
    return (int) $stmt->fetchColumn();
}

/**
 * Safely delete strictly zero-balance, zero-order inactive users older than $inactiveDays.
 */
function growth_prune_inactive_users(PDO $pdo, int $inactiveDays = 90, string $actor = 'admin'): int
{
    $cutoff = time() - (max(14, $inactiveDays) * 86400);
    $stmt = $pdo->prepare("
        DELETE FROM user
        WHERE COALESCE(Balance, 0) <= 0
          AND CAST(COALESCE(NULLIF(last_message_time, ''), register, '0') AS UNSIGNED) > 0
          AND CAST(COALESCE(NULLIF(last_message_time, ''), register, '0') AS UNSIGNED) < ?
          AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = user.id)
          AND NOT EXISTS (SELECT 1 FROM payment_report p WHERE p.id_user = user.id AND p.payment_Status = 'paid')
        LIMIT 500
    ");
    $stmt->execute([$cutoff]);
    $deleted = $stmt->rowCount();

    if ($deleted > 0 && is_file(__DIR__ . '/../shop/features.php')) {
        require_once __DIR__ . '/../shop/features.php';
        if (function_exists('panel_audit_log')) {
            panel_audit_log($pdo, $actor, 'prune_inactive_users', 'user', (string) $inactiveDays . 'd', ['deleted' => $deleted]);
        }
    }
    return $deleted;
}
