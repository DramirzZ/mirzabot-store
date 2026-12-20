<?php

ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/tetrapay_client.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();
$textbotlang = languagechange();

function tetrapay_webhook_respond(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    tetrapay_webhook_respond(400, 'empty body');
}

$sigHeader = $_SERVER['HTTP_X_TETRAPAY_SIGNATURE'] ?? '';
if ($sigHeader === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strtolower($k) === 'x-tetrapay-signature') {
            $sigHeader = (string) $v;
            break;
        }
    }
}

$secret = trim((string) getPaySettingValue('tetrapay_webhook_secret', ''));
if ($secret === '' || $secret === '0') {
    error_log('tetrapay webhook: tetrapay_webhook_secret not configured');
    tetrapay_webhook_respond(500, 'not configured');
}

if (!verifyTetraPayWebhookSignature($raw, $sigHeader, $secret)) {
    error_log('tetrapay webhook: invalid signature or expired timestamp');
    tetrapay_webhook_respond(400, 'invalid signature');
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    tetrapay_webhook_respond(400, 'invalid json');
}

$event = (string) ($data['event'] ?? '');
if ($event !== 'payment.paid' || ($data['status'] ?? '') !== 'paid') {
    tetrapay_webhook_respond(200, 'ignored');
}

$orderId = (string) ($data['order_id'] ?? '');
$token = (string) ($data['token'] ?? '');
$amountRials = (string) ($data['amount'] ?? '');

if ($orderId === '') {
    tetrapay_webhook_respond(400, 'missing order_id');
}

$payment = select("payment_report", "*", "id_order", $orderId, "select");
if (!$payment && $token !== '') {
    $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE dec_not_confirmed = ? AND Payment_Method = 'tetrapay' LIMIT 1");
    $stmt->execute([$token]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$payment) {
    error_log("tetrapay webhook: unknown order {$orderId}");
    tetrapay_webhook_respond(404, 'order not found');
}

if ($payment['Payment_Method'] !== 'tetrapay') {
    tetrapay_webhook_respond(400, 'gateway mismatch');
}

if (isPaymentFullySettled($payment)) {
    tetrapay_webhook_respond(200, 'already paid');
}

$storedToken = trim((string) ($payment['dec_not_confirmed'] ?? ''));
if ($storedToken !== '' && ($token === '' || !hash_equals($storedToken, $token))) {
    error_log("tetrapay webhook: token mismatch for {$orderId}");
    tetrapay_webhook_respond(400, 'token mismatch');
}

$billedToman = (int) $payment['price'];
$expectedRials = (string) ($billedToman * 10);
if ($amountRials !== $expectedRials) {
    error_log("tetrapay webhook: amount mismatch for {$orderId}: expected {$expectedRials}, got {$amountRials}");
    tetrapay_webhook_respond(400, 'amount mismatch');
}

if (!claimPaymentPaid($payment['id_order'])) {
    tetrapay_webhook_respond(200, 'already claimed');
}

try {
    DirectPayment($payment['id_order'], __DIR__ . "/../images.jpg");
    markPaymentDeliveryStatus($payment['id_order'], 'done');
} catch (Throwable $e) {
    markPaymentDeliveryStatus($payment['id_order'], 'failed');
    error_log("tetrapay webhook: DirectPayment failed for {$payment['id_order']}: " . $e->getMessage());
    tetrapay_webhook_respond(500, 'delivery failed');
}

$cashback = (int) getPaySettingValue('chashbacktetrapay', '0');
if ($cashback > 0) {
    $buyer = select("user", "*", "id", $payment['id_user'], "select");
    if (is_array($buyer)) {
        $reward = (int) round(($billedToman * $cashback) / 100);
        if ($reward > 0) {
            addBalance($payment['id_user'], $reward);
            $text_gift = sprintf($textbotlang['paymentGateway']['giftReport'], $reward);
            sendmessage($payment['id_user'], $text_gift, null, 'HTML');
        }
    }
}

$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport") ?? null;
if (!empty($setting['Channel_Report']) && $paymentreports) {
    $buyer = select("user", "*", "id", $payment['id_user'], "select");
    $text_report = sprintf(
        "💳 <b>پرداخت موفق (وبهوک تتراپی)</b>\n👤 کاربر: @%s (<code>%s</code>)\n💰 مبلغ: %s تومان\n🧾 سفارش: <code>%s</code>\n🔑 توکن: <code>%s</code>",
        htmlspecialchars((string) ($buyer['username'] ?? '-'), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string) $payment['id_user'], ENT_QUOTES, 'UTF-8'),
        number_format($billedToman),
        htmlspecialchars((string) $payment['id_order'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($token, ENT_QUOTES, 'UTF-8')
    );
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $paymentreports,
        'text' => $text_report,
        'parse_mode' => 'HTML',
    ]);
}

tetrapay_webhook_respond(200, 'ok');
