<?php
declare(strict_types=1);

/**
 * Automatic Delivery Retry Cron
 * Retries payment_report rows where payment_Status = 'paid' AND delivery_status = 'failed'
 * with exponential backoff, max attempts (5), and admin alert on exhaustion.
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

$maxAttempts = 5;
$backoffSeconds = [120, 300, 600, 1200, 1800];
$stateFile = dirname(__DIR__) . '/storage/delivery_retry_state.json';
$state = json_decode((string) @file_get_contents($stateFile), true);
if (!is_array($state)) {
    $state = [];
}

$stmt = $pdo->query("
    SELECT id_order, id_user, price, Payment_Method
    FROM payment_report
    WHERE payment_Status = 'paid' AND delivery_status = 'failed'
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
    if ($orderId === '') {
        continue;
    }

    $entry = $state[$orderId] ?? ['attempts' => 0, 'last_try' => 0, 'alerted' => false, 'last_error' => ''];
    $attempts = (int) ($entry['attempts'] ?? 0);
    $lastTry = (int) ($entry['last_try'] ?? 0);

    if ($attempts >= $maxAttempts) {
        if (empty($entry['alerted'])) {
            $alertMsg = "🚨 <b>هشدار شکست تحویل سفارش پس از {$maxAttempts} تلاش خودکار</b>\n"
                . "🧾 سفارش: <code>" . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "👤 کاربر: <code>" . htmlspecialchars((string) ($row['id_user'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "💰 مبلغ: <b>" . number_format((int) ($row['price'] ?? 0)) . " تومان</b>\n"
                . "💳 درگاه: <code>" . htmlspecialchars((string) ($row['Payment_Method'] ?? ''), ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "❗ آخرین خطا: <code>" . htmlspecialchars(mb_substr((string) ($entry['last_error'] ?? 'unknown'), 0, 200), ENT_QUOTES, 'UTF-8') . "</code>";

            if (!empty($setting['Channel_Report'])) {
                telegram('sendmessage', [
                    'chat_id'           => $setting['Channel_Report'],
                    'message_thread_id' => config_get('topic', 'errorreport'),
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

    $wait = $backoffSeconds[min($attempts, count($backoffSeconds) - 1)];
    if ($lastTry > 0 && ($now - $lastTry) < $wait) {
        continue;
    }

    // Atomically claim the failed order so concurrent cron runs never double-deliver
    $claim = $pdo->prepare("
        UPDATE payment_report
        SET delivery_status = 'claiming'
        WHERE id_order = ? AND payment_Status = 'paid' AND delivery_status = 'failed'
    ");
    $claim->execute([$orderId]);
    if ($claim->rowCount() !== 1) {
        continue;
    }

    $dirty = true;
    try {
        DirectPayment($orderId, dirname(__DIR__) . '/images.jpg');
        markPaymentDeliveryStatus($orderId, 'done');
        unset($state[$orderId]);
    } catch (Throwable $e) {
        markPaymentDeliveryStatus($orderId, 'failed');
        $entry['attempts'] = $attempts + 1;
        $entry['last_try'] = $now;
        $entry['last_error'] = $e->getMessage();
        $state[$orderId] = $entry;
        error_log("retry_delivery failed (attempt {$entry['attempts']}/{$maxAttempts}) for order {$orderId}: " . $e->getMessage());
    }
}

if ($dirty) {
    // Prune stale entries older than 7 days
    foreach ($state as $k => $v) {
        if (!is_array($v) || ($now - (int) ($v['last_try'] ?? 0)) > 604800) {
            unset($state[$k]);
        }
    }
    @mkdir(dirname($stateFile), 0775, true);
    @file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}
