<?php
/**
 * Wave 2 — Authenticated Bank SMS Forwarder Webhook
 * Headers:
 *   X-SMS-Timestamp: unix timestamp (within +/-300s)
 *   X-SMS-Signature: hex(HMAC-SHA256(timestamp + "." + raw_body, sms_webhook_secret))
 *   X-SMS-Nonce: optional per-request unique nonce
 * Body: JSON {"text": "..."} or form field "text"
 */
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../core/ReceiptAutoMatcher.php';

$secret = trim((string) config_get('setting', 'sms_webhook_secret', ''));
if ($secret === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'sms_webhook_not_configured']);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$sig = trim((string) ($_SERVER['HTTP_X_SMS_SIGNATURE'] ?? ''));
$tsRaw = trim((string) ($_SERVER['HTTP_X_SMS_TIMESTAMP'] ?? ''));
$nonceRaw = trim((string) ($_SERVER['HTTP_X_SMS_NONCE'] ?? ''));
$json = json_decode($rawBody, true);
if ($tsRaw === '' && is_array($json) && isset($json['timestamp'])) {
    $tsRaw = trim((string) $json['timestamp']);
}
if ($nonceRaw === '' && is_array($json) && isset($json['nonce'])) {
    $nonceRaw = trim((string) $json['nonce']);
}

$ts = ctype_digit($tsRaw) ? (int) $tsRaw : ($tsRaw !== '' ? (int) strtotime($tsRaw) : 0);
if ($ts <= 0 || abs(time() - $ts) > 300) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_or_expired_timestamp']);
    exit;
}

$expectedTs = hash_hmac('sha256', $tsRaw . '.' . $rawBody, $secret);
if ($sig === '' || !hash_equals($expectedTs, $sig)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_signature']);
    exit;
}

// Prune expired nonce files older than 600s
$pruneCutoff = time() - 600;
foreach (glob(sys_get_temp_dir() . '/mirza_sms_nonce_*') ?: [] as $oldNonce) {
    $mtime = @filemtime($oldNonce);
    if ($mtime !== false && $mtime < $pruneCutoff) {
        @unlink($oldNonce);
    }
}

// Atomic nonce replay protection (300s window)
$nonceKey = $nonceRaw !== '' ? ($tsRaw . ':' . $nonceRaw) : ($tsRaw . ':' . hash('sha256', $rawBody));
$nonceFile = sys_get_temp_dir() . '/mirza_sms_nonce_' . hash('sha256', $nonceKey);
$nfh = @fopen($nonceFile, 'x');
if ($nfh === false) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'replay_detected']);
    exit;
}
@chmod($nonceFile, 0600);
fwrite($nfh, (string) time());
fclose($nfh);

$smsText = is_array($json) ? (string) ($json['text'] ?? $json['message'] ?? '') : (string) ($_POST['text'] ?? '');
if (trim($smsText) === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty_sms']);
    exit;
}

$parsed = receipt_parse_sms($smsText);
$botToken = (string) ($APIKEY ?? '');
$result = receipt_match_waiting_order($pdo, $parsed, 'sms', static function (array $pay) use ($botToken): void {
    if ($botToken === '') {
        return;
    }
    $amt = number_format((int) $pay['price']);
    $msg = "✅ واریز کارت‌به‌کارت شما به مبلغ <b>{$amt} تومان</b> (سفارش <code>{$pay['id_order']}</code>) به‌صورت خودکار تأیید و به کیف‌پول شما اضافه شد.";
    $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_POSTFIELDS     => ['chat_id' => (string) $pay['id_user'], 'text' => $msg, 'parse_mode' => 'HTML'],
    ]);
    curl_exec($ch);
});

echo json_encode($result, JSON_UNESCAPED_UNICODE);
