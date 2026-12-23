<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../panels.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();

$Authority = trim((string) ($_GET['Authority'] ?? ''));
$StatusPayment = trim((string) ($_GET['Status'] ?? ''));
if ($Authority === '') {
    http_response_code(400);
    exit('invalid request');
}
$setting = config_all('setting');
$PaySetting = config_get('pay', "merchant_zarinpal");
$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE dec_not_confirmed = ? AND Payment_Method = 'zarinpal' LIMIT 1");
$stmt->execute([$Authority]);
$Payment_reports = $stmt->fetch(PDO::FETCH_ASSOC);
if (!is_array($Payment_reports)) {
    http_response_code(404);
    exit('order not found');
}
if ($Payment_reports['payment_Status'] == "expire") {
    exit('order expired');
}
$price = $Payment_reports['price'];
$invoice_id = $Payment_reports['id_order'];
// verify Transaction
$dec_payment_status = "";
$payment_status = "";
if($StatusPayment == "OK"){
        $curl = curl_init();

curl_setopt_array($curl, array(
  CURLOPT_URL => 'https://api.zarinpal.com/pg/v4/payment/verify.json',
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_ENCODING => '',
  CURLOPT_MAXREDIRS => 10,
  CURLOPT_CONNECTTIMEOUT => 5,
  CURLOPT_TIMEOUT => 15,
  CURLOPT_FOLLOWLOCATION => true,
  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
  CURLOPT_CUSTOMREQUEST => 'POST',
  CURLOPT_HTTPHEADER => array(
    'Content-Type: application/json',
    'Accept: application/json'
  ),
));
curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
  "merchant_id" => $PaySetting,
  "amount"=> $price,
  "authority" => $Authority,
  "description" => $Payment_reports['id_user']
        ]));
$rawResponse = curl_exec($curl);
$response = ($rawResponse !== false) ? json_decode($rawResponse, true) : null;
if (!is_array($response)) {
    $response = [];
}
$payment_status = $textbotlang['paymentGateway']['zarinpalErrors'][$response['errors']['code'] ?? ''] ?? '';
 if(($response['data']['message'] ?? '') == "Verified" || ($response['data']['message'] ?? '') == "Paid"){
    $payment_status = $textbotlang['paymentGateway']['statusSuccess'];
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
    $pricecashback = (int) config_get('pay', "chashbackzarinpal");
    $Balance_id = select("user","*","id",$Payment_report['id_user'],"select");
    if($pricecashback > 0 && is_array($Balance_id) && !empty($Balance_id['id'])){
        $result = (int) round(((int) $Payment_report['price'] * $pricecashback) / 100);
        if ($result > 0) {
            addBalance($Balance_id['id'], $result);
            $text_report = sprintf($textbotlang['paymentGateway']['giftReport'], $result);
            sendmessage($Balance_id['id'], $text_report, null, 'HTML');
        }
    }
    $paymentreports = config_get('topic', "paymentreport");
    $refcode = htmlspecialchars((string) ($response['data']['ref_id'] ?? ''), ENT_QUOTES, 'UTF-8');
    $cart_number = htmlspecialchars((string) ($response['data']['card_pan'] ?? ''), ENT_QUOTES, 'UTF-8');
    $price = number_format((int) $price);
    $buyerUsername = htmlspecialchars(is_array($Balance_id) ? (string) ($Balance_id['username'] ?? '-') : '-', ENT_QUOTES, 'UTF-8');
    $safeUserId = htmlspecialchars((string) $Payment_report['id_user'], ENT_QUOTES, 'UTF-8');
    $text_report = sprintf($textbotlang['paymentGateway']['reportZarinpal'], $safeUserId, $buyerUsername, $price, $refcode, $cart_number);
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
        $payment_status = $textbotlang['paymentGateway']['zarinpalResultCodes'][$response['errors']['code'] ?? ''] ?? $textbotlang['paymentGateway']['statusFailed'];
     $dec_payment_status = "";
}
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
        <p><?php echo $textbotlang['paymentGateway']['invoiceAmount'] ?>  <span><?php echo htmlspecialchars((string) $price, ENT_QUOTES, 'UTF-8') ?></span><?php echo $textbotlang['paymentGateway']['invoiceAmountUnit'] ?></p>
        <p><?php echo $textbotlang['paymentGateway']['invoiceDate'] ?> <span>  <?php echo jdate('Y/m/d')  ?>  </span></p>
        <p><?php echo htmlspecialchars((string) $dec_payment_status, ENT_QUOTES, 'UTF-8') ?></p>
    </div>
</body>
</html>
