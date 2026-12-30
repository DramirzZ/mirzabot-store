<?php
/**
 * Cron Job: Smart Non-Buyer Conversion & Win-Back Engine
 * Runs every 10 minutes; sends during active IRST hours (10:00-23:30)
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../core/ConversionEngine.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

try {
    $batchLimit = max(10, min(50, (int) config_get('setting', 'conv_batch_limit', '30')));
    $convPanel = new ManagePanel();
    $verifyExpired = static function (array $inv) use ($convPanel): string {
        $loc = trim((string) ($inv['Service_location'] ?? ''));
        $uname = trim((string) ($inv['username'] ?? ''));
        if ($loc === '' || $uname === '') {
            return 'unknown';
        }
        try {
            $du = $convPanel->DataUser($loc, $uname);
            if (!is_array($du) || ($du['status'] ?? '') === 'Unsuccessful') {
                return 'unknown';
            }
            $st = strtolower((string) ($du['status'] ?? ''));
            if ($st === 'expired') {
                return 'expired_time';
            }
            if ($st === 'limited') {
                return 'expired_volume';
            }
            if ($st === 'disabled') {
                return 'expired_time';
            }
            $exp = (int) ($du['expire'] ?? 0);
            if ($exp > 0 && $exp < (time() - 43200)) {
                return 'expired_time';
            }
            $lim = (int) ($du['data_limit'] ?? 0);
            $used = (int) ($du['used_traffic'] ?? 0);
            if ($lim > 0 && $used >= $lim) {
                return 'expired_volume';
            }
            return 'still_active';
        } catch (Throwable $e) {
            return 'unknown';
        }
    };

    $res = conversion_run_batch(
        $pdo,
        static function (string $uid, string $text, string $kb): string {
            $resp = telegram('sendMessage', [
                'chat_id' => $uid,
                'text' => $text,
                'parse_mode' => 'HTML',
                'reply_markup' => $kb,
            ]);
            if (is_array($resp) && !empty($resp['ok'])) {
                return 'sent';
            }
            $errCode = (int) ($resp['error_code'] ?? 0);
            $errDesc = strtolower((string) ($resp['description'] ?? ''));
            if (
                $errCode === 403
                || ($errCode === 400 && (
                    str_contains($errDesc, 'chat not found')
                    || str_contains($errDesc, 'user is deactivated')
                    || str_contains($errDesc, 'bot can\'t initiate')
                    || str_contains($errDesc, 'user_id_invalid')
                ))
            ) {
                return 'blocked';
            }
            return 'retry';
        },
        $batchLimit,
        false,
        $verifyExpired
    );

    if (PHP_SAPI === 'cli') {
        echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
} catch (Throwable $e) {
    error_log('cronbot/conversion_nudge error: ' . $e->getMessage());
}
