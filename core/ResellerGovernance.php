<?php
declare(strict_types=1);

/**
 * Wave 5 — B2B Reseller Governance
 * Covers: Monthly Reserved Traffic Quotas & Multipliers, Payout Queue,
 * Store Access Modes (PUBLIC/INVITED/PURCHASE_BLOCKED), 30-Day Site Review Account,
 * and Cross-Bot Atomic Receipt Approval Lock.
 */

function reseller_consume_quota(PDO $pdo, string $userId, float $baseGb, float $panelMultiplier = 1.0): array
{
    $baseGb = max(0.0, $baseGb);
    $panelMultiplier = max(0.1, min(10.0, $panelMultiplier));
    $curYm = date('Y-m');

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT monthly_gb_quota, monthly_gb_used, quota_reset_ym, traffic_multiplier FROM user WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'user_not_found'];
        }

        $quota = (float) ($row['monthly_gb_quota'] ?? 0);
        $used = ((string) ($row['quota_reset_ym'] ?? '') === $curYm) ? (float) ($row['monthly_gb_used'] ?? 0) : 0.0;
        $userMult = max(0.1, min(10.0, (float) ($row['traffic_multiplier'] ?? 1.0)));
        $effectiveGb = round($baseGb * $userMult * $panelMultiplier, 2);

        if ($quota > 0 && ($used + $effectiveGb) > $quota) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'monthly_quota_exceeded', 'quota' => $quota, 'used' => $used, 'needed' => $effectiveGb];
        }

        $newUsed = round($used + $effectiveGb, 2);
        $pdo->prepare("UPDATE user SET monthly_gb_used = ?, quota_reset_ym = ? WHERE id = ?")
            ->execute([$newUsed, $curYm, $userId]);
        $pdo->commit();

        return [
            'ok'           => true,
            'effective_gb' => $effectiveGb,
            'used_gb'      => $newUsed,
            'quota_gb'     => $quota,
            'usage_pct'    => $quota > 0 ? round(($newUsed / $quota) * 100, 1) : 0.0,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function reseller_submit_payout(PDO $pdo, string $userId, int $amount, string $destCard): array
{
    $minAmt = max(10000, (int) (function_exists('config_get') ? config_get('setting', 'payout_min_amount', 100000) : 100000));
    $feePct = max(0.0, min(30.0, (float) (function_exists('config_get') ? config_get('setting', 'payout_fee_pct', 0) : 0)));
    $destCard = trim($destCard);

    if ($amount < $minAmt || $destCard === '') {
        return ['ok' => false, 'error' => 'below_min_or_missing_card', 'min' => $minAmt];
    }

    $fee = (int) round(($amount * $feePct) / 100);
    $net = max(0, $amount - $fee);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $stmt->execute([$userId]);
        $bal = $stmt->fetchColumn();
        if ($bal === false || (int) $bal < $amount) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'insufficient_balance'];
        }
        $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")->execute([$amount, $userId, $amount]);
        $pdo->prepare("INSERT INTO payout_requests (user_id, amount_toman, fee_toman, net_toman, destination_card, status) VALUES (?, ?, ?, ?, ?, 'pending')")
            ->execute([$userId, $amount, $fee, $net, $destCard]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        return ['ok' => true, 'payout_id' => $id, 'net_toman' => $net, 'fee_toman' => $fee];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function reseller_process_payout(PDO $pdo, int $payoutId, string $decision, string $trackingRef = '', string $actor = 'admin'): array
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return ['ok' => false, 'error' => 'invalid_decision'];
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM payout_requests WHERE id = ? FOR UPDATE");
        $stmt->execute([$payoutId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'not_pending'];
        }
        $pdo->prepare("UPDATE payout_requests SET status = ?, tracking_ref = ?, processed_at = ? WHERE id = ?")
            ->execute([$decision, $trackingRef, time(), $payoutId]);
        if ($decision === 'rejected') {
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")
                ->execute([(int) $row['amount_toman'], (string) $row['user_id']]);
        }
        if (is_file(__DIR__ . '/../shop/features.php')) {
            require_once __DIR__ . '/../shop/features.php';
            if (function_exists('panel_audit_log')) {
                panel_audit_log($pdo, $actor, 'payout_' . $decision, 'payout_requests', (string) $payoutId, ['amount' => (int) $row['amount_toman'], 'ref' => $trackingRef]);
            }
        }
        $pdo->commit();
        return ['ok' => true, 'decision' => $decision, 'user_id' => (string) $row['user_id'], 'net_toman' => (int) $row['net_toman']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function reseller_check_store_access(array $userRow): array
{
    $mode = strtoupper(trim((string) (function_exists('config_get') ? config_get('setting', 'store_access_mode', 'PUBLIC') : 'PUBLIC')));
    if (!in_array($mode, ['PUBLIC', 'INVITED', 'PURCHASE_BLOCKED'], true)) {
        $mode = 'PUBLIC';
    }
    if ($mode === 'PURCHASE_BLOCKED') {
        return ['allowed' => false, 'mode' => $mode, 'reason' => 'purchases_temporarily_paused'];
    }
    if ($mode === 'INVITED' && empty($userRow['affiliates']) && empty($userRow['campaign_slug'])) {
        return ['allowed' => false, 'mode' => $mode, 'reason' => 'invite_required'];
    }
    return ['allowed' => true, 'mode' => $mode, 'reason' => 'ok'];
}

/**
 * Create a temporary 30-day Gateway / Bank Compliance Review account (read-only scoped).
 */
function reseller_create_review_account(PDO $pdo, string $actor = 'admin'): array
{
    $uname = 'site_review_' . substr(bin2hex(random_bytes(2)), 0, 4);
    $rawPass = 'Rev!' . bin2hex(random_bytes(5));
    $hash = password_hash($rawPass, PASSWORD_BCRYPT, ['cost' => 12]);
    $exp = time() + (30 * 86400);

    $pdo->prepare("INSERT INTO admin (id_admin, username, password, rule) VALUES ('0', ?, ?, 'support')")->execute([$uname, $hash]);
    if (is_file(__DIR__ . '/Rbac.php')) {
        require_once __DIR__ . '/Rbac.php';
        foreach (rbac_resources() as $res) {
            rbac_set($pdo, $uname, $res, in_array($res, ['invoices', 'payments'], true) ? 'own' : 'none');
        }
    }
    if (function_exists('config_set')) {
        config_set('setting', 'site_review_account', json_encode(['username' => $uname, 'expires_at' => $exp]));
    }
    return ['ok' => true, 'username' => $uname, 'password' => $rawPass, 'expires_at' => $exp];
}

/**
 * Cross-Bot Atomic Receipt Approval/Rejection Lock (eliminates double-approval across bots).
 */
function reseller_atomic_receipt_decision(PDO $pdo, int $paymentId, string $decision, string $actor = 'admin'): array
{
    if (!in_array($decision, ['paid', 'reject'], true)) {
        return ['ok' => false, 'error' => 'invalid_decision'];
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, id_user, id_order, price, payment_Status FROM payment_report WHERE id = ? FOR UPDATE");
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'payment_not_found'];
        }
        if ((string) $row['payment_Status'] !== 'waiting') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_processed', 'current_status' => (string) $row['payment_Status']];
        }
        $pdo->prepare("UPDATE payment_report SET payment_Status = ? WHERE id = ?")->execute([$decision, $paymentId]);
        if ($decision === 'paid') {
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")
                ->execute([(int) $row['price'], (string) $row['id_user']]);
        }
        $pdo->commit();
        return ['ok' => true, 'payment' => $row, 'decision' => $decision];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
