<?php
declare(strict_types=1);

/**
 * SMS Relay Compatible Webhook Endpoint (DDBot-compatible Android SMS Relay app)
 * Auth: Bearer token / X-SMS-Token header / ?token=<sms_webhook_secret>
 * Accepts JSON (text|message|msg|body|content|sms), form POST, or raw text body.
 * On exact unique match -> runs DirectPayment() to deliver VPN service / renew / wallet charge.
 */
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../core/ReceiptAutoMatcher.php';

$secret = trim((string) config_get('setting', 'sms_webhook_secret', ''));
if ($secret === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'sms_webhook_not_configured']);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$json = json_decode($rawBody, true);

$token = trim((string) ($_SERVER['HTTP_X_SMS_TOKEN'] ?? ''));
if ($token === '') {
    $authHdr = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (stripos($authHdr, 'Bearer ') === 0) {
        $token = trim(substr($authHdr, 7));
    }
}
if ($token === '' && isset($_GET['token'])) {
    $token = trim((string) $_GET['token']);
}
if ($token === '' && isset($_POST['token'])) {
    $token = trim((string) $_POST['token']);
}
if ($token === '' && is_array($json) && isset($json['token']) && is_string($json['token'])) {
    $token = trim($json['token']);
}

if ($token === '' || !hash_equals($secret, $token)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$smsText = '';
if (is_array($json)) {
    foreach (['text', 'message', 'msg', 'body', 'content', 'sms'] as $k) {
        if (!empty($json[$k]) && is_string($json[$k])) {
            $smsText = $json[$k];
            break;
        }
    }
}
if ($smsText === '' && !empty($_POST)) {
    foreach (['text', 'message', 'msg', 'body', 'content', 'sms'] as $k) {
        if (!empty($_POST[$k]) && is_string($_POST[$k])) {
            $smsText = $_POST[$k];
            break;
        }
    }
}
if ($smsText === '' && trim($rawBody) !== '' && !is_array($json)) {
    $smsText = $rawBody;
}

if (trim($smsText) === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty_sms']);
    exit;
}

$parsed = receipt_parse_sms($smsText);
$ManagePanel = new ManagePanel();
$setting = config_all('setting');

$result = receipt_match_waiting_order($pdo, $parsed, 'sms_relay', static function (array $pay) use ($pdo, $setting): void {
    global $textbotlang;
    $orderId = (string) ($pay['id_order'] ?? '');
    $uid = (string) ($pay['id_user'] ?? '');
    $uRow = select('user', '*', 'id', $uid, 'select');
    $uLang = is_array($uRow) ? (string) ($uRow['lang'] ?? 'fa') : 'fa';
    $textbotlang = languagechange(__DIR__ . '/..', $uLang);
    clearSelectCache('payment_report');
    DirectPayment($orderId);
    if (!empty($setting['Channel_Report'])) {
        $amtFmt = number_format((int) ($pay['price'] ?? 0));
        $repTopic = config_get('topic', 'paymentreport');
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $repTopic ?: null,
            'text' => "🤖 <b>تایید خودکار پیامکی (SMS Relay)</b>\n\n🧾 کد سفارش: <code>{$orderId}</code>\n👤 کاربر: <code>{$uid}</code>\n💰 مبلغ: <b>{$amtFmt} تومان</b>",
            'parse_mode' => 'HTML',
        ]);
    }
}, 45, true);

echo json_encode($result, JSON_UNESCAPED_UNICODE);
