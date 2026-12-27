<?php
declare(strict_types=1);

/**
 * Wave 1 — Customer Retention Service
 * Covers: Auto-Renewal + Grace Period, Proration Plan Upgrade/Change,
 * Multi-Month Savings Badges, Atomic Account Merge, Anti-Phishing Channel Info,
 * Rate-Limited Self-Service Link Reset, and Sales Channel Attribution Stats.
 */

function retention_setting_int(string $key, int $default, int $min = 0, int $max = 100000): int
{
    $raw = function_exists('config_get') ? config_get('setting', $key, $default) : $default;
    $val = is_numeric($raw) ? (int) $raw : $default;
    return max($min, min($max, $val));
}

function retention_setting_bool(string $key, bool $default = false): bool
{
    $raw = function_exists('config_get') ? config_get('setting', $key, $default ? '1' : '0') : ($default ? '1' : '0');
    return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes'], true);
}

/**
 * Toggle auto-renewal flag for a specific subscription invoice.
 */
function retention_toggle_auto_renew(PDO $pdo, string $invoiceId, string $userId, bool $enabled): bool
{
    $stmt = $pdo->prepare("UPDATE invoice SET auto_renew = ? WHERE id_invoice = ? AND id_user = ? LIMIT 1");
    $stmt->execute([$enabled ? 1 : 0, $invoiceId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Process expiring auto-renew subscriptions atomically with Grace Period fallback.
 *
 * @param callable(array $invoice, array $product): array{ok:bool,error?:string} $extendFn
 * @param callable(string $userId, string $text): void $notifyFn
 */
function retention_process_auto_renewals(PDO $pdo, callable $extendFn, callable $notifyFn, ?int $now = null): array
{
    $now = $now ?? time();
    $stats = ['checked' => 0, 'renewed' => 0, 'graced' => 0, 'skipped' => 0, 'errors' => 0];

    if (!retention_setting_bool('auto_renew_enabled', true)) {
        return $stats;
    }

    $leadSec = retention_setting_int('auto_renew_lead_hours', 6, 1, 72) * 3600;
    $graceSec = retention_setting_int('grace_period_hours', 48, 0, 168) * 3600;

    $stmt = $pdo->query("
        SELECT i.*, p.price_product AS plan_price, p.Service_time AS plan_days, p.Volume_constraint AS plan_gb, p.code_product
        FROM invoice i
        LEFT JOIN product p ON p.name_product = i.name_product AND (p.Location = i.Service_location OR p.Location = '/all')
        WHERE i.auto_renew = 1
          AND i.Status IN ('active', 'sendedwarn')
        LIMIT 100
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $inv) {
        $stats['checked']++;
        $invId = (string) ($inv['id_invoice'] ?? '');
        $userId = (string) ($inv['id_user'] ?? '');
        $days = max(1, (int) ($inv['plan_days'] ?? $inv['Service_time'] ?? 30));
        $timeSell = (int) ($inv['time_sell'] ?? 0);
        if ($invId === '' || $userId === '' || $timeSell <= 0) {
            $stats['skipped']++;
            continue;
        }

        $expectedExpire = $timeSell + ($days * 86400);
        if ($expectedExpire > ($now + $leadSec)) {
            $stats['skipped']++;
            continue;
        }

        $price = (int) ($inv['plan_price'] ?? $inv['price_product'] ?? 0);
        if ($price <= 0) {
            $stats['skipped']++;
            continue;
        }

        // Cycle idempotency key prevents duplicate charges in the same billing period
        $cycleKey = $invId . ':' . date('Ymd', $expectedExpire);
        $exists = $pdo->prepare("SELECT 1 FROM auto_renew_logs WHERE cycle_key = ? AND status = 'renewed' LIMIT 1");
        $exists->execute([$cycleKey]);
        if ($exists->fetchColumn() !== false) {
            $stats['skipped']++;
            continue;
        }

        try {
            $pdo->beginTransaction();
            $uStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
            $uStmt->execute([$userId]);
            $balance = $uStmt->fetchColumn();
            if ($balance === false) {
                $pdo->rollBack();
                $stats['skipped']++;
                continue;
            }
            $balanceInt = (int) $balance;

            if ($balanceInt < $price) {
                $curGrace = (int) ($inv['grace_until'] ?? 0);
                if ($graceSec > 0 && $curGrace < $now) {
                    $newGrace = $now + $graceSec;
                    $pdo->prepare("UPDATE invoice SET grace_until = ?, renew_attempts = renew_attempts + 1 WHERE id_invoice = ?")
                        ->execute([$newGrace, $invId]);
                    $pdo->prepare("INSERT IGNORE INTO auto_renew_logs (id_invoice, user_id, cycle_key, amount, status, detail) VALUES (?, ?, ?, ?, 'grace', ?)")
                        ->execute([$invId, $userId, $cycleKey . ':grace', $price, 'Insufficient balance; grace granted']);
                    $pdo->commit();
                    $stats['graced']++;
                    $hours = (int) round($graceSec / 3600);
                    $shortfall = number_format($price - $balanceInt);
                    $notifyFn($userId, "⏳ موجودی کیف‌پول شما برای تمدید خودکار سرویس <code>{$inv['username']}</code> کافی نبود (کسری: {$shortfall} تومان).\n✅ مهلت ارفاقی <b>{$hours} ساعته</b> برای شما فعال شد. لطفاً کیف‌پول را شارژ کنید تا تمدید خودکار انجام شود.");
                } else {
                    $pdo->rollBack();
                    $stats['skipped']++;
                }
                continue;
            }

            // Deduct wallet atomically before external panel call; roll back on panel failure
            $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")
                ->execute([$price, $userId, $price]);

            $extRes = $extendFn($inv, [
                'price_product'     => $price,
                'Service_time'      => $days,
                'Volume_constraint' => (float) ($inv['plan_gb'] ?? $inv['Volume'] ?? 0),
                'code_product'      => (string) ($inv['code_product'] ?? ''),
            ]);

            if (empty($extRes['ok'])) {
                $pdo->rollBack();
                $stats['errors']++;
                $pdo->prepare("INSERT IGNORE INTO auto_renew_logs (id_invoice, user_id, cycle_key, amount, status, detail) VALUES (?, ?, ?, ?, 'failed', ?)")
                    ->execute([$invId, $userId, $cycleKey . ':err:' . $now, $price, mb_substr((string) ($extRes['error'] ?? 'panel_error'), 0, 240)]);
                continue;
            }

            $pdo->prepare("UPDATE invoice SET time_sell = ?, grace_until = 0, renew_attempts = 0, Status = 'active', sales_channel = 'auto' WHERE id_invoice = ?")
                ->execute([(string) $now, $invId]);
            $pdo->prepare("INSERT INTO auto_renew_logs (id_invoice, user_id, cycle_key, amount, status, detail) VALUES (?, ?, ?, ?, 'renewed', 'OK')")
                ->execute([$invId, $userId, $cycleKey, $price]);
            $pdo->commit();
            $stats['renewed']++;
            $notifyFn($userId, "✅ سرویس <code>{$inv['username']}</code> به صورت خودکار برای <b>{$days} روز</b> تمدید شد.\n💳 مبلغ کسرشده از کیف‌پول: <b>" . number_format($price) . "</b> تومان");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $stats['errors']++;
            error_log('auto_renew error: ' . $e->getMessage());
        }
    }

    return $stats;
}

/**
 * Smart Plan Change Proration Calculator.
 * Safely handles timed, limited-volume, and unlimited-volume plans with zero division errors.
 */
function retention_calculate_proration(array $invoice, array $panelData, array $oldPlan, array $newPlan, ?int $now = null): array
{
    $now = $now ?? time();
    $oldPrice = max(0, (int) ($oldPlan['price_product'] ?? $invoice['price_product'] ?? 0));
    $newPrice = max(0, (int) ($newPlan['price_product'] ?? 0));
    $oldDays = max(0, (int) ($oldPlan['Service_time'] ?? $invoice['Service_time'] ?? 0));

    // 1. Time remaining ratio
    $timeRatio = 1.0;
    $expireTs = (int) ($panelData['expire'] ?? 0);
    if ($expireTs <= 0 && $oldDays > 0 && (int) ($invoice['time_sell'] ?? 0) > 0) {
        $expireTs = (int) $invoice['time_sell'] + ($oldDays * 86400);
    }
    if ($oldDays > 0 && $expireTs > 0) {
        $remSec = max(0, $expireTs - $now);
        $timeRatio = min(1.0, $remSec / ($oldDays * 86400));
    } elseif ($expireTs > 0 && $expireTs <= $now) {
        $timeRatio = 0.0;
    }

    // 2. Traffic remaining ratio (for unlimited plans, rely solely on time ratio)
    $dataLimit = max(0, (int) ($panelData['data_limit'] ?? 0));
    if ($dataLimit === 0 && (float) ($oldPlan['Volume_constraint'] ?? $invoice['Volume'] ?? 0) > 0) {
        $dataLimit = (int) round((float) ($oldPlan['Volume_constraint'] ?? $invoice['Volume']) * 1073741824);
    }
    $usedTraffic = max(0, (int) ($panelData['used_traffic'] ?? 0));
    $isUnlimited = ($dataLimit <= 0);
    $volRatio = $isUnlimited ? $timeRatio : max(0.0, min(1.0, ($dataLimit - $usedTraffic) / $dataLimit));

    $effectiveRatio = $isUnlimited ? $timeRatio : min($timeRatio, $volRatio);
    $credit = (int) floor($oldPrice * $effectiveRatio);
    $credit = max(0, min($oldPrice, $credit));
    $netPayable = max(0, $newPrice - $credit);

    return [
        'old_price'       => $oldPrice,
        'new_price'       => $newPrice,
        'time_ratio'      => round($timeRatio, 4),
        'volume_ratio'    => round($volRatio, 4),
        'effective_ratio' => round($effectiveRatio, 4),
        'is_unlimited'    => $isUnlimited,
        'credit'          => $credit,
        'net_payable'     => $netPayable,
    ];
}

/**
 * Apply a prorated plan change atomically: deduct net payable from wallet, update panel & invoice.
 *
 * @param callable(array $invoice, array $newPlan): array{ok:bool,error?:string} $panelUpdateFn
 */
function retention_apply_plan_change(PDO $pdo, string $invoiceId, string $newProductCode, array $panelData, callable $panelUpdateFn, string $actor = 'user'): array
{
    $invStmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1");
    $invStmt->execute([$invoiceId]);
    $invoice = $invStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        return ['ok' => false, 'error' => 'invoice_not_found'];
    }

    $newStmt = $pdo->prepare("SELECT * FROM product WHERE code_product = ? LIMIT 1");
    $newStmt->execute([$newProductCode]);
    $newPlan = $newStmt->fetch(PDO::FETCH_ASSOC);
    if (!$newPlan) {
        return ['ok' => false, 'error' => 'plan_not_found'];
    }

    $oldStmt = $pdo->prepare("SELECT * FROM product WHERE name_product = ? LIMIT 1");
    $oldStmt->execute([$invoice['name_product']]);
    $oldPlan = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $calc = retention_calculate_proration($invoice, $panelData, $oldPlan, $newPlan);
    $userId = (string) $invoice['id_user'];
    $net = (int) $calc['net_payable'];

    try {
        $pdo->beginTransaction();
        if ($net > 0) {
            $uStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
            $uStmt->execute([$userId]);
            $bal = (int) $uStmt->fetchColumn();
            if ($bal < $net) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'insufficient_balance', 'calc' => $calc, 'balance' => $bal];
            }
            $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")->execute([$net, $userId, $net]);
        }

        $pRes = $panelUpdateFn($invoice, $newPlan);
        if (empty($pRes['ok'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string) ($pRes['error'] ?? 'panel_update_failed'), 'calc' => $calc];
        }

        $pdo->prepare("
            UPDATE invoice
            SET name_product = ?, price_product = ?, Volume = ?, Service_time = ?, time_sell = ?, proration_credit = ?, Status = 'active'
            WHERE id_invoice = ?
        ")->execute([
            (string) $newPlan['name_product'],
            (string) $newPlan['price_product'],
            (string) $newPlan['Volume_constraint'],
            (string) $newPlan['Service_time'],
            (string) time(),
            (int) $calc['credit'],
            $invoiceId,
        ]);

        if (is_file(__DIR__ . '/../shop/features.php')) {
            require_once __DIR__ . '/../shop/features.php';
            if (function_exists('panel_audit_log')) {
                panel_audit_log($pdo, $actor, 'plan_prorate_change', 'invoice', $invoiceId, [
                    'from' => $invoice['name_product'],
                    'to'   => $newPlan['name_product'],
                    'calc' => $calc,
                ]);
            }
        }
        $pdo->commit();
        return ['ok' => true, 'calc' => $calc, 'new_plan' => $newPlan];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Multi-Month Savings Badge (% saved vs 30-day baseline on same panel/tier).
 * Returns integer percent (e.g., 15 for -15%) or null if < 5% or not multi-month.
 */
function retention_savings_badge(PDO $pdo, array $product): ?int
{
    $days = (int) ($product['Service_time'] ?? 0);
    $price = (int) ($product['price_product'] ?? 0);
    if ($days < 55 || $price <= 0) {
        return null;
    }
    $loc = (string) ($product['Location'] ?? '');
    $agent = (string) ($product['agent'] ?? 'f');
    $vol = (float) ($product['Volume_constraint'] ?? 0);

    static $baseCache = [];
    $cacheKey = $loc . '|' . $agent . '|' . round($vol, 3);
    if (!array_key_exists($cacheKey, $baseCache)) {
        $stmt = $pdo->prepare("
            SELECT price_product, Service_time
            FROM product
            WHERE Location = ? AND agent = ? AND Service_time BETWEEN 25 AND 35
              AND price_product > 0
            ORDER BY ABS(Volume_constraint - ?) ASC, price_product ASC
            LIMIT 1
        ");
        $stmt->execute([$loc, $agent, $vol]);
        $baseCache[$cacheKey] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $base = $baseCache[$cacheKey];
    if (!$base || (int) $base['Service_time'] <= 0) {
        return null;
    }

    $basePerDay = ((float) $base['price_product']) / ((float) $base['Service_time']);
    $curPerDay = ((float) $price) / ((float) $days);
    if ($basePerDay <= 0 || $curPerDay >= $basePerDay) {
        return null;
    }
    $pct = (int) round((1 - ($curPerDay / $basePerDay)) * 100);
    return ($pct >= 5 && $pct <= 80) ? $pct : null;
}

/**
 * Generate a 15-minute one-time OTP for merging source account into a new Telegram ID.
 */
function retention_create_merge_otp(PDO $pdo, string $sourceUserId, int $ttlSec = 900): array
{
    $code = strtoupper(bin2hex(random_bytes(4)));
    $exp = time() + max(120, $ttlSec);
    $pdo->prepare("UPDATE account_merge_codes SET status = 'expired' WHERE source_user_id = ? AND status = 'pending'")
        ->execute([$sourceUserId]);
    $pdo->prepare("INSERT INTO account_merge_codes (source_user_id, code, status, expires_at) VALUES (?, ?, 'pending', ?)")
        ->execute([$sourceUserId, $code, $exp]);
    return ['code' => $code, 'expires_at' => $exp];
}

/**
 * Atomically merge all balances, subscriptions, shop orders, and payments from source user to target user.
 */
function retention_merge_accounts(PDO $pdo, string $sourceId, string $targetId, string $actor = 'admin'): array
{
    $sourceId = trim($sourceId);
    $targetId = trim($targetId);
    if ($sourceId === '' || $targetId === '' || $sourceId === $targetId) {
        return ['ok' => false, 'error' => 'invalid_merge_ids'];
    }

    try {
        $pdo->beginTransaction();
        $first = strcmp($sourceId, $targetId) < 0 ? $sourceId : $targetId;
        $second = strcmp($sourceId, $targetId) < 0 ? $targetId : $sourceId;

        $s1 = $pdo->prepare("SELECT * FROM user WHERE id = ? FOR UPDATE");
        $s1->execute([$first]);
        $r1 = $s1->fetch(PDO::FETCH_ASSOC);

        $s2 = $pdo->prepare("SELECT * FROM user WHERE id = ? FOR UPDATE");
        $s2->execute([$second]);
        $r2 = $s2->fetch(PDO::FETCH_ASSOC);

        $src = ($first === $sourceId) ? $r1 : $r2;
        $dst = ($first === $targetId) ? $r1 : $r2;
        if (!$src || !$dst) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'user_not_found'];
        }

        $transferBalance = max(0, (int) ($src['Balance'] ?? 0));
        $transferAff = max(0, (int) ($src['affiliatescount'] ?? 0));
        $transferScore = max(0, (int) ($src['score'] ?? 0));

        $pdo->prepare("UPDATE user SET Balance = Balance + ?, affiliatescount = affiliatescount + ?, score = score + ? WHERE id = ?")
            ->execute([$transferBalance, $transferAff, $transferScore, $targetId]);
        $pdo->prepare("UPDATE user SET Balance = 0, User_Status = 'block', description_blocking = ? WHERE id = ?")
            ->execute(["Merged into {$targetId} by {$actor}", $sourceId]);

        $invMoved = $pdo->prepare("UPDATE invoice SET id_user = ? WHERE id_user = ?");
        $invMoved->execute([$targetId, $sourceId]);
        $movedInvoices = $invMoved->rowCount();

        $payMoved = $pdo->prepare("UPDATE payment_report SET id_user = ? WHERE id_user = ?");
        $payMoved->execute([$targetId, $sourceId]);
        $movedPayments = $payMoved->rowCount();

        $movedOrders = 0;
        try {
            $ordMoved = $pdo->prepare("UPDATE shop_orders SET user_id = ? WHERE user_id = ?");
            $ordMoved->execute([$targetId, $sourceId]);
            $movedOrders = $ordMoved->rowCount();
        } catch (Throwable $e) {
        }

        if (is_file(__DIR__ . '/../shop/features.php')) {
            require_once __DIR__ . '/../shop/features.php';
            if (function_exists('panel_audit_log')) {
                panel_audit_log($pdo, $actor, 'account_merge', 'user', $targetId, [
                    'source_id' => $sourceId,
                    'balance'   => $transferBalance,
                    'invoices'  => $movedInvoices,
                    'payments'  => $movedPayments,
                    'orders'    => $movedOrders,
                ]);
            }
        }

        $pdo->commit();
        return [
            'ok'       => true,
            'balance'  => $transferBalance,
            'invoices' => $movedInvoices,
            'payments' => $movedPayments,
            'orders'   => $movedOrders,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function retention_redeem_merge_otp(PDO $pdo, string $code, string $targetUserId): array
{
    $code = strtoupper(trim($code));
    $stmt = $pdo->prepare("SELECT * FROM account_merge_codes WHERE code = ? AND status = 'pending' AND expires_at >= ? LIMIT 1");
    $stmt->execute([$code, time()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'invalid_or_expired_code'];
    }
    $res = retention_merge_accounts($pdo, (string) $row['source_user_id'], $targetUserId, 'otp_self_merge');
    if (!empty($res['ok'])) {
        $pdo->prepare("UPDATE account_merge_codes SET status = 'used', target_user_id = ? WHERE id = ?")
            ->execute([$targetUserId, (int) $row['id']]);
    }
    return $res;
}

/**
 * Rate-limited Self-Service Subscription Link / Device Reset.
 *
 * @param callable(array $invoice): array{ok:bool,error?:string} $revokeFn
 */
function retention_self_reset_link(PDO $pdo, array $invoice, callable $revokeFn): array
{
    $invId = (string) ($invoice['id_invoice'] ?? '');
    $userId = (string) ($invoice['id_user'] ?? '0');
    $cooldownHours = retention_setting_int('self_reset_cooldown_hours', 24, 1, 720);
    $cutoff = time() - ($cooldownHours * 3600);

    $stmt = $pdo->prepare("
        SELECT created_at FROM user_self_actions
        WHERE id_invoice = ? AND action_type = 'sub_reset' AND created_at > ?
        ORDER BY created_at DESC LIMIT 1
    ");
    $stmt->execute([$invId, $cutoff]);
    $lastAt = $stmt->fetchColumn();
    if ($lastAt !== false) {
        $waitMin = (int) ceil((((int) $lastAt + ($cooldownHours * 3600)) - time()) / 60);
        return ['ok' => false, 'error' => 'cooldown', 'wait_minutes' => max(1, $waitMin)];
    }

    $res = $revokeFn($invoice);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'revoke_failed')];
    }

    $pdo->prepare("INSERT INTO user_self_actions (user_id, id_invoice, action_type, created_at) VALUES (?, ?, 'sub_reset', ?)")
        ->execute([$userId, $invId, time()]);

    return ['ok' => true, 'cooldown_hours' => $cooldownHours];
}

/**
 * Official Anti-Phishing Channel & Support metadata for Sub Portal and headers.
 */
function retention_official_channel_info(): array
{
    $channel = trim((string) (function_exists('config_get') ? config_get('setting', 'official_channel_url', '') : ''));
    $support = trim((string) (function_exists('config_get') ? config_get('setting', 'id_support', '') : ''));

    if ($channel !== '' && $channel[0] === '@') {
        $channelUrl = 'https://t.me/' . ltrim($channel, '@');
        $channelLabel = $channel;
    } elseif (preg_match('#^https?://#i', $channel)) {
        $channelUrl = $channel;
        $channelLabel = preg_replace('#^https?://(t\.me/)?#i', '@', $channel);
    } else {
        $channelUrl = '';
        $channelLabel = '';
    }

    if ($support !== '' && $support[0] === '@') {
        $supportUrl = 'https://t.me/' . ltrim($support, '@');
        $supportLabel = $support;
    } elseif ($support !== '' && !preg_match('#^https?://#i', $support) && !ctype_digit($support)) {
        $supportUrl = 'https://t.me/' . ltrim($support, '@');
        $supportLabel = '@' . ltrim($support, '@');
    } elseif (preg_match('#^https?://#i', $support)) {
        $supportUrl = $support;
        $supportLabel = preg_replace('#^https?://(t\.me/)?#i', '@', $support);
    } else {
        $supportUrl = '';
        $supportLabel = $support;
    }

    return [
        'channel_url'   => $channelUrl,
        'channel_label' => $channelLabel,
        'support_url'   => $supportUrl,
        'support_label' => $supportLabel,
    ];
}

/**
 * Sales Channel Attribution Stats across VPN invoices + Digital Shop orders.
 */
function retention_channel_stats(PDO $pdo, int $days = 30): array
{
    $since = time() - (max(1, $days) * 86400);
    $buckets = [
        'bot'     => ['orders' => 0, 'revenue' => 0],
        'miniapp' => ['orders' => 0, 'revenue' => 0],
        'auto'    => ['orders' => 0, 'revenue' => 0],
        'api'     => ['orders' => 0, 'revenue' => 0],
        'landing' => ['orders' => 0, 'revenue' => 0],
    ];

    try {
        $stmt = $pdo->prepare("
            SELECT COALESCE(NULLIF(sales_channel, ''), 'bot') AS ch, COUNT(*) AS cnt, COALESCE(SUM(price_product), 0) AS rev
            FROM invoice
            WHERE CAST(time_sell AS UNSIGNED) >= ?
              AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')
            GROUP BY ch
        ");
        $stmt->execute([$since]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ch = (string) $r['ch'];
            if (!isset($buckets[$ch])) {
                $buckets[$ch] = ['orders' => 0, 'revenue' => 0];
            }
            $buckets[$ch]['orders'] += (int) $r['cnt'];
            $buckets[$ch]['revenue'] += (int) $r['rev'];
        }
    } catch (Throwable $e) {
    }

    try {
        $sinceSql = date('Y-m-d H:i:s', $since);
        $stmt = $pdo->prepare("
            SELECT COALESCE(NULLIF(source, ''), 'bot') AS ch, COUNT(*) AS cnt, COALESCE(SUM(total_price), 0) AS rev
            FROM shop_orders
            WHERE created_at >= ? AND status IN ('completed', 'manual_pending')
            GROUP BY ch
        ");
        $stmt->execute([$sinceSql]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ch = (string) $r['ch'];
            if (!isset($buckets[$ch])) {
                $buckets[$ch] = ['orders' => 0, 'revenue' => 0];
            }
            $buckets[$ch]['orders'] += (int) $r['cnt'];
            $buckets[$ch]['revenue'] += (int) $r['rev'];
        }
    } catch (Throwable $e) {
    }

    return $buckets;
}

/* =========================================================================
 * FEATURE 4: TRAVEL MODE / TEMPORARY SUBSCRIPTION FREEZE
 * ========================================================================= */

/**
 * Temporarily freeze a subscription (pause on panel + preserve remaining days) up to monthly quota.
 *
 * @param callable(array $invoice): array{ok:bool,remaining_sec?:int,error?:string} $pausePanelFn
 */
function retention_freeze_service(PDO $pdo, string $invoiceId, string $userId, int $days, callable $pausePanelFn): array
{
    $days = max(1, min(14, $days));
    $maxQuota = retention_setting_int('freeze_monthly_quota_days', 7, 1, 30);
    $curMonth = date('Y-m');
    $now = time();

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ? FOR UPDATE");
        $stmt->execute([$invoiceId, $userId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ((int) ($inv['frozen_until'] ?? 0) > $now) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_frozen', 'frozen_until' => (int) $inv['frozen_until']];
        }
        if ((string) ($inv['Status'] ?? '') !== 'active') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'not_active'];
        }

        $usedThisMonth = ((string) ($inv['freeze_month'] ?? '') === $curMonth) ? (int) ($inv['freeze_days_used'] ?? 0) : 0;
        $quota = max(1, (int) ($inv['freeze_quota_days'] ?? $maxQuota));
        if ($usedThisMonth + $days > $quota) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'quota_exceeded', 'remaining_quota' => max(0, $quota - $usedThisMonth)];
        }

        $pRes = $pausePanelFn($inv);
        if (empty($pRes['ok'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string) ($pRes['error'] ?? 'panel_pause_failed')];
        }

        $remSec = max(0, (int) ($pRes['remaining_sec'] ?? 0));
        $frozenUntil = $now + ($days * 86400);

        $pdo->prepare("
            UPDATE invoice
            SET frozen_until = ?, freeze_days_used = ?, freeze_month = ?, frozen_remaining_sec = ?
            WHERE id_invoice = ?
        ")->execute([$frozenUntil, $usedThisMonth + $days, $curMonth, $remSec, $invoiceId]);
        $pdo->commit();

        return [
            'ok'              => true,
            'frozen_until'    => $frozenUntil,
            'days'            => $days,
            'remaining_quota' => max(0, $quota - ($usedThisMonth + $days)),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Unfreeze a frozen subscription and restore its preserved remaining time on the panel.
 *
 * @param callable(array $invoice, int $newExpireTs): array{ok:bool,error?:string} $resumePanelFn
 */
function retention_unfreeze_service(PDO $pdo, string $invoiceId, ?string $userId, callable $resumePanelFn): array
{
    $now = time();
    try {
        $pdo->beginTransaction();
        if ($userId !== null) {
            $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ? FOR UPDATE");
            $stmt->execute([$invoiceId, $userId]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? FOR UPDATE");
            $stmt->execute([$invoiceId]);
        }
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv || (int) ($inv['frozen_until'] ?? 0) <= 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'not_frozen'];
        }

        $remSec = max(0, (int) ($inv['frozen_remaining_sec'] ?? 0));
        $newExpireTs = $remSec > 0 ? ($now + $remSec) : 0;

        $pRes = $resumePanelFn($inv, $newExpireTs);
        if (empty($pRes['ok'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string) ($pRes['error'] ?? 'panel_resume_failed')];
        }

        $pdo->prepare("
            UPDATE invoice
            SET frozen_until = 0, frozen_remaining_sec = 0, Status = 'active'
            WHERE id_invoice = ?
        ")->execute([$invoiceId]);
        $pdo->commit();

        return ['ok' => true, 'new_expire' => $newExpireTs, 'invoice' => $inv];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Cron helper: automatically unfreeze subscriptions whose frozen_until has passed.
 */
function retention_process_scheduled_unfreezes(PDO $pdo, callable $resumePanelFn, ?callable $notifyFn = null): array
{
    $stats = ['checked' => 0, 'unfrozen' => 0, 'errors' => 0];
    $now = time();
    try {
        $stmt = $pdo->prepare("SELECT id_invoice, id_user, username FROM invoice WHERE frozen_until > 0 AND frozen_until <= ? LIMIT 50");
        $stmt->execute([$now]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return $stats;
    }

    foreach ($rows as $r) {
        $stats['checked']++;
        $res = retention_unfreeze_service($pdo, (string) $r['id_invoice'], null, $resumePanelFn);
        if (!empty($res['ok'])) {
            $stats['unfrozen']++;
            if ($notifyFn !== null) {
                $notifyFn((string) $r['id_user'], "☀️ <b>حالت سفر (فریز) اشتراک <code>{$r['username']}</code> به پایان رسید</b>\n\n✅ سرویس شما به‌صورت خودکار مجدداً فعال شد و تمام روزهای باقی‌مانده شما حفظ شده است.");
            }
        } else {
            $stats['errors']++;
        }
    }
    return $stats;
}
