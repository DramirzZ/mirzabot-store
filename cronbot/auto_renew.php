<?php
/**
 * Cron Job: Auto-Renewal + Grace Period, Expired Split-Payment Release, Abandoned-Cart Nudge
 * Schedule: every 15 minutes (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../core/RetentionService.php';
require_once __DIR__ . '/../core/BillingService.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

$ManagePanel = new ManagePanel();

$notifyFn = static function (string $userId, string $text): void {
    try {
        if (function_exists('sendmessage')) {
            sendmessage($userId, $text, null, 'HTML');
        }
    } catch (Throwable $e) {
        error_log('auto_renew notify error: ' . $e->getMessage());
    }
};

$extendFn = static function (array $inv, array $plan) use ($ManagePanel): array {
    $panel = select('marzban_panel', '*', 'name_panel', (string) ($inv['Service_location'] ?? ''), 'select');
    if (!is_array($panel) || empty($panel['code_panel'])) {
        return ['ok' => false, 'error' => 'panel_not_found'];
    }
    $method = (string) ($panel['Method_extend'] ?? 'Add volume and time');
    $gb = (float) ($plan['Volume_constraint'] ?? $inv['Volume'] ?? 0);
    $days = max(1, (int) ($plan['Service_time'] ?? $inv['Service_time'] ?? 30));
    $codeProd = (string) ($plan['code_product'] ?? '');
    if ($codeProd === '') {
        $codeProd = 'custom_volume';
    }
    $res = $ManagePanel->extend($method, $gb, $days, (string) $inv['username'], $codeProd, (string) $panel['code_panel']);
    if (!empty($res['status'])) {
        return ['ok' => true];
    }
    return ['ok' => false, 'error' => (string) ($res['msg'] ?? 'extend_failed')];
};

try {
    $renewStats = retention_process_auto_renewals($pdo, $extendFn, $notifyFn);
    $releasedSplits = billing_release_expired_splits($pdo, 3600);
    $nudgeStats = billing_nudge_abandoned_carts($pdo, $notifyFn, 1800, 7200);

    if (PHP_SAPI === 'cli') {
        echo json_encode([
            'auto_renew'      => $renewStats,
            'released_splits' => $releasedSplits,
            'abandoned_nudge' => $nudgeStats,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/auto_renew fatal: ' . $e->getMessage());
}
