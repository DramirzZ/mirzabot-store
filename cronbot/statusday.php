<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
$textbotlang = languagechange();
$setting = config_all('setting');

//________________[ time 12 report]________________
$reportnight = config_get('topic', "reportnight");
// if(true){
if (date("H") == "00" && intval(date("i")) < 15) {
$datefirst = date("Y-m-d", strtotime("-1 day")) . " 00:00:00";
$dateend = date("Y-m-d", strtotime("-1 day")) . " 23:59:59";

// Helper function to execute a prepared statement
function executeQuery($pdo, $sql, $params) {
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    return $stmt;
}

// Fetch count and sum for paid invoices (exclude free/test accounts including single-location tests)
$sqlInvoices = "SELECT COUNT(*) AS count, COALESCE(SUM(price_product), 0) AS total_price, COALESCE(SUM(Volume), 0) AS total_volume 
                FROM invoice 
                WHERE (FROM_UNIXTIME(time_sell) BETWEEN :startDate AND :endDate) 
                AND (status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold')) 
                AND name_product != :testName
                AND name_product NOT LIKE 'تست%'
                AND CAST(price_product AS UNSIGNED) > 0";
$params = [':startDate' => $datefirst, ':endDate' => $dateend, ':testName' => $textbotlang['common']['labels']['testServiceName']];
$stmt = executeQuery($pdo, $sqlInvoices, $params);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
$dayListSell = $result['count'] ?? 0;
$suminvoiceday = $result['total_price'] ?? 0;
$sumvolume = $result['total_volume'] ?? 0;

// Fetch test service count (includes both standard and single-location free tests)
$sqlTestService = "SELECT COUNT(*) AS count 
                  FROM invoice 
                  WHERE (FROM_UNIXTIME(time_sell) BETWEEN :startDate AND :endDate) 
                  AND (status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold', 'disabled')) 
                  AND (name_product = :testName OR name_product LIKE 'تست%' OR CAST(price_product AS UNSIGNED) = 0)";
$stmt = executeQuery($pdo, $sqlTestService, $params);
$dayListSelltest = $stmt->fetchColumn() ?? 0;

// Fetch new users count
$sqlNewUsers = "SELECT COUNT(*) AS count 
                 FROM user 
                 WHERE (FROM_UNIXTIME(register) BETWEEN :startDate AND :endDate)";
$stmt = executeQuery($pdo, $sqlNewUsers, [':startDate' => $datefirst, ':endDate' => $dateend]);
$usernew = $stmt->fetchColumn() ?? 0;

// Fetch extension data
$datefirstextend = date("Y/m/d", strtotime("-1 day")) . " 00:00:00";
$dateendextend = date("Y/m/d", strtotime("-1 day")) . " 23:59:59";

$sqlExtensions = "SELECT COUNT(*) AS count, SUM(price) AS total_price 
                  FROM service_other 
                  WHERE (time BETWEEN :startDate AND :endDate) 
                  AND type = 'extend_user'
                  AND status NOT IN ('unpaid', 'failed')";
$params = [':startDate' => $datefirstextend, ':endDate' => $dateendextend];
$stmt = executeQuery($pdo, $sqlExtensions, $params);
$result = $stmt->fetch(PDO::FETCH_ASSOC);
$countextendday = $result['count'] ?? 0;
$sumcountextend = number_format($result['total_price'] ?? 0);

// Fetch top agents
$sqlTopAgents = "
    SELECT u.id, u.username, 
           (SELECT SUM(i.price_product) 
            FROM invoice i 
            WHERE i.id_user = u.id 
            AND (i.time_sell BETWEEN :startDate1 AND :endDate1) 
            AND i.status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold')) AS total_spent 
    FROM user u 
    WHERE u.agent IN ('n', 'n2') 
    AND EXISTS (SELECT 1 
                FROM invoice i 
                WHERE i.id_user = u.id 
                AND (i.time_sell BETWEEN :startDate2 AND :endDate2) 
                AND i.status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold')) 
    ORDER BY total_spent DESC 
    LIMIT 3";

$params = [
    ':startDate1' => strtotime($datefirstextend),
    ':endDate1' => strtotime($dateendextend),
    ':startDate2' => strtotime($datefirstextend),
    ':endDate2' => strtotime($dateendextend)
];

$stmt = executeQuery($pdo, $sqlTopAgents, $params);
$listagentuser = $stmt->fetchAll(PDO::FETCH_ASSOC);
$textagent = $textbotlang['Admin']['report']['dailyTopAgentsTitle'];
foreach ($listagentuser as $agent) {
    $textagent .= sprintf($textbotlang['Admin']['report']['dailyTopAgentRow'], $agent['id'], $agent['username'], $agent['total_spent']);
}

// Fetch panel reports
$panels = select("marzban_panel", "*", null, null, "fetchAll");
$textpanel = $textbotlang['Admin']['report']['dailyPanelsTitle'];
foreach ($panels as $panel) {
    $sqlPanel = "SELECT COUNT(*) AS orders, COALESCE(SUM(price_product), 0) AS total_price, COALESCE(SUM(Volume), 0) AS total_volume 
                 FROM invoice 
                 WHERE (FROM_UNIXTIME(time_sell) BETWEEN :startDate AND :endDate) 
                 AND (status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold')) 
                 AND Service_location = :location 
                 AND name_product != :testName
                 AND name_product NOT LIKE 'تست%'
                 AND CAST(price_product AS UNSIGNED) > 0";
    $params = [':startDate' => $datefirst, ':endDate' => $dateend, ':location' => $panel['name_panel'], ':testName' => $textbotlang['common']['labels']['testServiceName']];
    $stmt = executeQuery($pdo, $sqlPanel, $params);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    $orders = $result['orders'] ?? 0;
    $total_price = $result['total_price'] ?? 0;
    $total_volume = $result['total_volume'] ?? 0;

    $textpanel .= sprintf($textbotlang['Admin']['report']['dailyPanelRow'], $panel['name_panel'], $orders, $total_price, $total_volume);
}

// Daily report text + P1.6 extended nightly metrics (first-time buyers, refunds, discounts, per-gateway top-ups)
$textreport = sprintf($textbotlang['Admin']['report']['dailyBot'], $countextendday, $sumcountextend, $dayListSell, $suminvoiceday, $dayListSelltest, $sumvolume, $usernew);

try {
    $startTs = strtotime($datefirst);
    $endTs = strtotime($dateend);
    // First-time buyers yesterday
    $ftbStmt = executeQuery($pdo, "
        SELECT COUNT(*) FROM (
            SELECT id_user, MIN(time_sell) AS first_buy
            FROM invoice
            WHERE status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold', 'end_of_volume')
              AND name_product != :testName
            GROUP BY id_user
            HAVING first_buy BETWEEN :sTs AND :eTs
        ) t
    ", [':testName' => $textbotlang['common']['labels']['testServiceName'], ':sTs' => $startTs, ':eTs' => $endTs]);
    $firstTimeBuyers = (int) ($ftbStmt->fetchColumn() ?: 0);

    // Refunds yesterday
    $refStmt = executeQuery($pdo, "
        SELECT COUNT(*) AS cnt, COALESCE(SUM(price_product), 0) AS total
        FROM invoice
        WHERE status = 'removebyuser' AND (FROM_UNIXTIME(time_sell) BETWEEN :sD AND :eD)
    ", [':sD' => $datefirst, ':eD' => $dateend]);
    $refRow = $refStmt->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'total' => 0];

    // Discount codes used yesterday
    $discCount = (int) executeQuery($pdo, "
        SELECT COUNT(*) FROM invoice
        WHERE discount_code IS NOT NULL AND discount_code <> '' AND (FROM_UNIXTIME(time_sell) BETWEEN :sD AND :eD)
    ", [':sD' => $datefirst, ':eD' => $dateend])->fetchColumn();

    // Per-gateway wallet top-ups yesterday
    $gwRows = executeQuery($pdo, "
        SELECT Payment_Method, COUNT(*) AS cnt, COALESCE(SUM(price), 0) AS total
        FROM payment_report
        WHERE payment_Status = 'paid' AND (REPLACE(time, '/', '-') BETWEEN :sD AND :eD)
        GROUP BY Payment_Method
        ORDER BY total DESC
    ", [':sD' => $datefirst, ':eD' => $dateend])->fetchAll(PDO::FETCH_ASSOC);

    $extraReport = "\n\n📊 <b>گزارش تکمیلی مالی دیشب:</b>\n"
        . "🆕 خریداران بار اول: <b>{$firstTimeBuyers}</b> نفر\n"
        . "↩️ مرجوعی/حذف سرویس: <b>" . (int) $refRow['cnt'] . "</b> مورد (<b>" . number_format((int) $refRow['total']) . "</b> تومان)\n"
        . "🎟 تخفیف‌های استفاده‌شده: <b>{$discCount}</b> مورد\n";
    if (!empty($gwRows)) {
        $extraReport .= "💳 <b>شارژ به تفکیک درگاه:</b>\n";
        foreach ($gwRows as $gr) {
            $gwName = htmlspecialchars((string) ($gr['Payment_Method'] ?: 'unknown'), ENT_QUOTES, 'UTF-8');
            $extraReport .= "• {$gwName}: <b>" . (int) $gr['cnt'] . "</b> تراکنش — <b>" . number_format((int) $gr['total']) . "</b> تومان\n";
        }
    }
    $textreport .= $extraReport;
} catch (Throwable $e) {
    error_log('statusday extended metrics error: ' . $e->getMessage());
}

// Send reports to Telegram
if (!empty($setting['Channel_Report'])) {
    $report_data = [
        ['text' => $textagent],
        ['text' => $textreport],
        ['text' => $textpanel]
    ];

    foreach ($report_data as $report) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $reportnight,
            'text' => $report['text'],
            'parse_mode' => "HTML"
        ]);
    }

    // Daily Campaigns & Conversion Engine report -> dedicated campaignreport topic
    if (is_file(__DIR__ . '/../core/ConversionEngine.php')) {
        require_once __DIR__ . '/../core/ConversionEngine.php';
        if (function_exists('conversion_build_daily_campaign_report')) {
            try {
                $campTopic = config_get('topic', 'campaignreport') ?: $reportnight;
                $campReportText = conversion_build_daily_campaign_report($pdo, 86400);
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $campTopic,
                    'text' => $campReportText,
                    'parse_mode' => "HTML",
                ]);
            } catch (Throwable $e) {
                error_log('statusday campaignreport error: ' . $e->getMessage());
            }
        }
    }
}
}