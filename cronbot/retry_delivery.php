<?php
declare(strict_types=1);

/**
 * Automatic Delivery Retry Cron
 * Retries payment_report rows where payment_Status = 'paid' AND delivery_status = 'failed'
 * with exponential backoff, max attempts (5), flock-protected state, and admin/channel notices.
 */

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/botapi.php';
require_once dirname(__DIR__) . '/panels.php';
require_once dirname(__DIR__) . '/function.php';
require_once dirname(__DIR__) . '/keyboard.php';
require_once dirname(__DIR__) . '/jdf.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

$maxAttempts = 30;
$stateFile = dirname(__DIR__) . '/storage/delivery_retry_state.json';
@mkdir(dirname($stateFile), 0775, true);

$stateFh = @fopen($stateFile, 'c+');
if ($stateFh === false || !flock($stateFh, LOCK_EX | LOCK_NB)) {
    if ($stateFh !== false) {
        fclose($stateFh);
    }
    return;
}

try {
    rewind($stateFh);
    $rawState = stream_get_contents($stateFh);
    $state = is_string($rawState) && $rawState !== '' ? json_decode($rawState, true) : [];
    if (!is_array($state)) {
        $state = [];
    }

    $stmt = $pdo->query("
        SELECT id_order, id_user, price, Payment_Method, delivery_status
        FROM payment_report
        WHERE payment_Status = 'paid' AND delivery_status IN ('queued', 'failed')
        ORDER BY id ASC
        LIMIT 15
    ");
    $failedOrders = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    if (empty($failedOrders)) {
        return;
    }

    $ManagePanel = $ManagePanel ?? new ManagePanel();
    $setting = config_all('setting');
    $now = time();
    $dirty = false;

    foreach ($failedOrders as $row) {
        $orderId = (string) ($row['id_order'] ?? '');
        $origDeliveryStatus = (string) ($row['delivery_status'] ?? 'failed');
        if ($orderId === '') {
            continue;
        }

        $entry = $state[$orderId] ?? ['attempts' => 0, 'last_try' => 0, 'alerted' => false, 'last_error' => ''];
        $attempts = (int) ($entry['attempts'] ?? 0);
        $lastTry = (int) ($entry['last_try'] ?? 0);

        if ($attempts >= $maxAttempts) {
            if ($origDeliveryStatus === 'queued' && function_exists('refundQueuedOrder')) {
                refundQueuedOrder($orderId);
            }
            if (empty($entry['alerted'])) {
                $alertMsg = "🚨 <b>هشدار شکست تحویل سفارش پس از {$maxAttempts} تلاش خودکار</b>\n"
                    . "🧾 سفارش: <code>" . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8') . "</code>\n"
                    . "👤 کاربر: <code>" . htmlspecialchars((string) ($row['id_user'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>\n"
                    . "💰 مبلغ: <b>" . number_format((int) ($row['price'] ?? 0)) . " تومان</b>\n"
                    . "💳 درگاه: <code>" . htmlspecialchars((string) ($row['Payment_Method'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>\n"
                    . ($origDeliveryStatus === 'queued' ? "♻️ <b>مبلغ سفارش به صورت خودکار به کیف پول کاربر برگشت داده شد.</b>\n" : "")
                    . "❗ آخرین خطا: <code>" . htmlspecialchars(mb_substr((string) ($entry['last_error'] ?? 'unknown'), 0, 200), ENT_QUOTES, 'UTF-8') . "</code>";

                if (!empty($setting['Channel_Report'])) {
                    telegram('sendmessage', [
                        'chat_id'           => $setting['Channel_Report'],
                        'message_thread_id' => config_get('topic', 'delivery_queue') ?: config_get('topic', 'errorreport'),
                        'text'              => $alertMsg,
                        'parse_mode'        => 'HTML',
                    ]);
                }
                $admins = select('admin', 'id_admin', null, null, 'FETCH_COLUMN');
                if (is_array($admins)) {
                    foreach (array_slice($admins, 0, 3) as $admId) {
                        sendmessage((string) $admId, $alertMsg, null, 'HTML');
                    }
                }
                $entry['alerted'] = true;
                $state[$orderId] = $entry;
                $dirty = true;
            }
            continue;
        }

        // Smart backoff: every 2 min (attempts 0..4), every 5 min (5..14), every 15 min (15..29)
        $wait = $attempts < 5 ? 110 : ($attempts < 15 ? 290 : 890);
        if ($lastTry > 0 && ($now - $lastTry) < $wait) {
            continue;
        }

        // Atomically claim the queued/failed order so concurrent runs never double-deliver
        $claim = $pdo->prepare("
            UPDATE payment_report
            SET delivery_status = 'claiming'
            WHERE id_order = ? AND payment_Status = 'paid' AND delivery_status IN ('queued', 'failed')
        ");
        $claim->execute([$orderId]);
        if ($claim->rowCount() !== 1) {
            continue;
        }

        $dirty = true;
        $isRetry = ($origDeliveryStatus === 'queued');
        try {
            $uRow = select('user', '*', 'id', (string) ($row['id_user'] ?? ''), 'select');
            $uLang = is_array($uRow) ? (string) ($uRow['lang'] ?? 'fa') : 'fa';
            $textbotlang = languagechange(dirname(__DIR__), $uLang);

            DirectPayment($orderId, dirname(__DIR__) . '/images.jpg', $isRetry);
            markPaymentDeliveryStatus($orderId, 'done', true);
            unset($state[$orderId]);

            // Notify delivery_queue topic (fallback paymentreport) on successful recovery
            if (!empty($setting['Channel_Report'])) {
                $okMsg = "✅ <b>تحویل خودکار سفارش معوق با موفقیت انجام شد</b>\n"
                    . "🧾 سفارش: <code>" . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8') . "</code>\n"
                    . "👤 کاربر: <code>" . htmlspecialchars((string) ($row['id_user'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>\n"
                    . "💰 مبلغ: <b>" . number_format((int) ($row['price'] ?? 0)) . " تومان</b>\n"
                    . "💳 درگاه: <code>" . htmlspecialchars((string) ($row['Payment_Method'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>";
                telegram('sendmessage', [
                    'chat_id'           => $setting['Channel_Report'],
                    'message_thread_id' => config_get('topic', 'delivery_queue') ?: config_get('topic', 'paymentreport'),
                    'text'              => $okMsg,
                    'parse_mode'        => 'HTML',
                ]);
            }
        } catch (Throwable $e) {
            markPaymentDeliveryStatus($orderId, $origDeliveryStatus, true);
            $entry['attempts'] = $attempts + 1;
            $entry['last_try'] = $now;
            $entry['last_error'] = $e->getMessage();
            $state[$orderId] = $entry;
            error_log("retry_delivery failed (attempt {$entry['attempts']}/{$maxAttempts}) for order {$orderId}: " . $e->getMessage());
        }
    }

    if ($dirty) {
        // Prune stale entries older than 7 days ONLY if they are no longer queued/failed in DB
        $allFailedStmt = $pdo->query("SELECT id_order FROM payment_report WHERE payment_Status = 'paid' AND delivery_status IN ('queued', 'failed')");
        $allFailedIds = [];
        if ($allFailedStmt) {
            foreach ($allFailedStmt->fetchAll(PDO::FETCH_COLUMN) as $fid) {
                $allFailedIds[(string) $fid] = true;
            }
        }
        foreach ($state as $k => $v) {
            if (isset($allFailedIds[(string) $k])) {
                continue;
            }
            if (!is_array($v) || ($now - (int) ($v['last_try'] ?? 0)) > 604800) {
                unset($state[$k]);
            }
        }
        rewind($stateFh);
        ftruncate($stateFh, 0);
        fwrite($stateFh, (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($stateFh);
    }
} finally {
    flock($stateFh, LOCK_UN);
    fclose($stateFh);
}
