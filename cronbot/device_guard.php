<?php
/**
 * Cron Job: Multi-Node Concurrent Device / HWID Guard
 * Schedule: every 15 minutes (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../core/DeviceGuard.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

$ManagePanel = new ManagePanel();
$adminId = (string) ($adminnumber ?? '');

$stats = device_guard_scan(
    $pdo,
    static function (string $msg) use ($adminId): void {
        if ($adminId !== '' && function_exists('sendmessage')) {
            sendmessage($adminId, $msg, null, 'HTML');
        }
    },
    static function (string $uid, string $msg): void {
        if (function_exists('sendmessage')) {
            sendmessage($uid, $msg, null, 'HTML');
        }
    },
    static function (string $uname, string $panelName) use ($ManagePanel): bool {
        try {
            $r = $ManagePanel->Change_status($uname, $panelName);
            return is_array($r) ? !empty($r['status']) : (bool) $r;
        } catch (Throwable $e) {
            return false;
        }
    }
);

if (PHP_SAPI === 'cli') {
    echo json_encode($stats, JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
