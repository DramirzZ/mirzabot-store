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
require_once __DIR__ . '/../jdf.php';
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

$result = receipt_match_waiting_order($pdo, $parsed, 'sms_relay', static function (array $pay) use ($pdo, $setting, $parsed): void {
    global $textbotlang, $usernamebot;
    $orderId = (string) ($pay['id_order'] ?? '');
    $uid = (string) ($pay['id_user'] ?? '');
    $uRow = select('user', '*', 'id', $uid, 'select');
    $uLang = is_array($uRow) ? (string) ($uRow['lang'] ?? 'fa') : 'fa';
    $textbotlang = languagechange(__DIR__ . '/..', $uLang);

    // Clear receipt-upload step so user isn't stuck waiting to upload a screenshot
    if (is_array($uRow) && !empty($uRow['step']) && $uRow['step'] !== 'home') {
        $pdo->prepare("UPDATE user SET step = 'home' WHERE id = ?")->execute([$uid]);
        clearSelectCache('user');
    }

    clearSelectCache('payment_report');
    $fullPay = select('payment_report', '*', 'id_order', $orderId, 'select');
    $payData = is_array($fullPay) ? $fullPay : $pay;
    $linkedOrder = paymentOrder($orderId);

    DirectPayment($orderId, __DIR__ . '/../images.jpg');

    if (!empty($setting['Channel_Report'])) {
        $chatReport = $setting['Channel_Report'];
        $amtToman = (int) ($payData['price'] ?? 0);
        $amtFmt = number_format($amtToman);
        $amtRialFmt = number_format($amtToman * 10);
        $uName = (is_array($uRow) && !empty($uRow['username']) && $uRow['username'] !== 'none')
            ? ('@' . ltrim((string) $uRow['username'], '@'))
            : '-';
        $infoBtn = ['text' => 'ℹ️ اطلاعات بیشتر', 'callback_data' => 'auto_info_' . $orderId, 'style' => 'primary'];
        $infoKb = json_encode(['inline_keyboard' => [[$infoBtn]]], JSON_UNESCAPED_UNICODE);

        // 1) Verify-Payment (رسیدها) topic — if receipt photo was already posted, edit it in-place (remove 4 buttons, no duplicate!)
        $verifyTopic = config_get('topic', 'verify_payment');
        $cardText = formatAdminReceiptCard($payData, is_array($uRow) ? $uRow : null, $linkedOrder, '', 'تایید خودکار پیامکی (SMS Relay)');
        $existingGroupMsgId = (int) ($payData['group_message_id'] ?? 0);
        $cardMsgId = 0;
        if ($existingGroupMsgId > 0) {
            $editRes = telegram('editMessageCaption', [
                'chat_id' => $chatReport,
                'message_id' => $existingGroupMsgId,
                'caption' => $cardText,
                'parse_mode' => 'HTML',
                'reply_markup' => $infoKb,
            ]);
            if (is_array($editRes) && !empty($editRes['ok'])) {
                $cardMsgId = $existingGroupMsgId;
            }
        }
        if ($cardMsgId <= 0) {
            $sentCard = telegram('sendmessage', [
                'chat_id' => $chatReport,
                'message_thread_id' => $verifyTopic ?: null,
                'text' => $cardText,
                'parse_mode' => 'HTML',
                'reply_markup' => $infoKb,
            ]);
            $cardMsgId = (int) ($sentCard['result']['message_id'] ?? 0);
        }
        if ($cardMsgId > 0) {
            telegram('setMessageReaction', [
                'chat_id' => $chatReport,
                'message_id' => $cardMsgId,
                'reaction' => json_encode([['type' => 'emoji', 'emoji' => '👍']]),
            ]);
            telegram('sendmessage', [
                'chat_id' => $chatReport,
                'message_thread_id' => $verifyTopic ?: null,
                'reply_to_message_id' => $cardMsgId,
                'text' => "👆🏻 پرداخت با کد پیگیری <code>#{$orderId}</code> به صورت اتوماتیک و با موفقیت تایید گردید.",
                'parse_mode' => 'HTML',
                'reply_markup' => $infoKb,
            ]);
        }

        // 2) Financial / Accounting (حسابداری) topic
        $repTopic = config_get('topic', 'paymentreport');
        $trk = !empty($parsed['tracking_code']) ? ("\n🔎 پیگیری بانکی: <code>" . htmlspecialchars((string) $parsed['tracking_code'], ENT_QUOTES, 'UTF-8') . "</code>") : '';
        telegram('sendmessage', [
            'chat_id' => $chatReport,
            'message_thread_id' => $repTopic ?: null,
            'text' => "🤖 <b>تایید خودکار پیامکی (SMS Relay)</b>\n\n"
                . "🧾 کد سفارش: <code>#{$orderId}</code>\n"
                . "👤 کاربر: <code>{$uid}</code> ({$uName})\n"
                . "💰 مبلغ: <b>{$amtFmt} تومان</b> ({$amtRialFmt} ریال){$trk}",
            'parse_mode' => 'HTML',
            'reply_markup' => $infoKb,
        ]);
    }
}, 45, true);

echo json_encode($result, JSON_UNESCAPED_UNICODE);
