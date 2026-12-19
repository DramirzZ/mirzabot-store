<?php
/**
 * Cron Job: End-to-End Panel Health Watchdog
 * Schedule: every 5 minutes (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../core/OpsService.php';
require_once __DIR__ . '/../core/NodeHealthGuard.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

try {
    $res = ops_probe_panels($pdo);
    $guardRes = node_health_sync_from_probes($pdo, $res);
    if (PHP_SAPI === 'cli') {
        echo json_encode(['probed' => count($res), 'guard' => $guardRes, 'results' => $res], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/status_watchdog error: ' . $e->getMessage());
}
