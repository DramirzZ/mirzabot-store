<?php
declare(strict_types=1);

/**
 * Wave 1 — Smart Billing Service
 * Covers: Split Payment (Wallet + Gateway Remainder), 15-Min FX Rate Lock,
 * Toman/Rial Central Normalization, Abandoned Cart 30m Nudges,
 * Gateway Outage Waitlist Auto-Notifier, and Telegram Stars /paysupport.
 */

/**
 * Normalize currency amounts centrally to Toman integer (eliminates 10x Rial bugs).
 */
function billing_normalize_toman(float|int|string $amount, string $unit = 'toman'): int
{
    $clean = preg_replace('/[^0-9.\-]/', '', (string) $amount);
    $num = is_numeric($clean) ? (float) $clean : 0.0;
    if ($num <= 0) {
        return 0;
    }
    return strtolower($unit) === 'rial' ? (int) round($num / 10) : (int) round($num);
}

/**
 * Lock an exchange rate for an order for 15 minutes (default 900s).
 */
function billing_lock_fx_rate(PDO $pdo, string $orderRef, string $currency, float $rateToman, float $amountForeign, int $ttlSec = 900): array
{
    $currency = strtoupper(preg_replace('/[^A-Z0-9_]/', '', $currency) ?: 'USDT');
    $rateToman = max(1.0, round($rateToman, 2));
    $amountForeign = max(0.0, round($amountForeign, 6));
    $amountToman = (int) round($amountForeign * $rateToman);
    $expiresAt = time() + max(60, min(3600, $ttlSec));

    $pdo->prepare("
        INSERT INTO fx_rate_locks (order_ref, currency, rate_toman, amount_foreign, amount_toman, expires_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            currency = VALUES(currency),
            rate_toman = VALUES(rate_toman),
            amount_foreign = VALUES(amount_foreign),
            amount_toman = VALUES(amount_toman),
            expires_at = VALUES(expires_at)
    ")->execute([$orderRef, $currency, $rateToman, $amountForeign, $amountToman, $expiresAt]);

    $stmt = $pdo->prepare("SELECT * FROM fx_rate_locks WHERE order_ref = ? LIMIT 1");
    $stmt->execute([$orderRef]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Fetch an active (non-expired) FX rate lock by order reference.
 */
function billing_get_fx_lock(PDO $pdo, string $orderRef, ?int $now = null): ?array
{
    $now = $now ?? time();
    $stmt = $pdo->prepare("SELECT * FROM fx_rate_locks WHERE order_ref = ? AND expires_at > ? LIMIT 1");
    $stmt->execute([$orderRef, $now]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Reserve user's available wallet balance atomically for a Split Payment (Wallet + Gateway).
 */
function billing_create_split_payment(PDO $pdo, string $userId, int $totalPriceToman, string $orderId, string $gateway, string $channel = 'bot'): array
{
    $totalPriceToman = max(0, $totalPriceToman);
    if ($totalPriceToman <= 0) {
        return ['ok' => false, 'error' => 'invalid_total'];
    }

    try {
        $pdo->beginTransaction();
        $uStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $uStmt->execute([$userId]);
        $bal = $uStmt->fetchColumn();
        if ($bal === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'user_not_found'];
        }
        $available = max(0, (int) $bal);
        $walletReserved = min($available, $totalPriceToman);
        $gatewayPayable = $totalPriceToman - $walletReserved;

        if ($walletReserved > 0) {
            $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")
                ->execute([$walletReserved, $userId, $walletReserved]);
        }

        $status = $gatewayPayable === 0 ? 'paid' : 'waiting';
        $nowStr = date('Y/m/d H:i:s');
        $pdo->prepare("
            INSERT INTO payment_report (time, id_user, id_order, price, payment_Status, Payment_Method, dec_not_confirmed, wallet_reserved, sales_channel)
            VALUES (?, ?, ?, ?, ?, ?, '', ?, ?)
        ")->execute([$nowStr, $userId, $orderId, $gatewayPayable, $status, $gateway, $walletReserved, $channel]);

        $pdo->commit();
        return [
            'ok'              => true,
            'order_id'        => $orderId,
            'total_price'     => $totalPriceToman,
            'wallet_reserved' => $walletReserved,
            'gateway_payable' => $gatewayPayable,
            'status'          => $status,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Release a split-payment wallet reservation safely (idempotent — can never double-refund).
 */
function billing_release_split_reservation(PDO $pdo, string $orderId): bool
{
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, id_user, wallet_reserved, payment_Status FROM payment_report WHERE id_order = ? FOR UPDATE");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['wallet_reserved'] <= 0 || $row['payment_Status'] === 'paid') {
            $pdo->rollBack();
            return false;
        }
        $refund = (int) $row['wallet_reserved'];
        $pdo->prepare("UPDATE payment_report SET wallet_reserved = 0, payment_Status = 'Unpaid' WHERE id = ?")->execute([(int) $row['id']]);
        $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$refund, (string) $row['id_user']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

/**
 * Auto-refund expired waiting split-payment reservations older than $maxAgeSec.
 */
function billing_release_expired_splits(PDO $pdo, int $maxAgeSec = 3600): int
{
    $cutoff = date('Y/m/d H:i:s', time() - max(300, $maxAgeSec));
    $stmt = $pdo->prepare("SELECT id_order FROM payment_report WHERE payment_Status = 'waiting' AND wallet_reserved > 0 AND time <= ? LIMIT 100");
    $stmt->execute([$cutoff]);
    $released = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ordId) {
        if (billing_release_split_reservation($pdo, (string) $ordId)) {
            $released++;
        }
    }
    return $released;
}

/**
 * Send a single abandoned-cart reminder 30–120 minutes after an unpaid waiting invoice.
 *
 * @param callable(string $userId, string $text): void $notifyFn
 */
function billing_nudge_abandoned_carts(PDO $pdo, callable $notifyFn, int $minAgeSec = 1800, int $maxAgeSec = 7200, ?int $now = null): array
{
    $now = $now ?? time();
    $stats = ['sent' => 0, 'skipped' => 0];
    if (function_exists('config_get') && config_get('setting', 'abandoned_cart_enabled', '1') === '0') {
        return $stats;
    }

    $olderThan = date('Y/m/d H:i:s', $now - $minAgeSec);
    $newerThan = date('Y/m/d H:i:s', $now - $maxAgeSec);
    $stmt = $pdo->prepare("
        SELECT id, id_user, id_order, price, Payment_Method
        FROM payment_report
        WHERE payment_Status = 'waiting'
          AND abandoned_nudged_at = 0
          AND time <= ? AND time >= ?
        ORDER BY id ASC
        LIMIT 50
    ");
    $stmt->execute([$olderThan, $newerThan]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $uid = (string) ($row['id_user'] ?? '');
        $price = number_format((int) ($row['price'] ?? 0));
        if ($uid === '') {
            $stats['skipped']++;
            continue;
        }
        $pdo->prepare("UPDATE payment_report SET abandoned_nudged_at = ? WHERE id = ?")->execute([$now, (int) $row['id']]);
        $notifyFn($uid, "🛒 سفارش شماره <code>{$row['id_order']}</code> به مبلغ <b>{$price} تومان</b> هنوز تکمیل نشده است.\nدر صورت تمایل می‌توانید هم‌اکنون از منوی کیف‌پول/پرداخت سفارش خود را نهایی کنید.");
        $stats['sent']++;
    }
    return $stats;
}

/**
 * Register a user on a disabled gateway's waitlist.
 */
function billing_join_gateway_waitlist(PDO $pdo, string $userId, string $gatewayKey): bool
{
    $gatewayKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', $gatewayKey);
    if ($userId === '' || $gatewayKey === '') {
        return false;
    }
    $chk = $pdo->prepare("SELECT 1 FROM gateway_waitlist WHERE user_id = ? AND gateway_key = ? AND notified_at = 0 LIMIT 1");
    $chk->execute([$userId, $gatewayKey]);
    if ($chk->fetchColumn() !== false) {
        return true;
    }
    $pdo->prepare("INSERT INTO gateway_waitlist (user_id, gateway_key, notified_at) VALUES (?, ?, 0)")
        ->execute([$userId, $gatewayKey]);
    return true;
}

/**
 * Notify all users waiting on a gateway when it comes back online.
 *
 * @param callable(string $userId, string $text): void $notifyFn
 */
function billing_notify_gateway_waitlist(PDO $pdo, string $gatewayKey, string $gatewayTitle, callable $notifyFn): int
{
    $stmt = $pdo->prepare("SELECT id, user_id FROM gateway_waitlist WHERE gateway_key = ? AND notified_at = 0 ORDER BY id ASC LIMIT 200");
    $stmt->execute([$gatewayKey]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $count = 0;
    $now = time();
    foreach ($rows as $r) {
        $pdo->prepare("UPDATE gateway_waitlist SET notified_at = ? WHERE id = ?")->execute([$now, (int) $r['id']]);
        $notifyFn((string) $r['user_id'], "✅ درگاه پرداخت <b>{$gatewayTitle}</b> هم‌اکنون دوباره فعال شد!\nمی‌توانید پرداخت خود را از منوی ربات انجام دهید.");
        $count++;
    }
    return $count;
}

/**
 * Mandatory Telegram Stars /paysupport response (5 languages + admin override).
 */
function billing_paysupport_text(string $lang = 'fa'): string
{
    $custom = trim((string) (function_exists('config_get') ? config_get('setting', 'paysupport_text', '') : ''));
    if ($custom !== '') {
        return $custom;
    }
    $support = trim((string) (function_exists('config_get') ? config_get('setting', 'id_support', '') : ''));
    $supLine = $support !== '' ? $support : 'Support';

    return match ($lang) {
        'en' => "💳 <b>Payment & Telegram Stars Support</b>\n\nFor payment inquiries, failed transactions, or refund requests, please contact our official billing support:\n📩 {$supLine}\n\nPlease include your Order ID and payment receipt.",
        'ar' => "💳 <b>دعم المدفوعات و Telegram Stars</b>\n\nللاستفسارات حول الدفع أو المعاملات غير المكتملة أو طلبات الاسترداد، يرجى التواصل مع الدعم الرسمي:\n📩 {$supLine}\n\nيرجى إرفاق رقم الطلب وإيصال الدفع.",
        'ru' => "💳 <b>Поддержка платежей и Telegram Stars</b>\n\nПо вопросам оплаты, незавершённых транзакций и возвратов обратитесь в официальную поддержку:\n📩 {$supLine}\n\nУкажите номер заказа и чек.",
        'zh' => "💳 <b>支付与 Telegram Stars 客服支持</b>\n\n如遇支付问题、扣款未到账或退款申请，请联系官方客服：\n📩 {$supLine}\n\n请附上您的订单号及付款凭证。",
        default => "💳 <b>پشتیبانی پرداخت و Telegram Stars</b>\n\nدر صورت بروز مشکل در پرداخت، کسر وجه یا درخواست بررسی و بازگشت وجه، با پشتیبانی رسمی ما در ارتباط باشید:\n📩 {$supLine}\n\nلطفاً شماره سفارش و رسید پرداخت خود را ارسال نمایید.",
    };
}
