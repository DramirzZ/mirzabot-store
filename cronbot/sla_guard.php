<?php
/**
 * Cron Job: SLA Guarantee Evaluator (OutageRadar-Linked)
 * Schedule: every 30 minutes (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../core/SlaGuarantee.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit(0);
}

try {
    $eval = sla_evaluate($pdo);
    $appliedRes = null;

    if (!empty($eval['ok']) && ($eval['mode'] ?? 'approval') === 'auto' && !empty($eval['run_id'])) {
        $applyFn = static function (array $inv, float $gb, int $days) use ($pdo): array {
            $addSec = $days * 86400;
            $pdo->prepare("UPDATE invoice SET Service_time = Service_time + ?, Volume = Volume + ? WHERE id_invoice = ? LIMIT 1")
                ->execute([$days, $gb, (string) $inv['id_invoice']]);
            return ['ok' => true];
        };
        $notifyFn = static function (string $uid, string $msg): void {
            if (function_exists('sendmessage')) {
                sendmessage($uid, $msg, null, 'HTML');
            }
        };
        $appliedRes = sla_apply_run($pdo, (int) $eval['run_id'], $applyFn, $notifyFn, 'sla_auto_cron');
    }

    if (PHP_SAPI === 'cli') {
        echo json_encode(['eval' => $eval, 'auto_apply' => $appliedRes], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/sla_guard error: ' . $e->getMessage());
}
