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

function tetrapay_finish(bool $ok, string $title, string $detail): never
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<body style="font-family:Tahoma,sans-serif;text-align:center;padding:48px 20px">'
        . '<div style="font-size:44px">' . ($ok ? '&#10003;' : '&#10007;') . '</div>'
        . '<h2 style="color:' . ($ok ? '#2ecc71' : '#e74c3c') . '">'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>'
        . '<p style="color:#666">' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>'
        . '</body></html>';
    exit;
}

$failedTitle = $textbotlang['paymentGateway']['statusFailed'] ?? 'پرداخت ناموفق';
$successTitle = $textbotlang['paymentGateway']['statusSuccess'] ?? 'پرداخت موفق';

$order_id = trim((string) ($_GET['order'] ?? $_GET['order_id'] ?? ''));
$tokenParam = trim((string) ($_GET['token'] ?? ''));

$payment = null;
if ($order_id !== '') {
    $payment = select("payment_report", "*", "id_order", $order_id, "select");
} elseif ($tokenParam !== '') {
    $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE dec_not_confirmed = ? AND Payment_Method = 'tetrapay' LIMIT 1");
    $stmt->execute([$tokenParam]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$payment) {
    tetrapay_finish(false, $failedTitle, 'این سفارش پیدا نشد.');
}

if ($payment['Payment_Method'] !== 'tetrapay') {
    tetrapay_finish(false, $failedTitle, 'این سفارش مربوط به درگاه تتراپی نیست.');
}

if (isPaymentFullySettled($payment)) {
    tetrapay_finish(true, $successTitle, 'پرداخت شما قبلاً با موفقیت تأیید شده است.');
}

$token = trim((string) ($payment['dec_not_confirmed'] ?: $tokenParam));
if ($token === '') {
    tetrapay_finish(false, $failedTitle, 'توکن تراکنش تتراپی یافت نشد.');
}

// Authoritative server-side verification (never trust query ?status=)
$verify = verifyPayTetraPay($token);
if (!empty($verify['error'])) {
    error_log('tetrapay callback verify error: ' . $verify['error']);
    tetrapay_finish(false, $failedTitle, 'خطا در استعلام پرداخت از تتراپی. در صورت کسر وجه با پشتیبانی تماس بگیرید.');
}

$data = $verify['data'] ?? [];
$status = (string) ($data['status'] ?? '');
$remoteOrderId = (string) ($data['order_id'] ?? '');
$expectedRials = (string) ((int) $payment['price'] * 10);
$remoteAmount = (string) ($data['amount'] ?? '');

if ($status !== 'paid') {
    if ($status === 'pending') {
        tetrapay_finish(false, 'در انتظار تأیید', 'پرداخت شما در وضعیت بررسی است. پس از تأیید نهایی به صورت خودکار اعمال خواهد شد.');
    }
    tetrapay_finish(false, $failedTitle, 'پرداخت تکمیل نشده است.');
}

if ($remoteOrderId !== (string) $payment['id_order'] || $remoteAmount !== $expectedRials) {
    error_log("tetrapay callback mismatch for {$payment['id_order']}: remoteOrder={$remoteOrderId}, remoteAmount={$remoteAmount}, expected={$expectedRials}");
    tetrapay_finish(false, $failedTitle, 'مغایرت در مبلغ یا شناسه سفارش.');
}

$orderId = (string) $payment['id_order'];
if (claimPaymentPaid($orderId)) {
    try {
        DirectPayment($orderId, __DIR__ . "/../images.jpg");
        markPaymentDeliveryStatus($orderId, 'done');
    } catch (Throwable $e) {
        markPaymentDeliveryStatus($orderId, 'failed');
        error_log("tetrapay callback DirectPayment error for {$orderId}: " . $e->getMessage());
        tetrapay_finish(false, $failedTitle, 'پرداخت انجام شد اما تحویل سرویس با خطا مواجه شد. لطفاً با پشتیبانی تماس بگیرید.');
    }

    $billed = (int) $payment['price'];
    $cashback = (int) getPaySettingValue('chashbacktetrapay', '0');
    if ($cashback > 0) {
        $buyer = select("user", "*", "id", $payment['id_user'], "select");
        if (is_array($buyer)) {
            $reward = (int) round(($billed * $cashback) / 100);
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
            "💳 <b>پرداخت موفق (تتراپی)</b>\n👤 کاربر: @%s (<code>%s</code>)\n💰 مبلغ: %s تومان\n🧾 سفارش: <code>%s</code>\n🔑 توکن: <code>%s</code>",
            htmlspecialchars((string) ($buyer['username'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $payment['id_user'], ENT_QUOTES, 'UTF-8'),
            number_format($billed),
            htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($token, ENT_QUOTES, 'UTF-8')
        );
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_report,
            'parse_mode' => 'HTML',
        ]);
    }
}

tetrapay_finish(true, $successTitle, 'پرداخت شما با موفقیت تأیید شد. می‌توانید به ربات تلگرام برگردید.');
