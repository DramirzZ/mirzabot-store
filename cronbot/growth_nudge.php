<?php
/**
 * Cron Job: 2-Hour Not-Connected Onboarding Nudge
 * Schedule: every 30 minutes (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

if (config_get('setting', 'onboard_nudge_enabled', '1') === '0') {
    exit(0);
}

$now = time();
$olderThan = $now - 7200;   // 2 hours ago
$newerThan = $now - 21600;  // 6 hours ago
$ManagePanel = new ManagePanel();
$stats = ['checked' => 0, 'nudged' => 0, 'skipped' => 0];

try {
    $stmt = $pdo->prepare("
        SELECT id_invoice, id_user, username, Service_location, name_product
        FROM invoice
        WHERE Status = 'active'
          AND onboard_nudged_at = 0
          AND CAST(time_sell AS UNSIGNED) BETWEEN ? AND ?
        ORDER BY time_sell ASC
        LIMIT 35
    ");
    $stmt->execute([$newerThan, $olderThan]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $inv) {
        $stats['checked']++;
        $du = $ManagePanel->DataUser((string) $inv['Service_location'], (string) $inv['username']);
        $used = is_array($du) ? (int) ($du['used_traffic'] ?? 0) : -1;
        $pdo->prepare("UPDATE invoice SET onboard_nudged_at = ? WHERE id_invoice = ?")
            ->execute([$now, (string) $inv['id_invoice']]);
        if ($used === 0) {
            $msg = "👋 سلام! متوجه شدیم بیش از ۲ ساعت از خرید سرویس <code>{$inv['username']}</code> گذشته اما هنوز به آن متصل نشده‌اید.\n\n"
                 . "اگر در وارد کردن لینک اشتراک یا انتخاب اپلیکیشن نیاز به راهنمایی دارید، از منوی «آموزش اتصال» استفاده کنید یا به پشتیبانی پیام دهید.";
            if (function_exists('sendmessage')) {
                sendmessage((string) $inv['id_user'], $msg, null, 'HTML');
            }
            $stats['nudged']++;
        } else {
            $stats['skipped']++;
        }
    }
    if (PHP_SAPI === 'cli') {
        echo json_encode($stats, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/growth_nudge error: ' . $e->getMessage());
}
