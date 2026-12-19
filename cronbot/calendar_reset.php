<?php
/**
 * Cron Job: Calendar-Day Monthly Traffic Reset
 * Schedule: daily at 01:00 (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../core/OpsService.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

$ManagePanel = new ManagePanel();
try {
    $stats = ops_run_calendar_resets($pdo, static function (array $inv) use ($ManagePanel): bool {
        $r = $ManagePanel->ResetUserDataUsage((string) $inv['username'], (string) $inv['Service_location']);
        return is_array($r) ? (!empty($r['status']) || !isset($r['status'])) : (bool) $r;
    });
    if (PHP_SAPI === 'cli') {
        echo json_encode($stats, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/calendar_reset error: ' . $e->getMessage());
}
