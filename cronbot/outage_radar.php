<?php
/**
 * Cron job: refresh cached Country Internet Disruption Radar signals every 15 minutes.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../panels/OutageRadar.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log('cron outage_radar: PDO not initialized');
    exit(1);
}

try {
    $snap = radar_refresh_all($pdo, 'IR', 15);
    error_log('cron outage_radar: refreshed IR status=' . $snap['overall_status'] . ' score=' . ($snap['score'] ?? 'null'));
} catch (Throwable $e) {
    error_log('cron outage_radar error: ' . $e->getMessage());
}
