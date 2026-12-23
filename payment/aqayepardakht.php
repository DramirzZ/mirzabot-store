<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();

$invoice_id = trim((string) ($_POST['invoice_id'] ?? ''));
$transid = trim((string) ($_POST['transid'] ?? ''));
if ($invoice_id === '' || $transid === '') {
    http_response_code(400);
    exit('invalid request');
}
$setting = config_all('setting');
$PaySetting = config_get('pay', "merchant_id_aqayepardakht");
$payment_row = select("payment_report", "*", "id_order", $invoice_id, "select");
if (!is_array($payment_row) || $payment_row['Payment_Method'] !== "aqayepardakht") {
    http_response_code(404);
    exit('order not found');
}
if ($payment_row['payment_Status'] == "expire") {
    exit('order expired');
}
if (!empty($payment_row['dec_not_confirmed']) && !hash_equals((string) $payment_row['dec_not_confirmed'], (string) $transid)) {
    http_response_code(400);
    exit('invalid transid');
}
$Payment_report = $payment_row['price'];
$price = $Payment_report;
// verify Transaction

$data = [
'pin'    => $PaySetting,
'amount'    => $Payment_report,
'transid' => $transid,
];
$data = json_encode($data);
$ch = curl_init('https://panel.aqayepardakht.ir/api/v2/verify');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLINFO_HEADER_OUT, true);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $data);

curl_setopt($ch, CURLOPT_HTTPHEADER, array(
'Content-Type: application/json',
'Content-Length: ' . strlen($data))
);
$rawResult = curl_exec($ch);
$result = ($rawResult !== false) ? json_decode($rawResult) : null;
if (is_object($result) && ($result->code ?? '') == "1") {
    $payment_status = $textbotlang['paymentGateway']['statusSuccess'];
    $price = $Payment_report;
    $dec_payment_status = $textbotlang['paymentGateway']['descThanks'];
    $Payment_report = select("payment_report", "*", "id_order", $invoice_id,"select");
    if(is_array($Payment_report) && claimPaymentPaid($invoice_id)){
    $textbotlang = languagechange();
    $deliveryOk = true;
    try {
        DirectPayment($invoice_id,"../images.jpg");
        markPaymentDeliveryStatus($invoice_id, 'done');
    } catch (Throwable $directPaymentError) {
        $deliveryOk = false;
        markPaymentDeliveryStatus($invoice_id, 'failed');
        error_log("DirectPayment failed for order {$invoice_id}: " . $directPaymentError->getMessage());
        if (function_exists('sendPaymentDeliveryFailureNotice')) {
            sendPaymentDeliveryFailureNotice((string) $Payment_report['id_user'], (string) $invoice_id);
        }
        $payment_status = 'پرداخت موفق — در انتظار تحویل خودکار';
        $dec_payment_status = 'پرداخت شما با موفقیت ثبت شد اما تحویل سرویس با تأخیر مواجه شد. سیستم به‌صورت خودکار مجدداً تلاش می‌کند؛ در صورت نیاز کد سفارش ' . htmlspecialchars((string) $invoice_id, ENT_QUOTES, 'UTF-8') . ' را به پشتیبانی ارسال کنید.';
    }
    if ($deliveryOk) {
    $pricecashback = (int) config_get('pay', "chashbackaqaypardokht");
    $__q16 = $pdo->prepare("SELECT * FROM user WHERE id = ? LIMIT 1");
    $__q16->bindValue(1, $Payment_report['id_user'], PDO::PARAM_STR);
    $__q16->execute();
    $Balance_id = $__q16->fetch(PDO::FETCH_ASSOC);
    if($pricecashback > 0 && is_array($Balance_id) && !empty($Balance_id['id'])){
        $result = (int) round(((int) $Payment_report['price'] * $pricecashback) / 100);
        if ($result > 0) {
            addBalance($Balance_id['id'], $result);
            $text_report = sprintf($textbotlang['paymentGateway']['giftReport'], $result);
            sendmessage($Balance_id['id'], $text_report, null, 'HTML');
        }
    }
    $paymentreports = config_get('topic', "paymentreport");
    $buyerUsername = htmlspecialchars(is_array($Balance_id) ? (string) ($Balance_id['username'] ?? '-') : '-', ENT_QUOTES, 'UTF-8');
    $safeUserId = htmlspecialchars((string) $Payment_report['id_user'], ENT_QUOTES, 'UTF-8');
    $text_report = sprintf($textbotlang['paymentGateway']['reportAqayepardakht'], $safeUserId, $buyerUsername, $price);
    if (!empty($setting['Channel_Report'])) {
        telegram('sendmessage',[
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $paymentreports,
        'text' => $text_report,
        'parse_mode' => "HTML"
        ]);
    }
    }
}
}else {
        $payment_status = $textbotlang['paymentGateway']['statusFailed'];
     $dec_payment_status = "";
}
?>
<html>
<head>
    <title><?php echo $textbotlang['paymentGateway']['invoiceTitle'] ?></title>
    <style>
    @font-face {
    font-family: 'vazir';
    src: url('/Vazir.eot');
    src: local('☺'), url('../fonts/Vazir.woff') format('woff'), url('../fonts/Vazir.ttf') format('truetype');
}

        body {
            font-family:vazir;
            background-color: #f2f2f2;
            margin: 0;
            padding: 20px;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
        }

        .confirmation-box {
            background-color: #ffffff;
            border-radius: 8px;
            width:25%;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            padding: 40px;
            text-align: center;
        }

        h1 {
            color: #333333;
            margin-bottom: 20px;
        }

        p {
            color: #666666;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>
    <div class="confirmation-box">
        <h1><?php echo htmlspecialchars((string) $payment_status, ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?php echo $textbotlang['paymentGateway']['invoiceTransactionNo'] ?><span><?php echo htmlspecialchars((string) $invoice_id, ENT_QUOTES, 'UTF-8') ?></span></p>
        <p><?php echo $textbotlang['paymentGateway']['invoiceAmount'] ?>  <span><?php echo htmlspecialchars((string) $price, ENT_QUOTES, 'UTF-8'); ?></span><?php echo $textbotlang['paymentGateway']['invoiceAmountUnit'] ?></p>
        <p><?php echo $textbotlang['paymentGateway']['invoiceDate'] ?> <span>  <?php echo jdate('Y/m/d')  ?>  </span></p>
        <p><?php echo htmlspecialchars((string) $dec_payment_status, ENT_QUOTES, 'UTF-8') ?></p>
    </div>
</body>
</html>
