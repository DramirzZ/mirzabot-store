<?php
/**
 * Cron Job: Smart Non-Buyer Conversion Engine
 * Runs every 20 minutes; sends only during peak IRST hours (12:00-16:30 & 19:30-23:30)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../core/ConversionEngine.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

try {
    $batchLimit = max(5, min(30, (int) config_get('setting', 'conv_batch_limit', '15')));
    $res = conversion_run_batch($pdo, static function (string $uid, string $text, string $kb): bool {
        $resp = telegram('sendMessage', [
            'chat_id' => $uid,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => $kb,
        ]);
        return is_array($resp) && !empty($resp['ok']);
    }, $batchLimit, false);

    if (PHP_SAPI === 'cli') {
        echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/conversion_nudge error: ' . $e->getMessage());
}
