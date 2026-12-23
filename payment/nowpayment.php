<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
$rawBody = (string) file_get_contents("php://input");
$dataObj = json_decode($rawBody, false);
$data = json_decode($rawBody, true);
if (!is_array($data) || !($dataObj instanceof stdClass)) {
    http_response_code(400);
    return;
}

// Verify NOWPayments HMAC-SHA512 IPN signature (x-nowpayments-sig)
// Preserves {} objects vs [] arrays by sorting decoded stdClass objects recursively.
$ipnSecret = trim((string) (config_get('pay', 'nowpayments_ipn_secret', '') ?: config_get('pay', 'ipn_nowpayment', '')));
if ($ipnSecret === '' || $ipnSecret === '0') {
    error_log('nowpayment webhook: IPN secret not configured');
    http_response_code(503);
    return;
}
$sigHeader = trim((string) ($_SERVER['HTTP_X_NOWPAYMENTS_SIG'] ?? ''));
if ($sigHeader === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strtolower($k) === 'x-nowpayments-sig') {
            $sigHeader = trim((string) $v);
            break;
        }
    }
}
$nowpaySortRecursive = static function ($val) use (&$nowpaySortRecursive) {
    if ($val instanceof stdClass) {
        $vars = get_object_vars($val);
        ksort($vars);
        $sorted = new stdClass();
        foreach ($vars as $k => $v) {
            $sorted->{$k} = $nowpaySortRecursive($v);
        }
        return $sorted;
    }
    if (is_array($val)) {
        return array_map($nowpaySortRecursive, $val);
    }
    return $val;
};
$sortedPayload = $nowpaySortRecursive($dataObj);
$expectedSig = hash_hmac('sha512', (string) json_encode($sortedPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ipnSecret);
if ($sigHeader === '' || !hash_equals($expectedSig, strtolower($sigHeader))) {
    error_log('nowpayment webhook: invalid x-nowpayments-sig');
    http_response_code(401);
    return;
}

if (isset($data['payment_status'], $data['payment_id']) && $data['payment_status'] == "finished") {
    $paymentId = preg_replace('/[^0-9A-Za-z_-]/', '', (string) $data['payment_id']);
    if ($paymentId === '') {
        http_response_code(400);
        return;
    }
    $pay = StatusPayment($paymentId);
    if (!is_array($pay) || ($pay['payment_status'] ?? '') !== "finished") {
        return;
    }
    // Verify paid currency against configured/expected invoice currency and paid amount (1% rounding tolerance)
    $expectedCurrency = strtolower(trim((string) (config_get('pay', 'nowpayments_currency', '') ?: ($data['price_currency'] ?? 'usd'))));
    $priceCurrency = strtolower(trim((string) ($pay['price_currency'] ?? '')));
    $priceAmount = (float) ($pay['price_amount'] ?? 0);
    $payAmount = (float) ($pay['pay_amount'] ?? 0);
    $actuallyPaid = (float) ($pay['actually_paid'] ?? 0);
    if ($priceCurrency === '' || $expectedCurrency === '' || $priceCurrency !== $expectedCurrency || $priceAmount <= 0 || $payAmount <= 0 || $actuallyPaid < ($payAmount * 0.99)) {
        error_log("nowpayment webhook: amount/currency mismatch for payment {$paymentId} (currency={$priceCurrency}, expected_currency={$expectedCurrency}, paid={$actuallyPaid}, expected={$payAmount})");
        http_response_code(400);
        return;
    }
    $Payment_report = select("payment_report", "*", "id_order", (string) ($pay['order_id'] ?? ''), "select");
    if (is_array($Payment_report) && $Payment_report['Payment_Method'] === "nowpayment" && (string) $Payment_report['dec_not_confirmed'] === (string) ($pay['invoice_id'] ?? '')) {
        if (!claimPaymentPaid($Payment_report['id_order']))
            return;
        try {
            DirectPayment($Payment_report['id_order'], "../images.jpg");
            markPaymentDeliveryStatus($Payment_report['id_order'], 'done');
        } catch (Throwable $directPaymentError) {
            markPaymentDeliveryStatus($Payment_report['id_order'], 'failed');
            error_log("DirectPayment failed for order {$Payment_report['id_order']}: " . $directPaymentError->getMessage());
            if (function_exists('sendPaymentDeliveryFailureNotice')) {
                sendPaymentDeliveryFailureNotice((string) $Payment_report['id_user'], (string) $Payment_report['id_order']);
            }
            return;
        }
        $pricecashback = (int) config_get('pay', "cashbacknowpayment");
        $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
        if ($pricecashback > 0 && is_array($Balance_id) && !empty($Balance_id['id'])) {
            $result = (int) round(((int) $Payment_report['price'] * $pricecashback) / 100);
            if ($result > 0) {
                addBalance($Balance_id['id'], $result);
                $text_report = sprintf($textbotlang['paymentGateway']['giftReport'], $result);
                sendmessage($Balance_id['id'], $text_report, null, 'HTML');
            }
        }
        $buyerUsername = is_array($Balance_id) ? (string) ($Balance_id['username'] ?? '-') : '-';
        $buyerId = is_array($Balance_id) ? (string) ($Balance_id['id'] ?? $Payment_report['id_user']) : (string) $Payment_report['id_user'];
        $text_reportpayment = sprintf($textbotlang['paymentGateway']['reportNowpayment'], $buyerUsername, $buyerId, $Payment_report['price'], $pay['actually_paid'] ?? 0);
        if (!empty($setting['Channel_Report'])) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $paymentreports,
                'text' => $text_reportpayment,
                'parse_mode' => "HTML"
            ]);
        }
    }
}