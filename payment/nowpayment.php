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
$data = json_decode(file_get_contents("php://input"), true);
if (is_array($data) && isset($data['payment_status'], $data['payment_id']) && $data['payment_status'] == "finished") {
    $pay = StatusPayment($data['payment_id']);
    if (!is_array($pay) || ($pay['payment_status'] ?? '') !== "finished")
        return;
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