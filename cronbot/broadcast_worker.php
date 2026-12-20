<?php
/**
 * Cron Job: Segmented Broadcast Queue Worker
 * Schedule: every 1 minute (registered in cronbot/jobs.php)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../core/BroadcastEngine.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

$botToken = (string) ($APIKEY ?? '');
if ($botToken === '') {
    return;
}

$sendFn = static function (string $chatId, string $html) use ($botToken): array {
    $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_POSTFIELDS     => [
            'chat_id'    => $chatId,
            'text'       => $html,
            'parse_mode' => 'HTML',
        ],
    ]);
    $raw = curl_exec($ch);
    $dec = is_string($raw) ? json_decode($raw, true) : null;
    if (!empty($dec['ok'])) {
        usleep(40000);
        return ['ok' => true];
    }
    return [
        'ok'          => false,
        'error'       => (string) ($dec['description'] ?? 'telegram_error'),
        'retry_after' => (int) ($dec['parameters']['retry_after'] ?? 0),
    ];
};

try {
    $res = bcast_process_batch($pdo, $sendFn, 40);
    if (PHP_SAPI === 'cli') {
        echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/broadcast_worker error: ' . $e->getMessage());
}
