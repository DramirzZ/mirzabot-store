<?php

date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', 'error_log');
ini_set('memory_limit', '512M');
require_once 'config.php';
require_once 'botapi.php';
require_once 'jdf.php';
require_once 'function.php';
mirzaEnsureInstallerRemoved();
#-----------telegram_ip_ranges & webhook secret (fail fast before heavy loads)------------#
if (!checktelegramip()) {
    http_response_code(403);
    die("Unauthorized access");
}
$webhookSecret = ensureWebhookSecret();
if (!$webhookSecret['created'] && $webhookSecret['secret'] !== '' && !webhookSecretMatches($webhookSecret['secret'])) {
    http_response_code(403);
    die("Unauthorized access");
}
#-----------end telegram_ip_ranges------------#
require_once 'keyboard.php';
require_once 'vendor/autoload.php';
require_once 'panels.php';
$textbotlang = languagechange();
$text = restoreCustomEmojiLabel($text);
if ($is_bot)
    return;
$admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
if (!is_array($admin_ids)) {
    $admin_ids = [];
}
if (version_compare(PHP_VERSION, MIN_PHP_VERSION, '<')) {
    if ($callback_query_id)
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id]);
    if (intval($from_id) != 0 && $Chat_type == "private")
        sendmessage($from_id, sprintf($textbotlang['phpVersion'][in_array($from_id, $admin_ids) ? 'admin' : 'user'], PHP_VERSION, MIN_PHP_VERSION), null, 'html');
    return;
}
if (isset($update['chat_member'])) {
    $status = $update['chat_member']['new_chat_member']['status'];
    $from_id = $update['chat_member']['new_chat_member']['user']['id'];
    $user = select("user", "id", $from_id);
    $keyboard_channel_left = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['rejoin'], 'url' => "https://t.me/{$update['chat_member']['chat']['username']}"],
            ],
        ]
    ]);
    if (in_array($status, ['left', 'kicked', 'restricted'])) {
        sendmessage($from_id, $textbotlang['users']['channel']['left_channel'], $keyboard_channel_left, 'html');
        return;
    }
}
if (!in_array($Chat_type, ["private", "supergroup"]))
    return;
if (isset($chat_member))
    return;
$first_name = sanitizeUserName($first_name);
$setting = config_all('setting');
$ManagePanel = new ManagePanel();
$keyboard_check = json_decode($setting['keyboardmain'], true);
if (is_array($keyboard_check) && preg_match('/[\x{600}-\x{6FF}\x{FB50}-\x{FDFF}]/u', $keyboard_check['keyboard'][0][0]['text'])) {
    $keyboardmain = '{"keyboard":[[{"text":"text_sell","style":"success"},{"text":"text_Purchased_services","style":"primary"}],[{"text":"text_extend"},{"text":"text_usertest"}],[{"text":"accountwallet"},{"text":"text_support"}]]}';
    config_set('setting', "keyboardmain", $keyboardmain);
}

if (intval($from_id) == 0)
    return;
$lockWait = isset($update['pre_checkout_query']) || isset($update['message']['successful_payment']) ? 10 : 0;
$userLock = $pdo->prepare("SELECT GET_LOCK(?, $lockWait)");
$userLock->execute(["mirza_user_" . $from_id]);
if ((int) $userLock->fetchColumn() !== 1) {
    if ($callback_query_id) {
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id]);
    }
    return;
}
if (isset($update['pre_checkout_query'])) {
    $userid = $update['pre_checkout_query']['from']['id'];
    $id_order = $update['pre_checkout_query']['invoice_payload'];
    $Payment_report = select("payment_report", "*", "id_order", $id_order, "select");
    if ($Payment_report == false || $Payment_report['payment_Status'] != "Unpaid" || (string) $Payment_report['id_user'] !== (string) $userid) {
        telegram('answerPreCheckoutQuery', [
            'pre_checkout_query_id' => $update['pre_checkout_query']['id'],
            'ok' => false,
            'error_message' => "Invoice expired",
        ]);
        return;
    }
    telegram('answerPreCheckoutQuery', [
        'pre_checkout_query_id' => $update['pre_checkout_query']['id'],
        'ok' => true,
    ]);
    update("payment_report", "dec_not_confirmed", json_encode($update['pre_checkout_query']), "id_order", $Payment_report['id_order']);
    return;
}
if (isset($update['message']['successful_payment'])) {
    $id_order = $update['message']['successful_payment']['invoice_payload'];
    $Payment_report = select("payment_report", "*", "id_order", $id_order, "select");
    if ($Payment_report == false) {
        return;
    }
    if (!claimPaymentPaid($Payment_report['id_order'])) {
        return;
    }
    update("payment_report", "dec_not_confirmed", $Payment_report['dec_not_confirmed'] . json_encode($update['message']['successful_payment']), "id_order", $Payment_report['id_order']);
    DirectPayment($Payment_report['id_order']);
    $pricecashback = config_get('pay', "chashbackstar");
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    if ($pricecashback != "0") {
        $result = ($Payment_report['price'] * $pricecashback) / 100;
        $Balance_confrim = intval($Balance_id['Balance']) + $result;
        addBalance($Balance_id['id'], $result);
        $text_report = sprintf($textbotlang['users']['Discount']['gift-deposit'], $result);
        sendmessage($Balance_id['id'], $text_report, null, 'HTML');
    }
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => config_get('topic', "paymentreport"),
            'text' => sprintf($textbotlang['Admin']['reportgroup']['newPaymentStar'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price'], $update['message']['successful_payment']['total_amount']),
            'parse_mode' => "HTML"
        ]);
    }
    return;
}
#-------------Variable----------#
require_once __DIR__ . '/core/MaintenanceGuard.php';
$otherreport = config_get('topic', "otherreport");
$isNewUser = !rowExists("user", "id", $from_id);
if ($isNewUser && bot_newuser_closed_blocked($setting, false, in_array($from_id, $admin_ids))) {
    sendmessage($from_id, bot_newuser_closed_message($setting), null, 'HTML');
    return;
}
if ($setting['statusnewuser'] == "onnewuser" && $isNewUser) {
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id],
            ],
        ]
    ]);
    $newuser = sprintf($textbotlang['Admin']['reportgroup']['newUser'], $first_name, $username, "<a href = \"tg://user?id=$from_id\">$from_id</a>");
    if (strlen($setting['Channel_Report']) > 0) {
        $newUserTopic = config_get('topic', 'newuserreport') ?: $otherreport;
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $newUserTopic,
            'text' => $newuser,
            'reply_markup' => $Response,
            'parse_mode' => "HTML"
        ]);
    }
}
$date = time();
if ($from_id != 0) {
    if ($setting['verifystart'] != "onverify") {
        $valueverify = 1;
    } else {
        $valueverify = 0;
    }
    $randomString = bin2hex(random_bytes(6));
    $welcomeGift = max(0, (int) ($setting['initial_join_gift'] ?? 0));
    $initBalance = (string) $welcomeGift;
    $stmt = $pdo->prepare("INSERT IGNORE INTO user (id , step,limit_usertest,User_Status,number,Balance,pagenumber,username,agent,message_count,last_message_time,affiliates,affiliatescount,cardpayment,number_username,namecustom,register,verify,codeInvitation,pricediscount,maxbuyagent,joinchannel,score,status_cron) VALUES (:from_id, 'none',:limit_usertest_all,'Active','none',:init_balance,'1',:username,'f','0','0','0','0',:showcard,'100','none',:date,:verifycode,:codeInvitation,'0','0','0','0','1')");
    $stmt->bindParam(':from_id', $from_id);
    $stmt->bindParam(':limit_usertest_all', $setting['limit_usertest_all']);
    $stmt->bindParam(':init_balance', $initBalance);
    $stmt->bindParam(':username', $username);
    $stmt->bindParam(':showcard', $setting['showcard']);
    $stmt->bindParam(':date', $date);
    $stmt->bindParam(':verifycode', $valueverify);
    $stmt->bindParam(':codeInvitation', $randomString);
    $stmt->execute();
    if ($stmt->rowCount() > 0) {
        clearSelectCache('user');
        if ($welcomeGift > 0) {
            $giftFmt = number_format($welcomeGift);
            $tgLangCode = strtolower(substr((string) ($update['message']['from']['language_code'] ?? $update['callback_query']['from']['language_code'] ?? ($setting['lang'] ?? 'fa')), 0, 2));
            $welcomeGiftMsg = match ($tgLangCode) {
                'en' => "🎁 <b>Welcome Gift!</b>\n\nWelcome to the bot 🎉\n<b>{$giftFmt}</b> welcome credit has been added to your wallet.",
                'ar' => "🎁 <b>هدية الترحيب!</b>\n\nأهلاً بك في البوت 🎉\nتمت إضافة رصيد ترحيبي بقيمة <b>{$giftFmt}</b> إلى محفظتك.",
                'ru' => "🎁 <b>Приветственный бонус!</b>\n\nДобро пожаловать 🎉\nНа ваш баланс зачислено <b>{$giftFmt}</b> в качестве подарка.",
                'zh' => "🎁 <b>新用户见面礼！</b>\n\n欢迎加入 🎉\n已为您钱包充入 <b>{$giftFmt}</b> 欢迎赠送余额。",
                default => "🎁 <b>هدیه عضویت!</b>\n\nبه ربات خوش آمدید 🎉\nمبلغ <b>{$giftFmt} تومان</b> هدیه عضویت به کیف پول شما واریز شد.",
            };
            sendmessage($from_id, $welcomeGiftMsg, null, 'HTML');
        }
    }
}
$user = select("user", "*", "id", $from_id, "select");
if ($user == false) {
    $user = array();
    $user = array(
        'step' => '',
        'Processing_value' => '',
        'User_Status' => '',
        'agent' => '',
        'username' => '',
        'limit_usertest' => '',
        'message_count' => '',
        'affiliates' => '',
        'last_message_time' => '',
        'cardpayment' => '',
        'roll_Status' => '',
        'number_username' => '',
        'number' => '',
        'register' => '',
        'codeInvitation' => '',
        'pricediscount' => '',
        'joinchannel' => '',
        'score' => "",
        'limitchangeloc' => ''
    );
}
$channels_id = select("channels", "link", null, null, "FETCH_COLUMN");
$statusnote = false;
foreach (config_all('topic') as $report => $idreport) {
    if ($report == "reportnight")
        $reportnight = $idreport;
    if ($report == 'reporttest')
        $reporttest = $idreport;
    if ($report == 'errorreport')
        $errorreport = $idreport;
    if ($report == 'porsantreport')
        $porsantreport = $idreport;
    if ($report == 'backupfile')
        $reportbackup = $idreport;
    if ($report == 'buyreport')
        $buyreport = $idreport;
    if ($report == 'otherservice')
        $otherservice = $idreport;
    if ($report == 'paymentreport')
        $paymentreports = $idreport;

}
if ($setting['statusnamecustom'] == 'onnamecustom')
    $statusnote = true;
if ($setting['statusnoteforf'] == "0" && $user['agent'] == "f")
    $statusnote = false;
if ($user['username'] == "none" || $user['username'] == null || $user['username'] != $username) {
    update("user", "username", $username, "id", $from_id);
}
$lang_array = ['fa', 'en', 'ru', 'zh', 'ar'];
$userNeedsLangPick = !in_array((string) ($user['lang'] ?? ''), $lang_array, true);
if ($userNeedsLangPick) {
    update("user", "lang", 'fa', "id", $from_id);
    $user['lang'] = 'fa';
}
if ($user['register'] == "none") {
    update("user", "register", time(), "id", $from_id);
}
if (!in_array($user['agent'], ["n", "n2", "f"]))
    update("user", "agent", "f", "id", $from_id);
#-----------User_Status------------#
if ($user['User_Status'] == "block" && !in_array($from_id, $admin_ids)) {
    $textblock = sprintf($textbotlang['users']['block']['descriptions'], $user['description_blocking']);
    sendmessage($from_id, $textblock, null, 'html');
    return;
}
if (bot_feature_enabled('feature_digital_store', true)) {
    require_once __DIR__ . '/shop/bot_handler.php';
    if (shopHandleUserUpdate($pdo, $user, (string) $from_id, (string) $text, (string) $datain, $message_id, $keyboard)) {
        $pdo = null;
        return;
    }
}
$sessionTimeoutMin = max(0, intval($setting['session_timeout_min'] ?? 0));
$lastActive = intval($user['last_message_time']);
if (
    $sessionTimeoutMin > 0
    && $lastActive > 0
    && !in_array($user['step'], ['none', 'home', '', null, 'cart_to_cart_user', 'getresidcurrency', 'get_step_payment', 'get_step_payment_service', 'get_step_payment_buy', 'gettextticket', 'getextsupport', 'getmessageAsuser'], true)
    && !in_array($from_id, $admin_ids)
    && (time() - $lastActive) > $sessionTimeoutMin * 60
    && !in_array($text, ['/start', 'start'], true)
    && $datain != 'start'
    && strpos((string) $text, '/start ') === false
) {
    update("user", "Processing_value", "0", "id", $from_id);
    update("user", "Processing_value_one", "0", "id", $from_id);
    update("user", "Processing_value_tow", "0", "id", $from_id);
    update("user", "Processing_value_four", "0", "id", $from_id);
    step('home', $from_id);
    $pdo->prepare("UPDATE user SET last_message_time = ?, message_count = '1' WHERE id = ?")->execute([time(), $from_id]);
    clearSelectCache('user');
    sendmessage($from_id, $textbotlang['users']['sessionExpired'], $keyboard, 'html');
    return;
}
#---------anti spam--------------#
$timebot = time();
$TimeLastMessage = $timebot - intval($user['last_message_time']);
if (floor($TimeLastMessage / 60) >= 1) {
    $stmt = $pdo->prepare("UPDATE user SET last_message_time = ?, message_count = '1' WHERE id = ?");
    $stmt->execute([$timebot, $from_id]);
    clearSelectCache('user');
} else {
    if (!in_array($from_id, $admin_ids)) {
        $addmessage = intval($user['message_count']) + 1;
        update("user", "message_count", $addmessage, "id", $from_id);
        if (intval($addmessage) >= 35) {
            $User_Status = "block";
            $textblok = sprintf($textbotlang['users']['spam']['spamedReport'], $from_id);
            $Response = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id],
                    ],
                ]
            ]);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherservice,
                    'text' => $textblok,
                    'parse_mode' => "HTML",
                    'reply_markup' => $Response
                ]);
            }
            update("user", "User_Status", $User_Status, "id", $from_id);
            update("user", "description_blocking", $textbotlang['users']['spam']['spamed'], "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['spam']['spamedMessage'], null, 'html');
            return;
        }
    }
}


if (is_file(__DIR__ . '/core/PromoCampaign.php')) {
    require_once __DIR__ . '/core/PromoCampaign.php';
    promo_sync_user_discount($pdo, $user);
}

if (strpos($text, "/start ") !== false && $user['step'] != "gettextSystemMessage") {
    $affiliatesid = trim((string) (explode(" ", $text)[1] ?? ''));
    if (str_starts_with($affiliatesid, 'promo_') && is_file(__DIR__ . '/core/PromoCampaign.php')) {
        require_once __DIR__ . '/core/PromoCampaign.php';
        $pCode = substr($affiliatesid, 6);
        $res = promo_claim_campaign($pdo, $user, $pCode);
        if (!empty($res['ok'])) {
            $cTitle = htmlspecialchars((string) ($res['campaign']['title'] ?? 'کمپین ویژه'), ENT_QUOTES, 'UTF-8');
            $pct = (int) $res['discount'];
            $pKb = json_encode([
                'inline_keyboard' => [
                    [['text' => "🛍 خرید سرویس با {$pct}٪ تخفیف", 'callback_data' => 'buy', 'style' => 'success']],
                    [['text' => '🎁 دریافت اکانت تست رایگان', 'callback_data' => 'usertestbtn', 'style' => 'primary']],
                ],
            ], JSON_UNESCAPED_UNICODE);
            sendmessage(
                $from_id,
                "🎉 <b>{$cTitle}</b>\n\n✅ <b>{$pct}٪ تخفیف ویژه</b> به‌صورت خودکار روی حساب شما فعال شد!\n\nهم‌اکنون تمام پلن‌های خرید، تمدید و حجم دلخواه برای شما با <b>{$pct}٪ تخفیف</b> محاسبه می‌شوند 👇",
                $pKb,
                'HTML'
            );
            step('home', $from_id);
            return;
        } else {
            $errPromo = ($res['reason'] ?? '') === 'expired'
                ? "⏳ مهلت این کمپین تخفیف به پایان رسیده است."
                : "⚠️ این کمپین تخفیف فعال نیست.";
            sendmessage($from_id, $errPromo, $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
    }
    if (str_starts_with($affiliatesid, 'gb_') && bot_feature_enabled('feature_group_buy', true) && is_file(__DIR__ . '/core/GrowthService.php')) {
        require_once __DIR__ . '/core/GrowthService.php';
        require_once __DIR__ . '/core/DelightI18n.php';
        $uLangGb = (string) ($user['lang'] ?? 'fa');
        $gbToken = strtoupper(substr($affiliatesid, 3));
        $jRes = growth_join_group_buy($pdo, $gbToken, (string) $from_id);
        if (!empty($jRes['ok'])) {
            $gb = $jRes['group_buy'];
            $pctGb = (int) ($gb['discount_pct'] ?? 10);
            $ttlGb = max(1, (int) config_get('setting', 'group_buy_ttl_hours', '24'));
            $gbKb = json_encode(['inline_keyboard' => [
                [['text' => delight_t('gb_buy_btn', $uLangGb, ['pct' => $pctGb]), 'callback_data' => 'buy', 'style' => 'success']],
            ]], JSON_UNESCAPED_UNICODE);
            sendmessage($from_id, delight_t('gb_joined', $uLangGb, ['pct' => $pctGb, 'ttl' => $ttlGb]), $gbKb, 'HTML');
            step('home', $from_id);
            return;
        }
        $gbErrKey = match ($jRes['error'] ?? '') {
            'expired'           => 'gb_err_expired',
            'already_completed' => 'gb_err_done',
            'self_join'         => 'gb_err_self',
            default             => 'gb_err_invalid',
        };
        sendmessage($from_id, delight_t($gbErrKey, $uLangGb), $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if (str_starts_with($affiliatesid, 'admuser_') && in_array($from_id, $admin_ids)) {
        $admTargetUid = preg_replace('/\D/', '', substr($affiliatesid, 8));
        if ($admTargetUid !== '') {
            $datain = 'manageuser_' . $admTargetUid;
            $text = '';
        }
    }
    if (str_starts_with($affiliatesid, 'cmp_')) {
        require_once __DIR__ . '/core/GrowthService.php';
        growth_attribute_user($pdo, (string) $from_id, substr($affiliatesid, 4));
        sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if (str_starts_with($affiliatesid, 'gift_') && bot_feature_enabled('feature_gift_sub', true)) {
        $giftCode = strtoupper(substr($affiliatesid, 5));
        sendmessage($from_id, bot_t('gift_detected', $user['lang'] ?? 'fa', ['code' => htmlspecialchars($giftCode, ENT_QUOTES, 'UTF-8')]), $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if (!in_array($affiliatesid, ['start', "usertest", "test", "/start", "buy", "help"])) {
        if (!check_active_btn($setting['keyboardmain'], "text_affiliates")) {
            sendmessage($from_id, $textbotlang['users']['affiliates']['offaffiliates'], $keyboard, 'HTML');
            return;
        }
        if (is_numeric($affiliatesid) && rowExists("user", "id", $affiliatesid)) {
            if ($affiliatesid == $from_id) {
                sendmessage($from_id, $textbotlang['users']['affiliates']['invalidaffiliates'], null, 'html');
                return;
            }
            $user = select("user", "*", "id", $from_id, "select");
            $previousOrders = $pdo->prepare("SELECT (SELECT COUNT(*) FROM invoice WHERE id_user = ? AND name_product != ? AND Status NOT IN ('unpaid', 'Unsuccessful')) + (SELECT COUNT(*) FROM payment_report WHERE id_user = ? AND payment_Status = 'paid')");
            $previousOrders->execute([$from_id, $textbotlang['common']['labels']['testServiceName'], $from_id]);
            if (intval($user['affiliates']) != 0 || intval($previousOrders->fetchColumn()) != 0) {
                sendmessage($from_id, $textbotlang['users']['affiliates']['affiliateedago'], null, 'html');
                return;
            }
            isValidInvitationCode($setting, $from_id, $user['verify']);
            update("user", "affiliates", $affiliatesid, "id", $from_id);
            $useraffiliates = select("user", "*", 'id', $affiliatesid, "select");
            sendmessage($from_id, sprintf($textbotlang['users']['affiliates']['welcomeInvited'], $useraffiliates['username']), $keyboard, 'html');
            sendmessage($affiliatesid, sprintf($textbotlang['users']['affiliates']['newReferralJoined'], $username), $keyboard, 'html');
            $addcountaffiliates = intval($useraffiliates['affiliatescount']) + 1;
            update("user", "affiliatescount", $addcountaffiliates, "id", $affiliatesid);
            $stmt = $pdo->prepare("INSERT IGNORE INTO reagent_report (user_id, get_gift,time,reagent) VALUES (?, ?,?, ?)");
            $dateacc = date('Y/m/d H:i:s');
            $type_gift = false;
            $stmt->execute([$from_id, $type_gift, $dateacc, $affiliatesid]);
        } else {
            sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, 'html');
            update("user", "Processing_value", "0", "id", $from_id);
            update("user", "Processing_value_one", "0", "id", $from_id);
            update("user", "Processing_value_tow", "0", "id", $from_id);
            update("user", "Processing_value_four", "0", "id", $from_id);
            step('home', $from_id);
        }
        return;
    } else {
        $text = ($affiliatesid === 'test') ? 'usertest' : $affiliatesid;
    }
}
if (intval($user['verify']) == 0 && !in_array($from_id, $admin_ids) && $setting['verifystart'] == "onverify") {
    $textverify = sprintf($textbotlang['users']['account']['notVerifiedNotice'], $setting['id_support']);
    sendmessage($from_id, $textverify, null, 'html');
    return;
}
;

if (in_array($from_id, $admin_ids) && preg_match('/^auto_(info|close|sms|svc|usr|pay)_/', (string) $datain)) {
    require_once 'admin.php';
    return;
}

if (is_file(__DIR__ . '/core/ServiceConverter.php') && (str_starts_with((string) $datain, 'conv_') || ($user['step'] ?? '') === 'conv_custom_days')) {
    require_once __DIR__ . '/core/ServiceConverter.php';
    if (service_converter_handle($pdo, $ManagePanel, $user, $setting, (string) $from_id, (string) $text, (string) $datain, (int) $message_id)) {
        return;
    }
}

#-----------Bot_Status (BEFORE roll_Status & joinchannel)------------#
if (bot_is_maintenance_blocked($setting, in_array($from_id, $admin_ids))) {
    $maint = bot_maintenance_notice($setting, $textbotlang);
    sendmessage($from_id, $maint['text'], $maint['keyboard'], 'html');
    return;
}

#-----------Language selection BEFORE roll_Status & joinchannel------------#
if ($text == "/start") {
    update("user", "Processing_value", "0", "id", $from_id);
    update("user", "Processing_value_one", "0", "id", $from_id);
    update("user", "Processing_value_tow", "0", "id", $from_id);
    update("user", "Processing_value_four", "0", "id", $from_id);
    step('home', $from_id);
    $startLangKb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '🇮🇷 فارسی', 'callback_data' => 'setlang:fa', 'style' => 'success'],
                ['text' => '🇬🇧 English', 'callback_data' => 'setlang:en', 'style' => 'success'],
            ],
            [
                ['text' => '🇸🇦 العربية', 'callback_data' => 'setlang:ar', 'style' => 'primary'],
                ['text' => '🇷🇺 Русский', 'callback_data' => 'setlang:ru', 'style' => 'primary'],
            ],
            [
                ['text' => '🇨🇳 中文', 'callback_data' => 'setlang:zh', 'style' => 'primary'],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);
    sendmessage($from_id, bot_t('lang_pick_welcome', (string) ($user['lang'] ?? 'fa')), $startLangKb, 'HTML');
    return;
}
if (preg_match('/^setlang:([a-z]{2})$/', (string) $datain, $dataget)) {
    $lang = $dataget[1];
    if (!in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true)) {
        $lang = 'fa';
    }
    update("user", "lang", $lang, "id", $from_id);
    clearSelectCache('user');
    $user['lang'] = $lang;
    $users['lang'] = $lang;
    $GLOBALS['user']['lang'] = $lang;
    $GLOBALS['users']['lang'] = $lang;
    $textbotlang = languagechange(null, $lang);
    $keyboard = buildMainMenuKeyboard($setting, $textbotlang, $user, (int) ($admin_idss ?? 0));
    if (!empty($callback_query_id)) {
        telegram('answerCallbackQuery', [
            'callback_query_id' => $callback_query_id,
            'text' => strip_tags((string) ($textbotlang['language']['setSuccess'] ?? '✅ Language updated')),
            'show_alert' => false,
        ]);
    }
    step('home', $from_id);
    if (($setting['roll_Status'] ?? '') == "rolleon" && intval($user['roll_Status'] ?? 0) == 0 && !in_array($from_id, $admin_ids)) {
        $acceptLabel = $textbotlang['keyboard']['acceptRules'] ?? '✅ Accept Rules';
        if (($setting['inlinebtnmain'] ?? '') == "oninline") {
            $rulesKb = json_encode([
                'inline_keyboard' => [
                    [['text' => $acceptLabel, 'callback_data' => 'acceptrule', 'style' => 'success']],
                ],
            ], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, $textbotlang['language']['setSuccess'] . "\n\n" . $textbotlang['textbot']['rules'], $rulesKb);
        } else {
            deletemessage($from_id, $message_id);
            $rulesKb = json_encode([
                'keyboard' => [[['text' => $acceptLabel]]],
                'resize_keyboard' => true,
            ], JSON_UNESCAPED_UNICODE);
            sendmessage($from_id, $textbotlang['language']['setSuccess'] . "\n\n" . $textbotlang['textbot']['rules'], $rulesKb, 'HTML');
        }
        return;
    }
    if (($setting['inlinebtnmain'] ?? '') == "oninline") {
        Editmessagetext($from_id, $message_id, $textbotlang['language']['setSuccess'] . "\n\n" . $textbotlang['users']['text_start'], $keyboard);
    } else {
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['language']['setSuccess'] . "\n\n" . $textbotlang['users']['text_start'], $keyboard, 'HTML');
    }
    return;
}

#-----------roll------------#
if ($setting['roll_Status'] == "rolleon" && $user['roll_Status'] == 0 && ($text != $textbotlang['keyboard']['acceptRulesButton'] and $datain != "acceptrule") && !in_array($from_id, $admin_ids)) {
    sendmessage($from_id, $textbotlang['textbot']['rules'], $confrimrolls, 'html');
    return;
}
if ($text == $textbotlang['keyboard']['acceptRules'] or $datain == "acceptrule") {
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['Rules'], $keyboard, 'html');
    $confrim = true;
    update("user", "roll_Status", $confrim, "id", $from_id);
    return;
}

#-----------/start------------#
if ($user['joinchannel'] != "active") {
    if (count($channels_id) != 0) {
        $channels = channel($channels_id);
        if ($datain == "confirmchannel") {
            if (count($channels) == 0) {
                deletemessage($from_id, $message_id);
                sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, 'html');
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'text' => $textbotlang['users']['channel']['confirmed'],
                    'show_alert' => false,
                    'cache_time' => 5,
                ]);
                return;
            }
            $keyboardchannel = [
                'inline_keyboard' => [],
            ];
            foreach ($channels as $channel) {
                $channelremark = select("channels", "*", 'link', $channel, "select");
                if ($channelremark['remark'] == null)
                    continue;
                if ($channelremark['linkjoin'] == null)
                    continue;
                $keyboardchannel['inline_keyboard'][] = [
                    [
                        'text' => "{$channelremark['remark']}",
                        'url' => $channelremark['linkjoin']
                    ],
                ];
            }
            $keyboardchannel['inline_keyboard'][] = [['text' => $textbotlang['users']['channel']['confirmjoin'], 'callback_data' => "confirmchannel"]];
            $keyboardchannel = json_encode($keyboardchannel);
            Editmessagetext($from_id, $message_id, $textbotlang['textbot']['channel'], $keyboardchannel);
            telegram('answerCallbackQuery', [
                'callback_query_id' => $callback_query_id,
                'text' => $textbotlang['users']['channel']['notconfirmed'],
                'show_alert' => true,
                'cache_time' => 5,
            ]);
            $partsaffiliates = explode("_", $user['Processing_value_four']);
            if ($partsaffiliates[0] == "affiliates") {
                $affiliatesid = $partsaffiliates[1];
                if (!rowExists("user", "id", $affiliatesid)) {
                    sendmessage($from_id, $textbotlang['users']['affiliates']['affiliatesidyou'], null, 'html');
                    return;
                }
                if ($affiliatesid == $from_id) {
                    sendmessage($from_id, $textbotlang['users']['affiliates']['invalidaffiliates'], null, 'html');
                    return;
                }
                $marzbanDiscountaffiliates = select("affiliates", "*", null, null, "select");
                $useraffiliates = select("user", "*", 'id', $affiliatesid, "select");
                if ($marzbanDiscountaffiliates['Discount'] == "onDiscountaffiliates") {
                    $marzbanDiscountaffiliates = select("affiliates", "*", null, null, "select");
                    $Balance_add_user = $useraffiliates['Balance'] + $marzbanDiscountaffiliates['price_Discount'];
                    addBalance($affiliatesid, $marzbanDiscountaffiliates['price_Discount']);
                    $addbalancediscount = number_format($marzbanDiscountaffiliates['price_Discount'], 0);
                    sendmessage($affiliatesid, strtr($textbotlang['users']['affiliates']['balanceGift'], ['{addbalancediscount}' => $addbalancediscount, '{from_id}' => $from_id]), null, 'html');
                }
                sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, 'html');
                $addcountaffiliates = intval($useraffiliates['affiliatescount']) + 1;
                update("user", "affiliates", $affiliatesid, "id", $from_id);
                update("user", "Processing_value_four", "none", "id", $from_id);
                update("user", "affiliatescount", $addcountaffiliates, "id", $affiliatesid);
            }
            return;
        }
        if (count($channels) != 0 && !in_array($from_id, $admin_ids)) {
            $keyboardchannel = [
                'inline_keyboard' => [],
            ];
            foreach ($channels as $channel) {
                $channelremark = select("channels", "*", 'link', $channel, "select");
                if ($channelremark['remark'] == null)
                    continue;
                if ($channelremark['linkjoin'] == null)
                    continue;
                $keyboardchannel['inline_keyboard'][] = [
                    [
                        'text' => "{$channelremark['remark']}",
                        'url' => $channelremark['linkjoin']
                    ],
                ];
            }
            $keyboardchannel['inline_keyboard'][] = [['text' => $textbotlang['users']['channel']['confirmjoin'], 'callback_data' => "confirmchannel"]];
            $keyboardchannel = json_encode($keyboardchannel);
            sendmessage($from_id, $textbotlang['textbot']['channel'], $keyboardchannel, 'html');
            return;
        }
    }
}
$conciergeProdRow = null;
if (preg_match('/^concierge_buy_(\d+)$/', (string) $datain, $cbm)) {
    $cProdStmt = $pdo->prepare("SELECT code_product, Location FROM product WHERE id = ? LIMIT 1");
    $cProdStmt->execute([(int) $cbm[1]]);
    $conciergeProdRow = $cProdStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} elseif (preg_match('/^product_([A-Za-z0-9_\-]+)$/', (string) $datain, $cbm)) {
    // Graceful fallback for older Concierge messages that used product_{code_product}
    $invCheck = $pdo->prepare("SELECT 1 FROM invoice WHERE (id_invoice = ? OR username = ?) AND id_user = ? LIMIT 1");
    $invCheck->execute([$cbm[1], $cbm[1], (string) $from_id]);
    if (!$invCheck->fetchColumn()) {
        $cProdStmt = $pdo->prepare("SELECT code_product, Location FROM product WHERE code_product = ? LIMIT 1");
        $cProdStmt->execute([$cbm[1]]);
        $conciergeProdRow = $cProdStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
if ($conciergeProdRow) {
    $cLoc = trim((string) ($conciergeProdRow['Location'] ?? ''));
    if ($cLoc === '' || $cLoc === '/all') {
        $cLoc = (string) ($pdo->query("SELECT name_panel FROM marzban_panel WHERE status = 'active' ORDER BY display_order ASC, id ASC LIMIT 1")->fetchColumn() ?: '');
    }
    if ($cLoc !== '') {
        savedata('clear', 'name_panel', $cLoc);
        $user['Processing_value'] = json_encode(['name_panel' => $cLoc], JSON_UNESCAPED_UNICODE);
    }
    $cPanelCfg = $cLoc !== '' ? select("marzban_panel", "*", "name_panel", $cLoc, "select") : false;
    $cPrefix = ($cPanelCfg && in_array(usernameMethodKey($cPanelCfg['MethodUsername'] ?? ''), ['customUsername', 'customUsernameRandom'], true))
        ? 'prodcutservices_'
        : 'prodcutservice_';
    $user['step'] = 'home';
    $datain = $cPrefix . (string) $conciergeProdRow['code_product'];
}
if ($datain == "start" || $text == "start") {
    update("user", "Processing_value", "0", "id", $from_id);
    update("user", "Processing_value_one", "0", "id", $from_id);
    update("user", "Processing_value_tow", "0", "id", $from_id);
    update("user", "Processing_value_four", "0", "id", $from_id);
    step('home', $from_id);
    sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, "html");
    return;
} elseif ($text == "/paysupport") {
    require_once __DIR__ . '/core/BillingService.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    sendmessage($from_id, billing_paysupport_text($uLang), null, 'HTML');
    return;
} elseif ($text == "/merge" && bot_feature_enabled('feature_account_merge', true)) {
    require_once __DIR__ . '/core/RetentionService.php';
    $otp = retention_create_merge_otp($pdo, (string) $from_id, 900);
    sendmessage($from_id, bot_t('merge_otp', $user['lang'] ?? 'fa', ['code' => $otp['code']]), null, 'HTML');
    return;
} elseif (preg_match('/^\/merge\s+([A-Za-z0-9]{6,16})$/', (string) $text, $mm) && bot_feature_enabled('feature_account_merge', true)) {
    require_once __DIR__ . '/core/RetentionService.php';
    $mRes = retention_redeem_merge_otp($pdo, $mm[1], (string) $from_id);
    if (!empty($mRes['ok'])) {
        sendmessage($from_id, bot_t('merge_ok', $user['lang'] ?? 'fa', [
            'balance' => number_format((int) $mRes['balance']),
            'invoices' => (int) $mRes['invoices'],
            'orders' => (int) $mRes['orders'],
        ]), null, 'HTML');
    } else {
        sendmessage($from_id, bot_t('merge_bad', $user['lang'] ?? 'fa'), null, 'HTML');
    }
    return;
} elseif (preg_match('/^toggle_autorenew_([A-Za-z0-9_\-]+)$/', (string) $datain, $arm) && bot_feature_enabled('auto_renew_enabled', true)) {
    require_once __DIR__ . '/core/RetentionService.php';
    $invRow = select('invoice', '*', 'id_invoice', $arm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $nextState = empty($invRow['auto_renew']);
        retention_toggle_auto_renew($pdo, $arm[1], (string) $from_id, $nextState);
        $stateTxt = bot_t($nextState ? 'autorenew_on' : 'autorenew_off', $user['lang'] ?? 'fa');
        sendmessage($from_id, $stateTxt, null, 'HTML');
    }
    return;
} elseif (preg_match('/^gw_waitlist_([a-zA-Z0-9_\-]+)$/', (string) $datain, $gwm)) {
    require_once __DIR__ . '/core/BillingService.php';
    billing_join_gateway_waitlist($pdo, (string) $from_id, $gwm[1]);
    sendmessage($from_id, bot_t('gw_waitlist_ok', $user['lang'] ?? 'fa'), null, 'HTML');
    return;
} elseif (preg_match('/^\/apply_reseller\s+(.+)$/su', (string) $text, $arm)) {
    $desc = trim($arm[1]);
    $pdo->prepare("INSERT INTO requestagent (username, time, Description, status, type, price) VALUES (?, ?, ?, 'pending', 'reseller', '0')")
        ->execute([(string) $from_id, (string) time(), mb_substr($desc, 0, 500)]);
    sendmessage($from_id, bot_t('reseller_ok', $user['lang'] ?? 'fa'), null, 'HTML');
    return;
} elseif (($text === '/concierge' || $datain === 'concierge_start') && bot_feature_enabled('feature_concierge', true)) {
    require_once __DIR__ . '/core/ShopConcierge.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    $pl = concierge_step_payload(1, '', '', $uLang);
    sendmessage($from_id, $pl['text'], $pl['keyboard'], 'HTML');
    return;
} elseif (preg_match('/^concierge_q1_([123])$/', (string) $datain, $cm) && bot_feature_enabled('feature_concierge', true)) {
    require_once __DIR__ . '/core/ShopConcierge.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    $pl = concierge_step_payload(2, $cm[1], '', $uLang);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^concierge_q2_([123])_(light|daily|heavy)$/', (string) $datain, $cm) && bot_feature_enabled('feature_concierge', true)) {
    require_once __DIR__ . '/core/ShopConcierge.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    $pl = concierge_step_payload(3, $cm[1], $cm[2], $uLang);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^concierge_q3_([123])_(light|daily|heavy)_(low|mid|high)$/', (string) $datain, $cm) && bot_feature_enabled('feature_concierge', true)) {
    require_once __DIR__ . '/core/ShopConcierge.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    $tx = concierge_texts($uLang);
    $recs = concierge_recommend($pdo, $cm[1], $cm[2], $cm[3], 2);
    if (empty($recs)) {
        Editmessagetext($from_id, $message_id, $tx['empty'], json_encode(['inline_keyboard' => [[['text' => $tx['retry'], 'callback_data' => 'concierge_start']]]], JSON_UNESCAPED_UNICODE));
        return;
    }
    $msg = $tx['res_head'];
    $kb = [];
    foreach ($recs as $idx => $rec) {
        $isCustom = !empty($rec['is_custom_volume']);
        $volTxt = $isCustom ? bot_t('custom_vol_tag', $uLang) : ((float) $rec['Volume_constraint'] > 0 ? ($rec['Volume_constraint'] . ' GB') : '∞');
        $daysVal = (int) ($rec['Service_time'] ?? 0);
        $daysTxt = $daysVal > 0 ? (" · ⏳ {$daysVal}d") : '';
        $priceTxt = number_format((int) $rec['price_product']) . ($isCustom ? ' T/GB' : ' T');
        $msg .= ($idx + 1) . ". <b>" . htmlspecialchars((string) $rec['name_product'], ENT_QUOTES, 'UTF-8') . "</b>\n";
        $msg .= "   📦 {$volTxt}{$daysTxt} · 💰 {$priceTxt}\n\n";
        $kb[] = [['text' => $tx['buy_now'] . $rec['name_product'], 'callback_data' => 'concierge_buy_' . (int) $rec['id']]];
    }
    $kb[] = [['text' => $tx['retry'], 'callback_data' => 'concierge_start']];
    Editmessagetext($from_id, $message_id, $msg, json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE));
    return;
} elseif (bot_feature_enabled('feature_user_hub', true) && ($datain === 'user_smart_hub' || (is_file(__DIR__ . '/core/UserBotHub.php') && (require_once __DIR__ . '/core/UserBotHub.php') && user_hub_is_trigger_text((string) $text)))) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $pl = user_hub_menu_payload((string) ($user['lang'] ?? 'fa'));
    if ($datain === 'user_smart_hub') {
        Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    } else {
        sendmessage($from_id, $pl['text'], $pl['keyboard'], 'HTML');
    }
    return;
} elseif (($text === '/radar' || $datain === 'user_radar_status' || $datain === 'user_radar_refresh') && bot_feature_enabled('feature_outage_radar', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $statusUrl = (string) config_get('setting', 'public_status_url', '');
    $pl = user_hub_radar_payload($pdo, (string) ($user['lang'] ?? 'fa'), $statusUrl, $datain === 'user_radar_refresh');
    if ($datain === 'user_radar_status' || $datain === 'user_radar_refresh') {
        Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    } else {
        sendmessage($from_id, $pl['text'], $pl['keyboard'], 'HTML');
    }
    return;
} elseif ($datain === 'user_radar_fix' && bot_feature_enabled('feature_outage_radar', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $pl = user_hub_radar_fix_payload((string) ($user['lang'] ?? 'fa'));
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif ($datain === 'user_merge_otp' && bot_feature_enabled('feature_account_merge', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    require_once __DIR__ . '/core/RetentionService.php';
    $uLang = (string) ($user['lang'] ?? 'fa');
    $tx = user_hub_texts($uLang);
    $otp = retention_create_merge_otp($pdo, (string) $from_id);
    $code = htmlspecialchars((string) ($otp['code'] ?? ''), ENT_QUOTES, 'UTF-8');
    $msg = sprintf($tx['merge_text'], $code, $code);
    Editmessagetext($from_id, $message_id, $msg, json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'user_smart_hub']]]], JSON_UNESCAPED_UNICODE));
    return;
} elseif ($datain === 'user_gift_hub' && bot_feature_enabled('feature_gift_sub', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $tx = user_hub_texts((string) ($user['lang'] ?? 'fa'));
    Editmessagetext($from_id, $message_id, $tx['gift_text'], json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'user_smart_hub']]]], JSON_UNESCAPED_UNICODE));
    return;
} elseif ($datain === 'user_paysupport') {
    require_once __DIR__ . '/core/UserBotHub.php';
    $tx = user_hub_texts((string) ($user['lang'] ?? 'fa'));
    $psText = (string) config_get('setting', 'paysupport_text', '');
    if ($psText === '') {
        $psText = bot_t('paysupport_default', (string) ($user['lang'] ?? 'fa'));
    }
    Editmessagetext($from_id, $message_id, $psText, json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'user_smart_hub']]]], JSON_UNESCAPED_UNICODE));
    return;
} elseif ($datain === 'user_sla_cert' && is_file(__DIR__ . '/core/SlaGuarantee.php')) {
    require_once __DIR__ . '/core/SlaGuarantee.php';
    $pl = sla_panels_menu_payload($pdo, (string) ($user['lang'] ?? 'fa'));
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif ($datain === 'sla_global' && is_file(__DIR__ . '/core/SlaGuarantee.php')) {
    require_once __DIR__ . '/core/SlaGuarantee.php';
    $pl = sla_user_certificate_payload($pdo, (string) ($user['lang'] ?? 'fa'), null, null);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^sla_panel_(\d+)$/', (string) $datain, $spm) && is_file(__DIR__ . '/core/SlaGuarantee.php')) {
    require_once __DIR__ . '/core/SlaGuarantee.php';
    $pl = sla_panel_services_payload($pdo, (int) $spm[1], 0, (string) ($user['lang'] ?? 'fa'));
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^sla_pcat_(\d+)_(\d+)$/', (string) $datain, $scm) && is_file(__DIR__ . '/core/SlaGuarantee.php')) {
    require_once __DIR__ . '/core/SlaGuarantee.php';
    $pl = sla_panel_services_payload($pdo, (int) $scm[1], (int) $scm[2], (string) ($user['lang'] ?? 'fa'));
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^sla_svc_(\d+)_(\d+)$/', (string) $datain, $ssm) && is_file(__DIR__ . '/core/SlaGuarantee.php')) {
    require_once __DIR__ . '/core/SlaGuarantee.php';
    $pl = sla_user_certificate_payload($pdo, (string) ($user['lang'] ?? 'fa'), (int) $ssm[1], (int) $ssm[2]);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^open_rbox_([A-Za-z0-9_\-]+)$/', (string) $datain, $rbm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $uLangRb = (string) ($user['lang'] ?? 'fa');
    $rbRes = delight_open_reward_box(
        $pdo,
        $rbm[1],
        (string) $from_id,
        static function (array $inv, float $gb) use ($ManagePanel): array {
            $d = $ManagePanel->DataUser((string) $inv['Service_location'], (string) $inv['username']);
            if (!is_array($d) || ($d['status'] ?? '') === 'Unsuccessful') {
                return ['ok' => false];
            }
            $curLim = (int) ($d['data_limit'] ?? 0);
            if ($curLim <= 0) {
                return ['ok' => false];
            }
            $newLim = $curLim + (int) round($gb * 1073741824);
            $out = $ManagePanel->Modifyuser((string) $inv['username'], (string) $inv['Service_location'], ['data_limit' => $newLim]);
            return (is_array($out) && !empty($out['status']) && $out['status'] !== 'Unsuccessful') ? ['ok' => true] : ['ok' => false];
        },
        static function (array $inv, int $days) use ($ManagePanel): array {
            $d = $ManagePanel->DataUser((string) $inv['Service_location'], (string) $inv['username']);
            if (!is_array($d) || ($d['status'] ?? '') === 'Unsuccessful') {
                return ['ok' => false];
            }
            $curExp = (int) ($d['expire'] ?? 0);
            if ($curExp <= 0) {
                return ['ok' => false];
            }
            $newExp = max(time(), $curExp) + ($days * 86400);
            $out = $ManagePanel->Modifyuser((string) $inv['username'], (string) $inv['Service_location'], ['expire' => $newExp]);
            return (is_array($out) && !empty($out['status']) && $out['status'] !== 'Unsuccessful') ? ['ok' => true] : ['ok' => false];
        },
        $uLangRb
    );
    if (!empty($rbRes['ok'])) {
        $msgRb = delight_t('rbox_opened', $uLangRb, ['label' => (string) $rbRes['reward_label']]);
        Editmessagetext($from_id, $message_id, $msgRb, json_encode(['inline_keyboard' => [[['text' => delight_t('btn_view_service', $uLangRb), 'callback_data' => 'product_' . $rbm[1], 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE));
        if (!empty($setting['Channel_Report'])) {
            $rwTopic = config_get('topic', 'rewardreport') ?: ($otherreport ?? null);
            $uTag = !empty($user['username']) ? '@' . htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8') : '—';
            $rwMsg = "🎁 <b>گزارش دریافت جایزه جعبه پاداش</b>\n\n"
                . "👤 کاربر: <code>{$from_id}</code> ({$uTag})\n"
                . "🧾 سفارش: <code>#{$rbm[1]}</code>\n"
                . "🏆 جایزه: {$rbRes['reward_label']}";
            telegram('sendmessage', [
                'chat_id'           => $setting['Channel_Report'],
                'message_thread_id' => $rwTopic ?: null,
                'text'              => $rwMsg,
                'parse_mode'        => 'HTML',
            ]);
        }
    } elseif (($rbRes['error'] ?? '') === 'already_opened') {
        $prevLbl = (string) ($rbRes['box']['reward_label'] ?? '');
        Editmessagetext($from_id, $message_id, delight_t('rbox_already', $uLangRb, ['label' => $prevLbl]), null);
    } else {
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => delight_t('rbox_not_found', $uLangRb), 'show_alert' => true]);
    }
    return;
} elseif (preg_match('/^svc_recap_([A-Za-z0-9_\-]+)$/', (string) $datain, $rcm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $invRow = select('invoice', '*', 'id_invoice', $rcm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $pData = $ManagePanel->DataUser((string) $invRow['Service_location'], (string) $invRow['username']);
        $pl = delight_monthly_recap_payload($pdo, $invRow, is_array($pData) ? $pData : [], (string) ($user['lang'] ?? 'fa'));
        Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    }
    return;
} elseif ($datain === 'isppulse_start' && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $pl = delight_isp_vote_payload((string) ($user['lang'] ?? 'fa'), null);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^isppulse_isp_([a-z]+)$/', (string) $datain, $ipm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $pl = delight_isp_vote_payload((string) ($user['lang'] ?? 'fa'), $ipm[1]);
    Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    return;
} elseif (preg_match('/^isppulse_vote_([a-z]+)_(good|slow|down)$/', (string) $datain, $ivm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $uLangIp = (string) ($user['lang'] ?? 'fa');
    $vRes = delight_record_isp_pulse($pdo, (string) $from_id, $ivm[1], $ivm[2]);
    if (!empty($vRes['ok'])) {
        $ack = delight_t('isp_ack', $uLangIp) . delight_isp_pulse_block($pdo, $uLangIp);
        Editmessagetext($from_id, $message_id, $ack, json_encode(['inline_keyboard' => [
            [['text' => '🛡 مشاهده گواهی SLA (آپدیت‌شده)', 'callback_data' => 'user_sla_cert', 'style' => 'success']],
            [['text' => delight_t('btn_back_radar', $uLangIp), 'callback_data' => 'user_radar_status', 'style' => 'primary']],
        ]], JSON_UNESCAPED_UNICODE));
    } elseif (($vRes['error'] ?? '') === 'cooldown') {
        $wm = (int) ($vRes['wait_minutes'] ?? 60);
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => delight_t('isp_cool', $uLangIp, ['m' => $wm]), 'show_alert' => true]);
    }
    return;
} elseif (preg_match('/^svcsurv_pick_(\d+)_(\d+)$/', (string) $datain, $spm2) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    $pId = (int) $spm2[1];
    $cId = (int) $spm2[2];
    $pfx = "svcsurv_isp_{$pId}_{$cId}_";
    $pickKb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '🔵 همراه اول', 'callback_data' => $pfx . 'mci', 'style' => 'primary'],
                ['text' => '🟡 ایرانسل', 'callback_data' => $pfx . 'irancell', 'style' => 'primary'],
            ],
            [
                ['text' => '🟣 رایتل', 'callback_data' => $pfx . 'rightel', 'style' => 'primary'],
                ['text' => '🟠 شاتل', 'callback_data' => $pfx . 'shatel', 'style' => 'primary'],
            ],
            [
                ['text' => '🟢 مخابرات', 'callback_data' => $pfx . 'tci', 'style' => 'primary'],
                ['text' => '🌐 سایر', 'callback_data' => $pfx . 'other', 'style' => 'primary'],
            ],
            [['text' => '🔙 بازگشت به گواهی', 'callback_data' => "sla_svc_{$pId}_{$cId}"]],
        ],
    ], JSON_UNESCAPED_UNICODE);
    Editmessagetext($from_id, $message_id, "📡 برای ثبت سرعت روی گواهی SLA این سرویس، ابتدا اپراتور اینترنت خود را انتخاب کنید 👇", $pickKb);
    return;
} elseif (preg_match('/^svcsurv_isp_(?:(\d+)_(\d+)_)?(irancell|mci|rightel|shatel|tci|other)$/', (string) $datain, $svm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $pId = (int) ($svm[1] !== '' ? $svm[1] : 0);
    $cId = (int) ($svm[2] !== '' ? $svm[2] : 0);
    $ispKey = $svm[3];
    $uLangSv = (string) ($user['lang'] ?? 'fa');
    $ispNames = delight_isp_list($uLangSv);
    $ispLbl = $ispNames[$ispKey] ?? $ispKey;
    $rPfx = "svcsurv_rate_{$pId}_{$cId}_{$ispKey}_";
    $lblGood = match ($uLangSv) { 'en' => '🚀 Fast & Smooth', 'ar' => '🚀 سريع وممتاز', 'ru' => '🚀 Быстро и стабильно', 'zh' => '🚀 高速流畅', default => '🚀 عالی و پرسرعت' };
    $lblSlow = match ($uLangSv) { 'en' => '🟡 Medium / Slightly Slow', 'ar' => '🟡 متوسط / بطيء قليلاً', 'ru' => '🟡 Средне / медленно', 'zh' => '🟡 一般 / 偏慢', default => '🟡 متوسط / کمی کند' };
    $lblDown = match ($uLangSv) { 'en' => '🔴 Slow / Connection Issue', 'ar' => '🔴 بطيء / مشكلة اتصال', 'ru' => '🔴 Плохо / сбои', 'zh' => '🔴 卡顿 / 连接问题', default => '🔴 کند / مشکل اتصال' };
    $askSpeedTxt = match ($uLangSv) {
        'en' => "Selected ISP: <b>{$ispLbl}</b>\n\nHow is your connection speed right now? 👇",
        'ar' => "مزوّد الإنترنت: <b>{$ispLbl}</b>\n\nكيف هي سرعة وجودة الاتصال الآن؟ 👇",
        'ru' => "Оператор: <b>{$ispLbl}</b>\n\nКак сейчас работает скорость соединения? 👇",
        'zh' => "已选运营商：<b>{$ispLbl}</b>\n\n当前连接速度和稳定性如何？👇",
        default => "اپراتور انتخاب‌شده: <b>{$ispLbl}</b>\n\nسرعت و کیفیت اتصال الان چطوره؟ 👇",
    };
    $rateKb = json_encode([
        'inline_keyboard' => [
            [['text' => $lblGood, 'callback_data' => $rPfx . 'good', 'style' => 'success']],
            [['text' => $lblSlow, 'callback_data' => $rPfx . 'slow', 'style' => 'primary']],
            [['text' => $lblDown, 'callback_data' => $rPfx . 'down', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    Editmessagetext($from_id, $message_id, $askSpeedTxt, $rateKb);
    return;
} elseif (preg_match('/^svcsurv_rate_(?:(\d+)_(\d+)_)?(irancell|mci|rightel|shatel|tci|other)_(good|slow|down)$/', (string) $datain, $srm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $pId = (int) ($srm[1] !== '' ? $srm[1] : 0);
    $cId = (int) ($srm[2] !== '' ? $srm[2] : 0);
    $ispKey = $srm[3];
    $rateKey = $srm[4];
    $locTag = ($pId > 0 && $cId > 0) ? "svc:{$pId}:{$cId}" : '';
    $vRes = delight_record_isp_pulse($pdo, (string) $from_id, $ispKey, $rateKey, $locTag);
    $certCb = ($pId > 0 && $cId > 0) ? "sla_svc_{$pId}_{$cId}" : 'user_sla_cert';
    $doneKbRows = [
        [['text' => '🛡 مشاهده گواهی SLA همین سرویس', 'callback_data' => $certCb, 'style' => 'success']],
    ];
    if ($rateKey === 'good') {
        $doneKbRows[] = [['text' => '🛒 خرید / تمدید اشتراک', 'callback_data' => 'buy', 'style' => 'primary']];
        $doneText = "✅ دمت گرم! رأی تو مستقیم روی <b>گواهی شفافیت SLA همین سرویس</b> و رادار زنده ثبت شد ❤️";
    } else {
        $doneKbRows[] = [['text' => '🛠 اسکنر خطا و رفع مشکل', 'callback_data' => 'error_scan_start', 'style' => 'danger']];
        $doneKbRows[] = [['text' => '💬 پیام به پشتیبانی', 'callback_data' => 'support', 'style' => 'primary']];
        $doneText = "✅ ممنون که اطلاع دادی! گزارشت مستقیم روی <b>گواهی SLA همین سرویس</b> ثبت شد.\nاگر الان مشکل اتصال داری، از دکمه پایین اسکنر خطا یا پشتیبانی رو بزن سریع برات حلش کنیم 👇";
    }
    Editmessagetext($from_id, $message_id, $doneText, json_encode(['inline_keyboard' => $doneKbRows], JSON_UNESCAPED_UNICODE));
    return;
} elseif ($datain === 'error_scan_start' && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/DelightI18n.php';
    $uLangEs = (string) ($user['lang'] ?? 'fa');
    step('error_scanner_wait', $from_id);
    sendmessage($from_id, delight_t('scan_prompt', $uLangEs), $backuser, 'HTML');
    return;
} elseif ($datain === 'support_direct_open') {
    step('home', $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['support']['selectDepartment'], $list_departman, 'HTML');
    return;
} elseif ($user['step'] === 'error_scanner_wait' && $text && $text !== $textbotlang['users']['backhome'] && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    if (is_file(__DIR__ . '/panels/UserDiagnostics.php')) {
        require_once __DIR__ . '/panels/UserDiagnostics.php';
    }
    $scanPl = delight_scan_user_issue($pdo, (string) $from_id, (string) $text, (string) ($user['lang'] ?? 'fa'), static function (array $inv) use ($ManagePanel): array {
        $d = $ManagePanel->DataUser((string) $inv['Service_location'], (string) $inv['username']);
        return is_array($d) ? $d : [];
    });
    step('home', $from_id);
    sendmessage($from_id, $scanPl['text'], $scanPl['keyboard'], 'HTML');
    return;
} elseif (preg_match('/^gift_card_([A-Za-z0-9_\-]+)$/', (string) $datain, $gcm) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
    require_once __DIR__ . '/core/CustomerDelightService.php';
    $invRow = select('invoice', '*', 'id_invoice', $gcm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $pData = $ManagePanel->DataUser((string) $invRow['Service_location'], (string) $invRow['username']);
        $subUrlGc = is_array($pData) ? (string) ($pData['subscription_url'] ?? '') : '';
        $cardPl = delight_beginner_delivery_card($invRow, $subUrlGc, (string) ($usernamebot ?? ''), (string) ($user['lang'] ?? 'fa'));
        sendmessage($from_id, $cardPl['text'], $cardPl['keyboard'], 'HTML');
    }
    return;
} elseif (preg_match('/^freeze_menu_([A-Za-z0-9_\-]+)$/', (string) $datain, $fzm) && bot_feature_enabled('feature_travel_freeze', true)) {
    require_once __DIR__ . '/core/DelightI18n.php';
    $uLangFz = (string) ($user['lang'] ?? 'fa');
    $invRow = select('invoice', '*', 'id_invoice', $fzm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $curM = date('Y-m');
        $usedD = ((string) ($invRow['freeze_month'] ?? '') === $curM) ? (int) ($invRow['freeze_days_used'] ?? 0) : 0;
        $quotaD = max(1, (int) ($invRow['freeze_quota_days'] ?? (int) config_get('setting', 'freeze_monthly_quota_days', '7')));
        $remD = max(0, $quotaD - $usedD);
        $txtFz = delight_t('freeze_menu', $uLangFz, ['user' => (string) $invRow['username'], 'rem' => $remD, 'quota' => $quotaD]);
        $kbFz = [];
        $btnRowFz = [];
        foreach ([1, 3, 7] as $dOpt) {
            if ($dOpt <= $remD) {
                $btnRowFz[] = ['text' => delight_t('freeze_day_btn', $uLangFz, ['d' => $dOpt]), 'callback_data' => "freeze_do_{$fzm[1]}_{$dOpt}", 'style' => 'primary'];
            }
        }
        if (!empty($btnRowFz)) {
            $kbFz[] = $btnRowFz;
        }
        $kbFz[] = [['text' => delight_t('btn_back', $uLangFz), 'callback_data' => 'product_' . $fzm[1], 'style' => 'danger']];
        Editmessagetext($from_id, $message_id, $txtFz, json_encode(['inline_keyboard' => $kbFz], JSON_UNESCAPED_UNICODE));
    }
    return;
} elseif (preg_match('/^freeze_do_([A-Za-z0-9_\-]+)_(\d+)$/', (string) $datain, $fzd) && bot_feature_enabled('feature_travel_freeze', true)) {
    require_once __DIR__ . '/core/RetentionService.php';
    require_once __DIR__ . '/core/DelightI18n.php';
    $uLangFz = (string) ($user['lang'] ?? 'fa');
    $resFz = retention_freeze_service($pdo, $fzd[1], (string) $from_id, (int) $fzd[2], static function (array $inv) use ($ManagePanel): array {
        $d = $ManagePanel->DataUser((string) $inv['Service_location'], (string) $inv['username']);
        if (!is_array($d) || ($d['status'] ?? '') === 'Unsuccessful') {
            return ['ok' => false, 'error' => 'panel_read_failed'];
        }
        $exp = (int) ($d['expire'] ?? 0);
        $remSec = $exp > time() ? ($exp - time()) : 0;
        $out = $ManagePanel->Modifyuser((string) $inv['username'], (string) $inv['Service_location'], ['status' => 'disabled']);
        if (!is_array($out) || empty($out['status']) || $out['status'] === 'Unsuccessful') {
            return ['ok' => false, 'error' => 'panel_disable_failed'];
        }
        return ['ok' => true, 'remaining_sec' => $remSec];
    });
    if (!empty($resFz['ok'])) {
        $untilDate = date('Y/m/d H:i', (int) $resFz['frozen_until']);
        $msgFz = delight_t('freeze_done', $uLangFz, ['d' => (int) $resFz['days'], 'until' => $untilDate]);
        $kbFz = json_encode(['inline_keyboard' => [
            [['text' => delight_t('btn_unfreeze', $uLangFz), 'callback_data' => 'unfreeze_svc_' . $fzd[1], 'style' => 'success']],
            [['text' => delight_t('btn_back_service', $uLangFz), 'callback_data' => 'product_' . $fzd[1], 'style' => 'primary']],
        ]], JSON_UNESCAPED_UNICODE);
        Editmessagetext($from_id, $message_id, $msgFz, $kbFz);
    } else {
        $errFz = ($resFz['error'] ?? '') === 'quota_exceeded' ? delight_t('freeze_quota_err', $uLangFz) : delight_t('freeze_srv_err', $uLangFz);
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => $errFz, 'show_alert' => true]);
    }
    return;
} elseif (preg_match('/^unfreeze_svc_([A-Za-z0-9_\-]+)$/', (string) $datain, $ufz)) {
    require_once __DIR__ . '/core/RetentionService.php';
    require_once __DIR__ . '/core/DelightI18n.php';
    $uLangUf = (string) ($user['lang'] ?? 'fa');
    $resUf = retention_unfreeze_service($pdo, $ufz[1], (string) $from_id, static function (array $inv, int $newExp) use ($ManagePanel): array {
        $payload = ['status' => 'active'];
        if ($newExp > 0) {
            $payload['expire'] = $newExp;
        }
        $out = $ManagePanel->Modifyuser((string) $inv['username'], (string) $inv['Service_location'], $payload);
        return (is_array($out) && !empty($out['status']) && $out['status'] !== 'Unsuccessful') ? ['ok' => true] : ['ok' => false];
    });
    if (!empty($resUf['ok'])) {
        Editmessagetext($from_id, $message_id, delight_t('unfreeze_done', $uLangUf), json_encode(['inline_keyboard' => [[['text' => delight_t('btn_view_service', $uLangUf), 'callback_data' => 'product_' . $ufz[1], 'style' => 'success']]]], JSON_UNESCAPED_UNICODE));
    } else {
        telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => delight_t('unfreeze_err', $uLangUf), 'show_alert' => true]);
    }
    return;
} elseif (preg_match('/^gb_create_(.+)$/', (string) $datain, $gbm) && bot_feature_enabled('feature_group_buy', true) && is_file(__DIR__ . '/core/GrowthService.php')) {
    require_once __DIR__ . '/core/GrowthService.php';
    require_once __DIR__ . '/core/DelightI18n.php';
    $uLangGb = (string) ($user['lang'] ?? 'fa');
    $cfgGbPct = max(1, min(50, (int) config_get('setting', 'group_buy_cashback_pct', '10')));
    $cfgGbTtl = max(1, min(72, (int) config_get('setting', 'group_buy_ttl_hours', '24')));
    $gbRes = growth_create_group_buy($pdo, (string) $from_id, $gbm[1], (string) ($user['Processing_value'] ?? ''), $cfgGbPct, $cfgGbTtl);
    if (!empty($gbRes['ok'])) {
        $gb = $gbRes['group_buy'];
        $botU = ltrim((string) ($usernamebot ?? ''), '@');
        $link = "https://t.me/{$botU}?start=gb_{$gb['token']}";
        $pctGb = (int) ($gb['discount_pct'] ?? $cfgGbPct);
        $txtGb = delight_t('gb_created', $uLangGb, ['link' => $link, 'ttl' => $cfgGbTtl, 'pct' => $pctGb]);
        $kbGb = json_encode(['inline_keyboard' => [
            [['text' => delight_t('gb_share_btn', $uLangGb), 'url' => 'https://t.me/share/url?url=' . rawurlencode($link) . '&text=' . rawurlencode(delight_t('gb_share_text', $uLangGb, ['pct' => $pctGb])), 'style' => 'success']],
            [['text' => delight_t('btn_back_menu', $uLangGb), 'callback_data' => 'backuser', 'style' => 'primary']],
        ]], JSON_UNESCAPED_UNICODE);
        Editmessagetext($from_id, $message_id, $txtGb, $kbGb);
    }
    return;
} elseif (preg_match('/^fp_menu_([A-Za-z0-9_\-]+)$/', (string) $datain, $fpm) && bot_feature_enabled('feature_family_pool', true) && is_file(__DIR__ . '/core/FamilyPoolService.php')) {
    require_once __DIR__ . '/core/FamilyPoolService.php';
    $invRow = select('invoice', '*', 'id_invoice', $fpm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $pl = family_pool_menu_payload($pdo, $invRow, (string) ($user['lang'] ?? 'fa'));
        Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    }
    return;
} elseif (preg_match('/^fp_add_([A-Za-z0-9_\-]+)_(\d+)$/', (string) $datain, $fpa) && bot_feature_enabled('feature_family_pool', true) && is_file(__DIR__ . '/core/FamilyPoolService.php')) {
    require_once __DIR__ . '/core/FamilyPoolService.php';
    $invRow = select('invoice', '*', 'id_invoice', $fpa[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $rootData = $ManagePanel->DataUser((string) $invRow['Service_location'], (string) $invRow['username']);
        $rootExp = is_array($rootData) ? (int) ($rootData['expire'] ?? 0) : 0;
        $addRes = family_pool_add_member(
            $pdo,
            $invRow,
            'عضو خانواده',
            (float) $fpa[2],
            $rootExp,
            static function (string $loc, string $mUser, float $qGb, int $expTs) use ($ManagePanel): array {
                $daysLeft = $expTs > time() ? max(1, (int) ceil(($expTs - time()) / 86400)) : 30;
                $out = $ManagePanel->createUser($loc, '', $mUser, [
                    'expire'     => $expTs > time() ? $expTs : (time() + ($daysLeft * 86400)),
                    'data_limit' => (int) round($qGb * 1073741824),
                    'from_id'    => '',
                    'username'   => $mUser,
                    'type'       => 'family_member',
                ]);
                if (!empty($out['status'])) {
                    $subU = (string) ($out['subscription_url'] ?? '');
                    if ($subU === '') {
                        $fd = $ManagePanel->DataUser($loc, $mUser);
                        $subU = is_array($fd) ? (string) ($fd['subscription_url'] ?? '') : '';
                    }
                    return ['ok' => true, 'sub_url' => $subU];
                }
                return ['ok' => false, 'error' => (string) ($out['msg'] ?? 'create_failed')];
            },
            static function (string $loc, string $rootUser, float $deltaGb) use ($ManagePanel): array {
                $rd = $ManagePanel->DataUser($loc, $rootUser);
                if (!is_array($rd) || ($rd['status'] ?? '') === 'Unsuccessful') {
                    return ['ok' => false];
                }
                $newLim = max(1073741824, (int) ($rd['data_limit'] ?? 0) + (int) round($deltaGb * 1073741824));
                $out = $ManagePanel->Modifyuser($rootUser, $loc, ['data_limit' => $newLim]);
                return (is_array($out) && !empty($out['status']) && $out['status'] !== 'Unsuccessful') ? ['ok' => true] : ['ok' => false];
            }
        );
        if (!empty($addRes['ok'])) {
            $pl = family_pool_menu_payload($pdo, $invRow, (string) ($user['lang'] ?? 'fa'));
            Editmessagetext($from_id, $message_id, "✅ عضو جدید با سهم <b>{$addRes['quota_gb']} گیگ</b> ساخته شد!\n\n" . $pl['text'], $pl['keyboard']);
        } else {
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => '⚠️ امکان افزودن عضو وجود ندارد (' . ($addRes['error'] ?? 'error') . ')', 'show_alert' => true]);
        }
    }
    return;
} elseif (preg_match('/^fp_del_([A-Za-z0-9_\-]+)_(\d+)$/', (string) $datain, $fpd) && bot_feature_enabled('feature_family_pool', true) && is_file(__DIR__ . '/core/FamilyPoolService.php')) {
    require_once __DIR__ . '/core/FamilyPoolService.php';
    $invRow = select('invoice', '*', 'id_invoice', $fpd[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $rmRes = family_pool_revoke_member($pdo, (int) $fpd[2], (string) $from_id, static function (string $loc, string $mUser) use ($ManagePanel): array {
            $out = $ManagePanel->RemoveUser($loc, $mUser);
            return !empty($out['status']) ? ['ok' => true] : ['ok' => false];
        });
        $pl = family_pool_menu_payload($pdo, $invRow, (string) ($user['lang'] ?? 'fa'));
        $prefix = !empty($rmRes['ok']) ? "🗑 عضو با موفقیت حذف و دسترسی آن قطع شد.\n\n" : "⚠️ خطا در حذف عضو.\n\n";
        Editmessagetext($from_id, $message_id, $prefix . $pl['text'], $pl['keyboard']);
    }
    return;
} elseif (preg_match('/^service_devices_([A-Za-z0-9_\-]+)$/', (string) $datain, $dm) && bot_feature_enabled('feature_device_panic', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $invRow = select('invoice', '*', 'id_invoice', $dm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $pl = user_hub_devices_payload($pdo, $invRow, (string) ($user['lang'] ?? 'fa'));
        Editmessagetext($from_id, $message_id, $pl['text'], $pl['keyboard']);
    }
    return;
} elseif (preg_match('/^panic_reset_([A-Za-z0-9_\-]+)$/', (string) $datain, $pm) && bot_feature_enabled('feature_device_panic', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    $invRow = select('invoice', '*', 'id_invoice', $pm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $tx = user_hub_texts((string) ($user['lang'] ?? 'fa'));
        $msg = sprintf($tx['panic_warn'], htmlspecialchars((string) $invRow['username'], ENT_QUOTES, 'UTF-8'));
        $kb = json_encode(['inline_keyboard' => [
            [['text' => $tx['panic_confirm'], 'callback_data' => 'panic_confirm_' . $invRow['id_invoice']]],
            [['text' => $tx['btn_back'], 'callback_data' => 'service_devices_' . $invRow['id_invoice']]],
        ]], JSON_UNESCAPED_UNICODE);
        Editmessagetext($from_id, $message_id, $msg, $kb);
    }
    return;
} elseif (preg_match('/^panic_confirm_([A-Za-z0-9_\-]+)$/', (string) $datain, $pm) && bot_feature_enabled('feature_device_panic', true)) {
    require_once __DIR__ . '/core/UserBotHub.php';
    require_once __DIR__ . '/core/RetentionService.php';
    $invRow = select('invoice', '*', 'id_invoice', $pm[1], 'select');
    if (is_array($invRow) && (string) ($invRow['id_user'] ?? '') === (string) $from_id) {
        $tx = user_hub_texts((string) ($user['lang'] ?? 'fa'));
        $newSubUrl = '';
        $res = retention_self_reset_link($pdo, $invRow, static function (array $inv) use ($ManagePanel, &$newSubUrl): array {
            $out = $ManagePanel->Revoke_sub($inv['Service_location'], $inv['username']);
            if (!empty($out['status'])) {
                $newSubUrl = (string) ($out['subscription_url'] ?? $out['link'] ?? '');
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => (string) ($out['msg'] ?? 'revoke_failed')];
        });
        if (!empty($res['ok'])) {
            if ($newSubUrl === '') {
                try {
                    $fresh = $ManagePanel->DataUser($invRow['Service_location'], $invRow['username']);
                    $newSubUrl = (string) ($fresh['subscription_url'] ?? '');
                } catch (Throwable $e) {
                }
            }
            $msg = sprintf($tx['panic_done'], htmlspecialchars((string) $invRow['username'], ENT_QUOTES, 'UTF-8'), htmlspecialchars($newSubUrl !== '' ? $newSubUrl : '—', ENT_QUOTES, 'UTF-8'));
            Editmessagetext($from_id, $message_id, $msg, json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'product_' . $invRow['id_invoice']]]]], JSON_UNESCAPED_UNICODE));
        } elseif (($res['error'] ?? '') === 'cooldown') {
            $cdH = retention_setting_int('self_reset_cooldown_hours', 24, 1, 720);
            $msg = sprintf($tx['panic_cooldown'], $cdH, (int) ($res['wait_minutes'] ?? 1));
            Editmessagetext($from_id, $message_id, $msg, json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'service_devices_' . $invRow['id_invoice']]]]], JSON_UNESCAPED_UNICODE));
        } else {
            Editmessagetext($from_id, $message_id, $tx['panic_err'], json_encode(['inline_keyboard' => [[['text' => $tx['btn_back'], 'callback_data' => 'service_devices_' . $invRow['id_invoice']]]]], JSON_UNESCAPED_UNICODE));
        }
    }
    return;
} elseif ($text == "version") {
    sendmessage($from_id, file_get_contents('version'), null, 'html');
} elseif ($text == $textbotlang['users']['backbtn'] || $datain == "backuser") {
    if ($datain == "backuser")
        deletemessage($from_id, $message_id);
    $message_id = sendmessage($from_id, $textbotlang['users']['back'], $keyboard, 'html');
    step('home', $from_id);
    update("user", "Processing_value", "0", "id", $from_id);
    update("user", "Processing_value_one", "0", "id", $from_id);
    update("user", "Processing_value_tow", "0", "id", $from_id);
    update("user", "Processing_value_four", "0", "id", $from_id);
    return;
} elseif ($user['step'] == 'get_number') {
    if (empty($user_phone)) {
        sendmessage($from_id, $textbotlang['users']['number']['false'], $request_contact, 'html');
        return;
    }
    if ($contact_id != $from_id) {
        sendmessage($from_id, $textbotlang['users']['number']['warning'], $request_contact, 'html');
        return;
    }
    if ($setting['iran_number'] == "onAuthenticationiran" && !preg_match("/989[0-9]{9}$/", $user_phone)) {
        sendmessage($from_id, $textbotlang['users']['number']['erroriran'], $request_contact, 'html');
        return;
    }
    sendmessage($from_id, $textbotlang['users']['number']['active'], json_encode(['inline_keyboard' => [], 'remove_keyboard' => true]), 'html');
    sendmessage($from_id, $textbotlang['users']['text_start'], $keyboard, 'html');
    update("user", "number", $user_phone, "id", $from_id);
    step('home', $from_id);
} elseif ($text == $textbotlang['textbot']['purchasedServices'] || $datain == "backorder" || $text == "/services") {
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :id_user AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold')");
    $stmt->bindParam(':id_user', $from_id);
    $stmt->execute();
    $invoices = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_null($invoices) && $setting['NotUser'] == "offnotuser") {
        sendmessage($from_id, $textbotlang['users']['sell']['service_not_available'], null, 'html');
        return;
    }

    $pages = 1;
    update("user", "pagenumber", $pages, "id", $from_id);
    $page = 1;
    $items_per_page = 20;
    $start_index = ($page - 1) * $items_per_page;
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold') ORDER BY (status = 'active') DESC, time_sell DESC LIMIT :start_index, :items_per_page");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $stmt->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $stmt->execute();
    $showCustomName = ($setting['statusnamecustom'] == 'onnamecustom');
    $uLangSvc = (string) ($user['lang'] ?? 'fa');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $keyboardlists['inline_keyboard'][] = [formatUserServiceListButton($row, $showCustomName, $uLangSvc)];
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page'
        ],
        ['text' => $textbotlang['users']['search']['title'], 'callback_data' => 'searchservice']
    ];
    $backuser = [
        [
            'text' => $textbotlang['keyboard']['backToMainMenu'],
            'callback_data' => 'backuser'
        ]
    ];
    if ($setting['NotUser'] == "onnotuser") {
        $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['page']['notusernameme'], 'callback_data' => 'notusernameme']];
    }
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    if ($datain == "backorder") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['service_sell'], $keyboard_json);
    } else {
        sendmessage($from_id, $textbotlang['users']['sell']['service_sell'], $keyboard_json, 'html');
    }
} elseif ($datain == 'next_page') {
    $numpage = select("invoice", "id_user", "id_user", $from_id, "count");
    $page = $user['pagenumber'];
    $items_per_page = 20;
    $sum = $user['pagenumber'] * $items_per_page;
    if ($sum > $numpage) {
        $next_page = 1;
    } else {
        $next_page = $page + 1;
    }
    $start_index = ($next_page - 1) * $items_per_page;
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold') ORDER BY (status = 'active') DESC, time_sell DESC LIMIT :start_index, :items_per_page");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $stmt->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $stmt->execute();
    $showCustomName = ($setting['statusnamecustom'] == 'onnamecustom');
    $uLangSvc = (string) ($user['lang'] ?? 'fa');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $keyboardlists['inline_keyboard'][] = [formatUserServiceListButton($row, $showCustomName, $uLangSvc)];
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page'
        ],
        [
            'text' => $textbotlang['users']['page']['previous'],
            'callback_data' => 'previous_page'
        ]
    ];
    $backuser = [
        [
            'text' => $textbotlang['keyboard']['backToMainMenu'],
            'callback_data' => 'backuser'
        ]
    ];
    $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['search']['title'], 'callback_data' => 'searchservice']];
    if ($setting['NotUser'] == "onnotuser") {
        $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['page']['notusernameme'], 'callback_data' => 'notusernameme']];
    }
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    update("user", "pagenumber", $next_page, "id", $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['service_sell'], $keyboard_json);
} elseif ($datain == 'previous_page') {
    $numpage = select("invoice", "id_user", "id_user", $from_id, "count");
    $page = $user['pagenumber'];
    $items_per_page = 20;
    $sum = $user['pagenumber'] * $items_per_page;
    if ($sum > $numpage) {
        $previous_page = 1;
    } else {
        $previous_page = $page - 1;
    }
    if ($previous_page < 1) {
        $previous_page = 1;
    }
    $start_index = ($previous_page - 1) * $items_per_page;
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold') ORDER BY (status = 'active') DESC, time_sell DESC LIMIT :start_index, :items_per_page");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $stmt->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $stmt->execute();
    $showCustomName = ($setting['statusnamecustom'] == 'onnamecustom');
    $uLangSvc = (string) ($user['lang'] ?? 'fa');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $keyboardlists['inline_keyboard'][] = [formatUserServiceListButton($row, $showCustomName, $uLangSvc)];
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page'
        ],
        [
            'text' => $textbotlang['users']['page']['previous'],
            'callback_data' => 'previous_page'
        ]
    ];
    $backuser = [
        [
            'text' => $textbotlang['keyboard']['backToMainMenu'],
            'callback_data' => 'backuser'
        ]
    ];
    $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['search']['title'], 'callback_data' => 'searchservice']];
    if ($setting['NotUser'] == "onnotuser") {
        $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['page']['notusernameme'], 'callback_data' => 'notusernameme']];
    }
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    update("user", "pagenumber", $previous_page, "id", $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['service_sell'], $keyboard_json);
} elseif ($datain == "notusernameme") {
    sendmessage($from_id, $textbotlang['users']['status']['sendUsername'], $backuser, 'html');
    step('getusernameinfo', $from_id);
} elseif ($user['step'] == "getusernameinfo") {
    if (empty($text))
        return;
    $usernameconfig = $text;
    update("user", "Processing_value", $usernameconfig, "id", $from_id);
    sendmessage($from_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user, 'html');
    step('getdata', $from_id);
} elseif (preg_match('/locationnotuser_(.*)/', $datain, $dataget)) {
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $dataget[1]);
    update("user", "Processing_value_four", $marzban_list_get['code_panel'], "id", $from_id);
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $user['Processing_value']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        if ($DataUserOut['msg'] == "User not found") {
            sendmessage($from_id, $textbotlang['users']['status']['notUsernameGet'], $keyboard, 'html');
            step('home', $from_id);
            return;
        }
        sendmessage($from_id, $textbotlang['users']['status']['error'], $keyboard, 'html');
        step('home', $from_id);
        return;
    }
    savedata("clear", "username", $DataUserOut['username']);
    savedata("save", "code_panel", $marzban_list_get['code_panel']);
    #-------------[ status ]----------------#
    $status = $DataUserOut['status'];
    $status_var = [
        'active' => $textbotlang['users']['status']['active'],
        'limited' => $textbotlang['users']['status']['limited'],
        'disabled' => $textbotlang['users']['status']['disabled'],
        'deactivev' => $textbotlang['users']['status']['disabled'],
        'expired' => $textbotlang['users']['status']['expired'],
        'on_hold' => $textbotlang['users']['status']['on_hold'],
        'Unknown' => $textbotlang['users']['status']['unknown']
    ][$status];
    #--------------[ expire ]---------------#
    $expirationDate = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['users']['status']['unlimited'];
    #-------------[ data_limit ]----------------#
    $LastTraffic = $DataUserOut['data_limit'] ? formatBytes($DataUserOut['data_limit']) : $textbotlang['users']['status']['unlimited'];
    #---------------[ RemainingVolume ]--------------#
    $output = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    $RemainingVolume = $DataUserOut['data_limit'] ? formatBytes($output) : $textbotlang['common']['labels']['unlimitedShort'];
    #---------------[ used_traffic ]--------------#
    $usedTrafficGb = $DataUserOut['used_traffic'] ? formatBytes($DataUserOut['used_traffic']) : $textbotlang['users']['status']['notConsumed'];
    #--------------[ day ]---------------#
    $timeDiff = $DataUserOut['expire'] - time();
    $day = $DataUserOut['expire'] ? floor($timeDiff / 86400) . $textbotlang['users']['status']['day'] : $textbotlang['users']['status']['unlimited'];
    #-----------------------------#


    $keyboardinfo = [
        'inline_keyboard' => [
            [
                ['text' => $DataUserOut['username'], 'callback_data' => "username"],
                ['text' => $textbotlang['users']['status']['username'], 'callback_data' => 'username'],
            ],
            [
                ['text' => $status_var, 'callback_data' => 'status_var'],
                ['text' => $textbotlang['users']['status']['stateus'], 'callback_data' => 'status_var'],
            ],
            [
                ['text' => $expirationDate, 'callback_data' => 'expirationDate'],
                ['text' => $textbotlang['users']['status']['expirationDate'], 'callback_data' => 'expirationDate'],
            ],
            [],
            [
                ['text' => $day, 'callback_data' => $textbotlang['common']['units']['dayShort']],
                ['text' => $textbotlang['users']['status']['daysleft'], 'callback_data' => 'day'],
            ],
            [
                ['text' => $LastTraffic, 'callback_data' => 'LastTraffic'],
                ['text' => $textbotlang['users']['status']['lastTraffic'], 'callback_data' => 'LastTraffic'],
            ],
            [
                ['text' => $usedTrafficGb, 'callback_data' => 'expirationDate'],
                ['text' => $textbotlang['users']['status']['usedTrafficGb'], 'callback_data' => 'expirationDate'],
            ],
            [
                ['text' => $RemainingVolume, 'callback_data' => 'RemainingVolume'],
                ['text' => $textbotlang['users']['status']['remainingVolume'], 'callback_data' => 'RemainingVolume'],
            ]
        ]
    ];
    $marzbanstatusextra = config_get('shop', "statusextra");
    if ($marzbanstatusextra == "onextra") {
        $keyboardinfo['inline_keyboard'][] = [
            ['text' => $textbotlang['users']['extend']['title'], 'callback_data' => 'extends_' . $DataUserOut['username'] . "_" . $dataget[1]],
            ['text' => $textbotlang['users']['extraVolume']['sellextra'], 'callback_data' => 'Extra_volumes'],
        ];
    } else {
        $keyboardinfo['inline_keyboard'][] = [['text' => $textbotlang['users']['extend']['title'], 'callback_data' => 'extends_' . $DataUserOut['username'] . "_" . $dataget[1]]];
    }
    $keyboardinfo = json_encode($keyboardinfo);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['info'], $keyboardinfo);
    sendmessage($from_id, $textbotlang['users']['selectoption'], $keyboard, 'html');
    step('home', $from_id);
} elseif (preg_match('/^product_(\w+)/', $datain, $dataget) || preg_match('/updateproduct_(\w+)/', $datain, $dataget) || $user['step'] == "getuseragnetservice" || $datain == "productcheckdata") {
    if ($user['step'] == "getuseragnetservice") {
        $username = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $sql = "SELECT * FROM invoice WHERE (username LIKE CONCAT('%', :username, '%') OR note  LIKE CONCAT('%', :notes, '%') OR Volume LIKE CONCAT('%',:Volume, '%') OR Service_time LIKE CONCAT('%',:Service_time, '%')) AND id_user = :id_user AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold')";
        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(':username', $username, PDO::PARAM_STR);
        $stmt->bindParam(':Service_time', $username, PDO::PARAM_STR);
        $stmt->bindParam(':Volume', $username, PDO::PARAM_STR);
        $stmt->bindParam(':notes', $username, PDO::PARAM_STR);
        $stmt->bindParam(':id_user', $from_id);
        $stmt->execute();
    } elseif ($datain == "productcheckdata") {
        $username = $user['Processing_value'];
        $sql = "SELECT * FROM invoice WHERE username = :username AND id_user = :id_user";
        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(':username', $username);
        $stmt->bindParam(':id_user', $from_id);
        $stmt->execute();
    } elseif ($datain[0] == "u") {
        $username = $dataget[1];
        $sql = "SELECT * FROM invoice WHERE id_invoice = :username AND id_user = :id_user";
        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(':username', $username);
        $stmt->bindParam(':id_user', $from_id);
        $stmt->execute();
        telegram('answerCallbackQuery', array(
            'callback_query_id' => $callback_query_id,
            'text' => $textbotlang['keyboard']['infoRefreshed'],
            'show_alert' => false,
            'cache_time' => 5,
        ));
    } else {
        $username = $dataget[1];
        $sql = "SELECT * FROM invoice WHERE id_invoice = :username AND id_user = :id_user";
        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(':username', $username);
        $stmt->bindParam(':id_user', $from_id);
        $stmt->execute();
    }
    if ($user['step'] == "getuseragnetservice" && $stmt->rowCount() > 1) {
        $countservice = $stmt->rowCount();
        $pages = 1;
        update("user", "pagenumber", $pages, "id", $from_id);
        $page = 1;
        $items_per_page = 20;
        $start_index = ($page - 1) * $items_per_page;
        $keyboardlists = [
            'inline_keyboard' => [],
        ];
        $showCustomName = ($setting['statusnamecustom'] == 'onnamecustom');
        $uLangSvc = (string) ($user['lang'] ?? 'fa');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $keyboardlists['inline_keyboard'][] = [formatUserServiceListButton($row, $showCustomName, $uLangSvc)];
        }
        $backuser = [
            [
                'text' => $textbotlang['keyboard']['backToMainMenu'],
                'callback_data' => 'backuser'
            ]
        ];
        if ($setting['NotUser'] == "onnotuser") {
            $keyboardlists['inline_keyboard'][] = [['text' => $textbotlang['users']['page']['notusernameme'], 'callback_data' => 'notusernameme']];
        }
        $keyboardlists['inline_keyboard'][] = $backuser;
        $keyboard_json = json_encode($keyboardlists);
        sendmessage($from_id, strtr($textbotlang['users']['status']['servicesFound'], ['{countservice}' => $countservice]), $keyboard_json, 'html');
        step("home", $from_id);
        return;
    }
    $nameloc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$nameloc) {
        sendmessage($from_id, $textbotlang['users']['status']['infoUnavailable'], $keyboard, 'html');
        step('home', $from_id);
        return;
    }
    $username = $nameloc['id_invoice'];
    if (!in_array($nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'])) {
        sendmessage($from_id, $textbotlang['users']['status']['infoUnavailable'], $keyboard, 'html');
        step('home', $from_id);
        return;
    }
    $marzban = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    if ($marzban['name_panel'] != null) {
        update("user", "Processing_value_four", $marzban['name_panel'], "id", $from_id);
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (isset($DataUserOut['msg']) && $DataUserOut['msg'] == "User not found") {
        $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
        if (isset($DataUserOut['msg']) && $DataUserOut['msg'] == "User not found") {
            update("invoice", "Status", "disabledn", "id_invoice", $nameloc['id_invoice']);
            sendmessage($from_id, $textbotlang['users']['status']['userNotFound'], $keyboard, 'html');
            step('home', $from_id);
            return;
        }
    }
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['panelNotConnected'], $keyboard, 'html');
        step('home', $from_id);
        return;
    }
    if ($DataUserOut['online_at'] == "online") {
        $lastonline = $textbotlang['common']['connection']['onlineAlt'];
    } elseif ($DataUserOut['online_at'] == "offline") {
        $lastonline = $textbotlang['common']['connection']['offlineAlt'];
    } else {
        if (isset($DataUserOut['online_at']) && $DataUserOut['online_at'] !== null) {
            $dateTime = new DateTime($DataUserOut['online_at'], new DateTimeZone('UTC'));
            $dateTime->setTimezone(new DateTimeZone('Asia/Tehran'));
            $lastonline = jdate('Y/m/d H:i:s', $dateTime->getTimestamp());
        } else {
            $lastonline = $textbotlang['common']['connection']['notConnectedAlt'];
        }
    }
    #-------------status----------------#
    $status = $DataUserOut['status'] ?? 'Unknown';
    $status_var = [
        'active' => $textbotlang['users']['status']['active'],
        'limited' => $textbotlang['users']['status']['limited'],
        'disabled' => $textbotlang['users']['status']['disabled'],
        'expired' => $textbotlang['users']['status']['expired'],
        'on_hold' => $textbotlang['users']['status']['on_hold'],
        'Unknown' => $textbotlang['users']['status']['unknown'],
        'deactivev' => $textbotlang['users']['status']['disabled'],
    ][$status] ?? $textbotlang['users']['status']['unknown'];
    #--------------[ expire ]---------------#
    $expirationDate = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['users']['status']['unlimited'];
    #-------------[ data_limit ]----------------#
    $LastTraffic = $DataUserOut['data_limit'] ? formatBytes($DataUserOut['data_limit']) : $textbotlang['users']['status']['unlimited'];
    #---------------[ RemainingVolume ]--------------#
    $output = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    $RemainingVolume = $DataUserOut['data_limit'] ? formatBytes($output) : $textbotlang['common']['labels']['unlimitedShort'];
    #---------------[ used_traffic ]--------------#
    $usedTrafficGb = $DataUserOut['used_traffic'] ? formatBytes($DataUserOut['used_traffic']) : $textbotlang['users']['status']['notConsumed'];
    #--------------[ day ]---------------#
    $timeDiff = $DataUserOut['expire'] - time();
    if ($timeDiff < 0) {
        $day = 0;
    } else {
        $day = "";
        $timemonth = floor($timeDiff / 2592000);
        if ($timemonth > 0) {
            $day .= $timemonth . $textbotlang['users']['status']['month'];
            $timeDiffday = $timeDiff - (2592000 * $timemonth);
        } else {
            $timeDiffday = $timeDiff;
        }
        $timereminday = floor($timeDiffday / 86400);
        if ($timereminday > 0) {
            $day .= $timereminday . $textbotlang['users']['status']['day'];
        }
        $timehoures = intval(($timeDiffday - ($timereminday * 86400)) / 3600);
        if ($timehoures > 0) {
            $day .= $timehoures . $textbotlang['users']['status']['hour'];
        }
        $timehoursall = $timeDiffday - ($timereminday * 86400);
        $timehoursall = $timehoursall - ($timehoures * 3600);
        $timeminuts = intval($timehoursall / 60);
        if ($timeminuts > 0) {
            $day .= $timeminuts . $textbotlang['users']['status']['min'];
        }
        $day .= $textbotlang['common']['labels']['remainingSuffix'];
    }
    #--------------[ subsupdate ]---------------#
    if ($DataUserOut['sub_updated_at'] !== null) {
        $sub_updated = $DataUserOut['sub_updated_at'];
        $dateTime = new DateTime($sub_updated, new DateTimeZone('UTC'));
        $dateTime->setTimezone(new DateTimeZone('Asia/Tehran'));
        $lastupdate = jdate('Y/m/d H:i:s', $dateTime->getTimestamp());
    }
    #--------------[ Percent ]---------------#
    if ($DataUserOut['data_limit'] != null && $DataUserOut['used_traffic'] != null) {
        $Percent = ($DataUserOut['data_limit'] - $DataUserOut['used_traffic']) * 100 / $DataUserOut['data_limit'];
    } else {
        $Percent = "100";
    }
    if ($Percent < 0)
        $Percent = -($Percent);
    $Percent = round($Percent, 2);
    $keyboardsetting = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => 'backorder'],
            ]
        ]
    ]);
    if ($marzban['type'] == "ibsng" || $marzban['type'] == "mikrotik") {
        $userpassword = strtr($textbotlang['users']['status']['servicePassword'], ['{subscription_url}' => $DataUserOut['subscription_url']]);
    } else {
        $userpassword = "";
    }
    if ($marzban['type'] == "Manualsale") {
        $userinfo = select("manualsell", "*", "username", $nameloc['username'], "select");
        $textinfo = sprintf($textbotlang['users']['status']['infoBasic'], $status_var, $DataUserOut['username'], $nameloc['id_invoice'], $userinfo['contentrecord']);
        if ($user['step'] == "getuseragnetservice") {
            sendmessage($from_id, $textinfo, $keyboardsetting, 'html');
        } elseif ($datain == "productcheckdata") {
            deletemessage($from_id, $message_id);
            sendmessage($from_id, $textinfo, $keyboardsetting, 'html');
        } else {
            Editmessagetext($from_id, $message_id, $textinfo, $keyboardsetting);
        }
        return;
    }
    $nameconfig = "";
    if ($nameloc['note'] != null) {
        $nameconfig = strtr($textbotlang['users']['status']['configNote'], ['{note}' => $nameloc['note']]);
    }
    $stmt = $pdo->prepare("SELECT value FROM service_other WHERE username = :username AND type = 'extend_user' AND status = 'paid' ORDER BY time DESC");
    $stmt->execute([
        ':username' => $nameloc['username'],
    ]);
    if ($stmt->rowCount() != 0) {
        $service_other = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!($service_other == false || !(is_string($service_other['value']) && is_array(json_decode($service_other['value'], true))))) {
            $service_other = json_decode($service_other['value'], true);
            $codeproduct = select("product", "*", "code_product", $service_other['code_product'], "select");
            if ($codeproduct != false) {
                $nameloc['name_product'] = $codeproduct['name_product'];
                $nameloc['Volume'] = $codeproduct['Volume_constraint'];
                $nameloc['Service_time'] = $codeproduct['Service_time'];
            }
        }
    }
    #-----------------------------#
    $statustimeextra = config_get('shop', "statustimeextra");
    $marzbanstatusextra = config_get('shop', "statusextra");
    $statusdisorder = config_get('shop', "statusdisorder");
    $statuschangeservice = config_get('shop', "statuschangeservice");
    $statusshowconfig = config_get('shop', "configshow");
    $statusremoveserveice = config_get('shop', "backserviecstatus");
    if (!in_array($status, ["active", "on_hold", "disabled", "Unknown"])) {
        $textinfo = sprintf($textbotlang['users']['status']['infoDetailed'], $status_var, $DataUserOut['username'], $nameloc['Service_location'], $nameloc['name_product'], $lastonline, $LastTraffic, $usedTrafficGb, $RemainingVolume, $Percent, $expirationDate, $day, $nameconfig);

        $keyboardsetting = [
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['extend']['title'], 'callback_data' => 'extend_' . $username],
                    ['text' => $textbotlang['users']['extraVolume']['sellextra'], 'callback_data' => 'Extra_volume_' . $username],
                ],
                [
                    ['text' => $textbotlang['keyboard']['deleteService'], 'callback_data' => 'removeauto-' . $username],
                    ['text' => $textbotlang['users']['extraTime']['title'], 'callback_data' => 'Extra_time_' . $username],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => 'backorder'],
                ]
            ]
        ];
        if ($marzban['type'] == "ibsng" || $marzban['type'] == "mikrotik") {
            unset($keyboardsetting['inline_keyboard'][1][1]);
            unset($keyboardsetting['inline_keyboard'][0]);
        }
        if ($statustimeextra == "offtimeextraa")
            unset($keyboardsetting['inline_keyboard'][1][1]);
        if ($marzbanstatusextra == "offextra")
            unset($keyboardsetting['inline_keyboard'][0][1]);
        $keyboardsetting['inline_keyboard'] = array_values($keyboardsetting['inline_keyboard']);
        $keyboardsetting = json_encode($keyboardsetting);
    } else {
        $marzbancount = select("marzban_panel", "*", "status", "active", "count");
        if ($DataUserOut['status'] == "active") {
            $namestatus = $textbotlang['users']['status']['btnTurnOff'];
        } else {
            $namestatus = $textbotlang['users']['status']['btnTurnOn'];
        }
        $keyboarddate = array(
            'updateinfo' => array(
                'text' => $textbotlang['keyboard']['refreshInfo'],
                'callback_data' => "updateproduct_"
            ),
            'linksub' => array(
                'text' => $textbotlang['users']['status']['linksub'],
                'callback_data' => "subscriptionurl_"
            ),
            'config' => array(
                'text' => $textbotlang['users']['status']['config'],
                'callback_data' => "config_"
            ),
            'extend' => array(
                'text' => $textbotlang['users']['extend']['title'],
                'callback_data' => "extend_"
            ),
            'changelink' => array(
                'text' => $textbotlang['users']['changeLink']['btnTitle'],
                'callback_data' => "changelink_"
            ),
            'removeservice' => array(
                'text' => $textbotlang['users']['status']['removeservice'],
                'callback_data' => "removeserviceuser_"
            ),
            'changenameconfig' => array(
                'text' => $textbotlang['users']['status']['btnEditNote'],
                'callback_data' => "changenote_"
            ),
            'Extra_volume' => array(
                'text' => $textbotlang['users']['extraVolume']['sellextra'],
                'callback_data' => "Extra_volume_"
            ),
            'Extra_time' => array(
                'text' => $textbotlang['users']['extraTime']['title'],
                'callback_data' => "Extra_time_"
            ),
            'changestatus' => array(
                'text' => $namestatus,
                'callback_data' => "changestatus_"
            ),
            'transfor' => array(
                'text' => $textbotlang['users']['transfer']['title'],
                'callback_data' => "transfer_"
            ),
            'change-location' => array(
                'text' => $textbotlang['users']['changeLocation']['title'],
                'callback_data' => "changeloc_"
            ),
            'ekhtelal' => array(
                'text' => $textbotlang['keyboard']['sendDisruptionReport'],
                'callback_data' => "disorder-"
            )
        );
        if (function_exists('bot_invoice_allows_change_location') && !bot_invoice_allows_change_location($pdo, $nameloc)['allowed']) {
            unset($keyboarddate['change-location']);
        }
        if ($nameloc['name_product'] == $textbotlang['common']['labels']['testService1']) {
            unset($keyboarddate['transfor']);
            unset($keyboarddate['Extra_time']);
            unset($keyboarddate['removeservice']);
        }
        if ($marzban['type'] == "ibsng" || $marzban['type'] == "mikrotik") {
            unset($keyboarddate['linksub']);
            unset($keyboarddate['config']);
            unset($keyboarddate['extend']);
            unset($keyboarddate['changestatus']);
            unset($keyboarddate['change-location']);
            unset($keyboarddate['changelink']);
            unset($keyboarddate['Extra_volume']);
            unset($keyboarddate['Extra_time']);
        }
        if ($marzban['type'] == "WGDashboard") {
            unset($keyboarddate['config']);
            unset($keyboarddate['changestatus']);
            unset($keyboarddate['change-location']);
            unset($keyboarddate['changelink']);
        }
        if ($marzban['status_extend'] == "off_extend") {
            unset($keyboarddate['Extra_time']);
            unset($keyboarddate['Extra_volume']);
            unset($keyboarddate['extend']);
        }
        if ($statusremoveserveice == "off")
            unset($keyboarddate['removeservice']);
        if ($statusshowconfig == "offconfig")
            unset($keyboarddate['config']);
        if ($marzban['type'] == "hiddify") {
            unset($keyboarddate['changelink']);
            unset($keyboarddate['changestatus']);
            unset($keyboarddate['config']);
        }
        if ($statusdisorder == "offdisorder")
            unset($keyboarddate['ekhtelal']);
        if ($nameloc['Service_time'] == "0")
            unset($keyboarddate['Extra_time']);
        if ($nameloc['Volume'] == "0") {
            unset($keyboarddate['Extra_volume']);
            unset($keyboarddate['Extra_time']);
        }
        if ($statuschangeservice == "offstatus")
            unset($keyboarddate['changestatus']);
        if ($setting['statusnamecustom'] == 'offnamecustom')
            unset($keyboarddate['changenameconfig']);
        if ($marzbancount == 1)
            unset($keyboarddate['change-location']);
        if ($marzban['changeloc'] == "offchangeloc")
            unset($keyboarddate['change-location']);
        if ($statustimeextra == "offtimeextraa")
            unset($keyboarddate['Extra_time']);
        if ($marzbanstatusextra == "offextra")
            unset($keyboarddate['Extra_volume']);
        $tempArray = [];
        $keyboardsetting = ['inline_keyboard' => []];
        foreach ($keyboarddate as $keyboardtext) {
            $cbPrefix = (string) ($keyboardtext['callback_data'] ?? '');
            if ($cbPrefix === 'config_' && isset($marzban['show_config_btn']) && (int) $marzban['show_config_btn'] === 0) {
                continue;
            }
            if ($cbPrefix === 'subscriptionurl_' && isset($marzban['show_sub_btn']) && (int) $marzban['show_sub_btn'] === 0) {
                continue;
            }
            if ($cbPrefix === 'changestatus_' && (string) ($setting['hide_stop_service_btn'] ?? '0') === '1') {
                continue;
            }
            $tempArray[] = ['text' => $keyboardtext['text'], 'callback_data' => $keyboardtext['callback_data'] . $username];
            if (count($tempArray) == 2 or $keyboardtext['text'] == $textbotlang['users']['status']['btnRefresh']) {
                $keyboardsetting['inline_keyboard'][] = $tempArray;
                $tempArray = [];
            }
        }
        if (count($tempArray) > 0) {
            $keyboardsetting['inline_keyboard'][] = $tempArray;
        }
        if (is_file(__DIR__ . '/core/UserBotHub.php') && !empty($nameloc['id_invoice'])) {
            require_once __DIR__ . '/core/UserBotHub.php';
            $hubTx = user_hub_texts((string) ($user['lang'] ?? 'fa'));
            $devOn = bot_feature_enabled('feature_device_panic', true);
            $arOn = bot_feature_enabled('auto_renew_enabled', true);
            $hubActionRow = [];
            if ($devOn) {
                $hubActionRow[] = ['text' => $hubTx['btn_devices'], 'callback_data' => 'service_devices_' . $nameloc['id_invoice']];
            }
            if ($arOn) {
                $arLabel = !empty($nameloc['auto_renew']) ? $hubTx['btn_ar_on'] : $hubTx['btn_ar_off'];
                $hubActionRow[] = ['text' => $arLabel, 'callback_data' => 'toggle_autorenew_' . $nameloc['id_invoice']];
            }
            if (!empty($hubActionRow)) {
                $keyboardsetting['inline_keyboard'][] = $hubActionRow;
            }
            if ($devOn && !in_array((string) ($marzban['type'] ?? ''), ['ibsng', 'mikrotik', 'WGDashboard', 'hiddify'], true)) {
                $keyboardsetting['inline_keyboard'][] = [
                    ['text' => $hubTx['btn_panic'], 'callback_data' => 'panic_reset_' . $nameloc['id_invoice']],
                ];
            }
        }
        if (!empty($nameloc['id_invoice']) && in_array((string) ($nameloc['Status'] ?? ''), ['active', 'send_on_hold'], true)) {
            require_once __DIR__ . '/core/DelightI18n.php';
            $uLangSvc = (string) ($user['lang'] ?? 'fa');
            $delightRow = [];
            if (bot_feature_enabled('feature_volume_forecast', true)) {
                $delightRow[] = ['text' => delight_t('btn_recap', $uLangSvc), 'callback_data' => 'svc_recap_' . $nameloc['id_invoice'], 'style' => 'primary'];
            }
            if (bot_feature_enabled('feature_gift_card', true)) {
                $delightRow[] = ['text' => delight_t('btn_gift_card', $uLangSvc), 'callback_data' => 'gift_card_' . $nameloc['id_invoice'], 'style' => 'success'];
            }
            if (!empty($delightRow)) {
                $keyboardsetting['inline_keyboard'][] = $delightRow;
            }

            $extraToolsRow = [];
            if (bot_feature_enabled('feature_travel_freeze', true) && (int) ($nameloc['Service_time'] ?? 0) > 0) {
                $isFrozenNow = (int) ($nameloc['frozen_until'] ?? 0) > time();
                $extraToolsRow[] = $isFrozenNow
                    ? ['text' => delight_t('btn_unfreeze', $uLangSvc), 'callback_data' => 'unfreeze_svc_' . $nameloc['id_invoice'], 'style' => 'success']
                    : ['text' => delight_t('btn_freeze', $uLangSvc), 'callback_data' => 'freeze_menu_' . $nameloc['id_invoice'], 'style' => 'primary'];
            }
            $fpMinGbCfg = max(10.0, (float) config_get('setting', 'family_pool_min_gb', '50'));
            if (bot_feature_enabled('feature_family_pool', true) && (float) ($nameloc['Volume'] ?? 0) >= $fpMinGbCfg) {
                $extraToolsRow[] = ['text' => delight_t('btn_family_pool', $uLangSvc), 'callback_data' => 'fp_menu_' . $nameloc['id_invoice'], 'style' => 'primary'];
            }
            if (!empty($extraToolsRow)) {
                $keyboardsetting['inline_keyboard'][] = $extraToolsRow;
            }

            if (is_file(__DIR__ . '/core/ServiceConverter.php') && (int) ($nameloc['price_product'] ?? 0) > 0) {
                require_once __DIR__ . '/core/ServiceConverter.php';
                if (service_converter_settings()['enabled']) {
                    $convBtnLbl = match ((string) ($user['lang'] ?? 'fa')) {
                        'en' => '🔄 Convert Service',
                        'ar' => '🔄 تحويل الخدمة',
                        'ru' => '🔄 Конвертировать сервис',
                        'zh' => '🔄 转换套餐',
                        default => '🔄 تبدیل سرویس به پلن دیگر',
                    };
                    $keyboardsetting['inline_keyboard'][] = [
                        ['text' => $convBtnLbl, 'callback_data' => 'conv_start_' . $nameloc['id_invoice'], 'style' => 'primary'],
                    ];
                }
            }
            $keyboardsetting['inline_keyboard'][] = [
                ['text' => bot_t('btn_req_refund', $user['lang'] ?? 'fa'), 'callback_data' => 'req_refund_' . $nameloc['id_invoice'], 'style' => 'danger'],
            ];
        }
        $keyboardsetting['inline_keyboard'][] = [['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => 'backorder']];
        $keyboardsetting = json_encode($keyboardsetting);
        if ($DataUserOut['sub_updated_at'] !== null) {
            $textconnect = sprintf($textbotlang['users']['status']['connectionInfo'], $lastonline, $lastupdate, $DataUserOut['sub_last_user_agent']);
        } elseif ($marzban['type'] == "WGDashboard") {
            $textconnect = "";
        } else {
            $textconnect = strtr($textbotlang['users']['status']['lastOnline'], ['{lastonline}' => $lastonline]);
        }
        $textinfo = sprintf($textbotlang['users']['status']['infoFull'], $status_var, $DataUserOut['username'], $userpassword, $nameconfig, $nameloc['Service_location'], $nameloc['name_product'], $LastTraffic, $usedTrafficGb, $RemainingVolume, $Percent, $expirationDate, $day, $textconnect);
        if (bot_feature_enabled('feature_device_panic', true) && is_file(__DIR__ . '/core/UserBotHub.php')) {
            require_once __DIR__ . '/core/UserBotHub.php';
            $textinfo .= user_hub_last_device_line($pdo, (string) $username, is_array($DataUserOut) ? $DataUserOut : [], (string) ($user['lang'] ?? 'fa'));
        }
        if (bot_feature_enabled('feature_volume_forecast', true) && is_file(__DIR__ . '/core/CustomerDelightService.php') && is_array($DataUserOut)) {
            require_once __DIR__ . '/core/CustomerDelightService.php';
            $fc = delight_volume_forecast($pdo, $nameloc, $DataUserOut, (string) ($user['lang'] ?? 'fa'));
            if (is_array($fc) && !empty($fc['line'])) {
                $textinfo .= $fc['line'];
            }
        }
    }
    if ($user['step'] == "getuseragnetservice") {
        sendmessage($from_id, $textinfo, $keyboardsetting, 'html');
    } elseif ($datain == "productcheckdata") {
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textinfo, $keyboardsetting, 'html');
    } else {
        Editmessagetext($from_id, $message_id, $textinfo, $keyboardsetting);
    }
    step('home', $from_id);
    return;
} elseif (preg_match('/subscriptionurl_(\w+)/', $datain, $dataget) || strpos($text, "/sub ") !== false) {
    if (!empty($text) && $text[0] == "/") {
        $id_invoice = explode(' ', $text)[1];
        $nameloc = select("invoice", "*", "username", $id_invoice, "select");
        if (!$nameloc || $nameloc['id_user'] != $from_id) {
            $nameloc = false;
        }
    } else {
        $id_invoice = $dataget[1];
        $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
        if ($nameloc && $nameloc['id_user'] != $from_id) {
            $nameloc = false;
        }
    }
    if ($nameloc == false)
        return;
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $subscriptionurl = $DataUserOut['subscription_url'];
    if ($marzban_list_get['type'] == "WGDashboard") {
        $textsub = $textbotlang['users']['status']['subscriptionFile'];
        $bakinfos = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "productcheckdata"],
                ]
            ]
        ]);
        update("user", "Processing_value", $nameloc['username'], "id", $from_id);
        $subscriptionurl = $DataUserOut['subscription_url'];
        $urlimage = qrTempPath("{$marzban_list_get['inboundid']}_{$nameloc['username']}.conf");
        file_put_contents($urlimage, $subscriptionurl);
        telegram('senddocument', [
            'chat_id' => $from_id,
            'document' => new CURLFile($urlimage),
            'reply_markup' => $bakinfos,
            'caption' => $textsub,
            'parse_mode' => "HTML",
        ]);
        unlink($urlimage);
    } else {
        $textsub = "
{$textbotlang['users']['status']['linksub']}
           
<code>$subscriptionurl</code>";
        if (!empty($marzban_list_get['sub_domain_2']) && !empty($subscriptionurl)) {
            $altBase = rtrim((string) $marzban_list_get['sub_domain_2'], '/');
            $parsedSub = parse_url((string) $subscriptionurl);
            $subPath = ($parsedSub['path'] ?? '') . (!empty($parsedSub['query']) ? ('?' . $parsedSub['query']) : '');
            if ($subPath !== '') {
                $textsub .= "\n\n" . bot_t('alt_sub_link', $user['lang'] ?? 'fa') . "\n<code>" . htmlspecialchars($altBase . $subPath, ENT_QUOTES, 'UTF-8') . "</code>";
            }
        }
        $bakinfos = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "productcheckdata"],
                ]
            ]
        ]);
        update("user", "Processing_value", $nameloc['username'], "id", $from_id);
        $subscriptionurl = $DataUserOut['subscription_url'];
        $randomString = bin2hex(random_bytes(3));
        $urlimage = qrTempPath("$from_id$randomString.png");
        $qrCode = createqrcode($subscriptionurl);
        if ($qrCode === null || @file_put_contents($urlimage, $qrCode->getString()) === false) {
            sendmessage($from_id, $textsub, $bakinfos, 'HTML');
            return;
        }
        addBackgroundImage($urlimage, $qrCode, 'images.jpg');
        telegram('sendphoto', [
            'chat_id' => $from_id,
            'photo' => new CURLFile($urlimage),
            'reply_markup' => $bakinfos,
            'caption' => $textsub,
            'parse_mode' => "HTML",
        ]);
        @unlink($urlimage);
    }
} elseif (preg_match('/^req_refund_(\w+)$/', (string) $datain, $rm)) {
    $id_invoice = $rm[1];
    $uLang = (string) ($user['lang'] ?? 'fa');
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || (string) $nameloc['id_user'] !== (string) $from_id || (string) ($nameloc['Status'] ?? '') !== 'active') {
        sendmessage($from_id, bot_t('refund_inactive', $uLang), null, 'HTML');
        return;
    }
    $priceFmt = number_format((int) ($nameloc['price_product'] ?? 0)) . ' ' . ($textbotlang['common']['labels']['toman'] ?? '');
    $confirmKb = json_encode([
        'inline_keyboard' => [
            [['text' => bot_t('refund_confirm_btn', $uLang), 'callback_data' => 'req_refund_send_' . $id_invoice, 'style' => 'danger']],
            [['text' => bot_t('refund_cancel_btn', $uLang), 'callback_data' => 'product_' . $id_invoice, 'style' => 'primary']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $confirmTxt = bot_t('refund_confirm_msg', $uLang, [
        'user' => htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8'),
        'plan' => htmlspecialchars((string) $nameloc['name_product'], ENT_QUOTES, 'UTF-8'),
        'price' => $priceFmt,
    ]);
    Editmessagetext($from_id, $message_id, $confirmTxt, $confirmKb);
    return;
} elseif (preg_match('/^req_refund_send_(\w+)$/', (string) $datain, $rm)) {
    $id_invoice = $rm[1];
    $uLang = (string) ($user['lang'] ?? 'fa');
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || (string) $nameloc['id_user'] !== (string) $from_id || (string) ($nameloc['Status'] ?? '') !== 'active') {
        sendmessage($from_id, bot_t('refund_inactive', $uLang), null, 'HTML');
        return;
    }
    $priceFmt = number_format((int) ($nameloc['price_product'] ?? 0));
    $admKb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '✅ تایید درخواست حذف', 'callback_data' => 'refund_adm_approve_' . $id_invoice, 'style' => 'success'],
                ['text' => '❌ رد درخواست', 'callback_data' => 'refund_adm_reject_' . $id_invoice, 'style' => 'danger'],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $reqTxt = "🗑 <b>درخواست جدید حذف سرویس و بازگشت وجه</b>\n\n"
        . "👤 کاربر: <code>" . htmlspecialchars((string) $from_id, ENT_QUOTES, 'UTF-8') . "</code> (@" . htmlspecialchars((string) ($username ?: '-'), ENT_QUOTES, 'UTF-8') . ")\n"
        . "🧾 شناسه فاکتور: <code>" . htmlspecialchars((string) $id_invoice, ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "🔑 نام سرویس: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "📦 محصول: " . htmlspecialchars((string) $nameloc['name_product'], ENT_QUOTES, 'UTF-8') . "\n"
        . "💰 مبلغ پرداختی: <b>{$priceFmt} تومان</b>\n\n"
        . "پس از تایید درخواست، می‌توانید مبلغ بازگشتی به کیف پول کاربر را مشخص کنید:";
    $sentToGroup = false;
    if (!empty($setting['Channel_Report'])) {
        $gRes = telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => config_get('topic', 'otherservice') ?: config_get('topic', 'paymentreport'),
            'text' => $reqTxt,
            'reply_markup' => $admKb,
            'parse_mode' => 'HTML',
        ]);
        $sentToGroup = is_array($gRes) && !empty($gRes['ok']);
    }
    if (!$sentToGroup) {
        foreach ($admin_ids as $id_admin) {
            sendmessage($id_admin, $reqTxt, $admKb, 'HTML');
        }
    }
    Editmessagetext(
        $from_id,
        $message_id,
        bot_t('refund_sent', $uLang, ['user' => htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8')]),
        json_encode(['inline_keyboard' => [[['text' => bot_t('refund_back_services', $uLang), 'callback_data' => 'backorder', 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE)
    );
    return;
} elseif (preg_match('/^refund_adm_reject_(\w+)$/', (string) $datain, $rm)) {
    if (!admin_is_super($pdo, $from_id)) {
        return;
    }
    $id_invoice = $rm[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    $targetChat = $chat_id ?: $from_id;
    Editmessagetext($targetChat, $message_id, "❌ درخواست حذف و بازگشت وجه فاکتور <code>" . htmlspecialchars((string) $id_invoice, ENT_QUOTES, 'UTF-8') . "</code> توسط ادمین رد شد.", null);
    if ($nameloc && !empty($nameloc['id_user'])) {
        $ownerRow = select("user", "lang", "id", $nameloc['id_user'], "select");
        $ownerLang = (string) ($ownerRow['lang'] ?? 'fa');
        sendmessage($nameloc['id_user'], bot_t('refund_rejected_user', $ownerLang, ['user' => htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8')]), null, 'HTML');
    }
    return;
} elseif (preg_match('/^refund_adm_approve_(\w+)$/', (string) $datain, $rm)) {
    if (!admin_is_super($pdo, $from_id)) {
        return;
    }
    $id_invoice = $rm[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc) {
        return;
    }
    $price = (int) ($nameloc['price_product'] ?? 0);
    $priceFmt = number_format($price);
    $choiceKb = json_encode([
        'inline_keyboard' => [
            [['text' => "💰 بازگشت کامل مبلغ ({$priceFmt} تومان)", 'callback_data' => 'refund_exec_full_' . $id_invoice, 'style' => 'success']],
            [['text' => '✏️ وارد کردن مبلغ دلخواه برای بازگشت', 'callback_data' => 'refund_exec_custom_' . $id_invoice, 'style' => 'primary']],
            [['text' => '🗑 حذف سرویس بدون بازگشت وجه (۰ تومان)', 'callback_data' => 'refund_exec_zero_' . $id_invoice, 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $targetChat = $chat_id ?: $from_id;
    $choiceTxt = "✅ <b>درخواست حذف تایید شد — انتخاب نحوه بازگشت وجه</b>\n\n"
        . "🧾 فاکتور: <code>" . htmlspecialchars((string) $id_invoice, ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "🔑 سرویس: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "👤 کاربر: <code>" . htmlspecialchars((string) $nameloc['id_user'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "💰 مبلغ پرداختی: <b>{$priceFmt} تومان</b>\n\n"
        . "لطفاً مشخص کنید چه مبلغی به کیف پول کاربر بازگردد:";
    Editmessagetext($targetChat, $message_id, $choiceTxt, $choiceKb);
    return;
} elseif (preg_match('/^refund_exec_(full|zero)_(\w+)$/', (string) $datain, $rm)) {
    if (!admin_is_super($pdo, $from_id)) {
        return;
    }
    $mode = $rm[1];
    $id_invoice = $rm[2];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    $targetChat = $chat_id ?: $from_id;
    if (!$nameloc || (string) ($nameloc['Status'] ?? '') === 'removebyuser') {
        Editmessagetext($targetChat, $message_id, "⚠️ این سرویس قبلاً حذف و تسویه شده است.", null);
        return;
    }
    $ManagePanel->RemoveUser($nameloc['Service_location'], $nameloc['username']);
    update('invoice', 'Status', 'removebyuser', 'id_invoice', $id_invoice);
    $refundAmt = ($mode === 'full') ? max(0, (int) ($nameloc['price_product'] ?? 0)) : 0;
    if ($refundAmt > 0) {
        addBalance($nameloc['id_user'], $refundAmt);
    }
    $amtFmt = number_format($refundAmt);
    Editmessagetext($targetChat, $message_id, "✅ <b>انجام شد!</b>\n🔑 سرویس <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code> حذف شد.\n💰 مبلغ <b>{$amtFmt} تومان</b> به کیف پول کاربر <code>" . htmlspecialchars((string) $nameloc['id_user'], ENT_QUOTES, 'UTF-8') . "</code> واریز شد.", null);
    $ownerRow = select("user", "lang", "id", $nameloc['id_user'], "select");
    $ownerLang = (string) ($ownerRow['lang'] ?? 'fa');
    $userMsg = bot_t('refund_done_user', $ownerLang, ['user' => htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8')])
        . ($refundAmt > 0 ? bot_t('refund_done_user_amt', $ownerLang, ['amount' => $amtFmt]) : '');
    sendmessage($nameloc['id_user'], $userMsg, null, 'HTML');
    return;
} elseif (preg_match('/^refund_exec_custom_(\w+)$/', (string) $datain, $rm)) {
    if (!admin_is_super($pdo, $from_id)) {
        return;
    }
    $id_invoice = $rm[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || (string) ($nameloc['Status'] ?? '') === 'removebyuser') {
        return;
    }
    update("user", "Processing_value", $id_invoice, "id", $from_id);
    step('admin_refund_custom_amount', $from_id);
    if (!empty($callback_query_id)) {
        telegram('answerCallbackQuery', [
            'callback_query_id' => $callback_query_id,
            'text' => 'مبلغ دلخواه (به تومان) را در پی‌وی ربات ارسال کنید.',
            'show_alert' => true,
        ]);
    }
    $priceFmt = number_format((int) ($nameloc['price_product'] ?? 0));
    sendmessage($from_id, "✏️ <b>مبلغ بازگشت وجه دلخواه</b>\n\n🔑 سرویس: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n💰 مبلغ پرداختی کاربر: <b>{$priceFmt} تومان</b>\n\nلطفاً مبلغی که می‌خواهید به کیف پول کاربر برگردد را به <b>تومان</b> (فقط عدد) ارسال کنید:", null, 'HTML');
    return;
} elseif ($user['step'] === 'admin_refund_custom_amount' && admin_is_super($pdo, $from_id)) {
    $cleanAmt = strtr(trim((string) $text), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',','=>'',' '=>'']);
    if (!ctype_digit($cleanAmt)) {
        sendmessage($from_id, '❌ لطفاً فقط عدد معتبر به تومان وارد کنید (مثلاً 120000).', null, 'HTML');
        return;
    }
    $refundAmt = (int) $cleanAmt;
    $id_invoice = (string) ($user['Processing_value'] ?? '');
    step('home', $from_id);
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || (string) ($nameloc['Status'] ?? '') === 'removebyuser') {
        sendmessage($from_id, '⚠️ این سرویس قبلاً حذف شده یا یافت نشد.', null, 'HTML');
        return;
    }
    $ManagePanel->RemoveUser($nameloc['Service_location'], $nameloc['username']);
    update('invoice', 'Status', 'removebyuser', 'id_invoice', $id_invoice);
    if ($refundAmt > 0) {
        addBalance($nameloc['id_user'], $refundAmt);
    }
    $amtFmt = number_format($refundAmt);
    $doneMsg = "✅ <b>حذف و بازگشت وجه دلخواه انجام شد!</b>\n🔑 سرویس: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n👤 کاربر: <code>" . htmlspecialchars((string) $nameloc['id_user'], ENT_QUOTES, 'UTF-8') . "</code>\n💰 مبلغ واریزشده به کیف پول: <b>{$amtFmt} تومان</b>";
    sendmessage($from_id, $doneMsg, null, 'HTML');
    if (!empty($setting['Channel_Report'])) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => config_get('topic', 'otherservice') ?: config_get('topic', 'paymentreport'),
            'text' => $doneMsg,
            'parse_mode' => 'HTML',
        ]);
    }
    $ownerRowCustom = select("user", "lang", "id", $nameloc['id_user'], "select");
    $ownerLangCustom = (string) ($ownerRowCustom['lang'] ?? 'fa');
    $userCustomMsg = bot_t('refund_done_user', $ownerLangCustom, ['user' => htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8')])
        . ($refundAmt > 0 ? bot_t('refund_done_user_amt', $ownerLangCustom, ['amount' => $amtFmt]) : '');
    sendmessage($nameloc['id_user'], $userCustomMsg, null, 'HTML');
    return;
} elseif (preg_match('/removeauto-(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || $nameloc['id_user'] != $from_id) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $ManagePanel->RemoveUser($nameloc['Service_location'], $nameloc['username']);
    update('invoice', 'status', 'removebyuser', 'id_invoice', $id_invoice);
    $tetremove = sprintf($textbotlang['Admin']['reportgroup']['userDeletedService'], $nameloc['username']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => $tetremove,
            'parse_mode' => "HTML"
        ]);
    }
    sendmessage($from_id, $textbotlang['users']['status']['deletedSuccess'], null, 'html');
} elseif (preg_match('/config_(\w+)/', $datain, $dataget) || strpos($text, "/link ") !== false) {
    if (!empty($text) && $text[0] == "/") {
        $id_invoice = explode(' ', $text)[1];
        $nameloc = select("invoice", "*", "username", $id_invoice, "select");
        if (!$nameloc || $nameloc['id_user'] != $from_id) {
            $nameloc = false;
        }
    } else {
        $id_invoice = $dataget[1];
        $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
        if ($nameloc && $nameloc['id_user'] != $from_id && !in_array($from_id, $admin_ids)) {
            $nameloc = false;
        }
    }
    if ($nameloc == false) {
        sendmessage($from_id, $textbotlang['users']['status']['userNotFound'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    if (!is_array($DataUserOut['links'])) {
        sendmessage($from_id, $textbotlang['users']['status']['configReadError'], null, 'html');
        return;
    }
    sendWireguardFiles($from_id, $DataUserOut['wireguard'] ?? [], $nameloc['username']);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['selectConfig'], keyboard_config($DataUserOut['links'], $nameloc['id_invoice']));
} elseif (preg_match('/configget_(.*)_(.*)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if ($nameloc && $nameloc['id_user'] != $from_id && !in_array($from_id, $admin_ids)) {
        $nameloc = false;
    }
    if ($nameloc == false) {
        sendmessage($from_id, $textbotlang['users']['status']['userNotFound'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "productcheckdata"],
            ]
        ]
    ]);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $config = "";
    if ($dataget[2] == "1520") {
        for ($i = 0; $i < count($DataUserOut['links']); ++$i) {
            $randomString = bin2hex(random_bytes(3));
            $urlimage = qrTempPath("$from_id$randomString.png");
            $qrCode = createqrcode($DataUserOut['links'][$i]);
            if ($qrCode === null || @file_put_contents($urlimage, $qrCode->getString()) === false) {
                sendmessage($from_id, "<code>{$DataUserOut['links'][$i]}</code>", null, 'HTML');
                continue;
            }
            addBackgroundImage($urlimage, $qrCode, 'images.jpg');
            telegram('sendphoto', [
                'chat_id' => $from_id,
                'photo' => new CURLFile($urlimage),
                'caption' => "<code>{$DataUserOut['links'][$i]}</code>",
                'parse_mode' => "HTML",
            ]);
            @unlink($urlimage);
        }
        return;
    }
    $randomString = bin2hex(random_bytes(3));
    $urlimage = qrTempPath("$from_id$randomString.png");
    $qrCode = createqrcode($DataUserOut['links'][$dataget[2]]);
    if ($qrCode === null || @file_put_contents($urlimage, $qrCode->getString()) === false) {
        sendmessage($from_id, "<code>{$DataUserOut['links'][$dataget[2]]}</code>", null, 'HTML');
        return;
    }
    addBackgroundImage($urlimage, $qrCode, 'images.jpg');
    telegram('sendphoto', [
        'chat_id' => $from_id,
        'photo' => new CURLFile($urlimage),
        'caption' => "<code>{$DataUserOut['links'][$dataget[2]]}</code>",
        'parse_mode' => "HTML",
    ]);
    @unlink($urlimage);
} elseif (preg_match('/changestatus_(\w+)/', $datain, $dataget)) {
    $statuschangeservice = config_get('shop', "statuschangeservice");
    if ($statuschangeservice == "offstatus") {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable'], null, 'html');
        return;
    }
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || $nameloc['id_user'] != $from_id) {
        return;
    }
    if ($nameloc['Status'] == "disablebyadmin") {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "on_hold") {
        sendmessage($from_id, $textbotlang['users']['status']['notConnectedCannotChangeStatus'], null, 'html');
        return;
    }
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    if ($DataUserOut['status'] == "active") {
        $confirmdisableaccount = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['btnConfirmDisableAlt'], 'callback_data' => "confirmaccountdisable_" . $id_invoice],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['confirmDisableConfig'], $confirmdisableaccount);
    } else {
        $confirmdisableaccount = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['btnConfirmEnableAlt'], 'callback_data' => "confirmaccountdisable_" . $id_invoice],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['confirmEnableConfig'], $confirmdisableaccount);
    }
} elseif (preg_match('/confirmaccountdisable_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!$nameloc || $nameloc['id_user'] != $from_id) {
        return;
    }
    if (config_get('shop', "statuschangeservice") == "offstatus" || $nameloc['Status'] == "disablebyadmin") {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable'], null, 'html');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    $dataoutput = $ManagePanel->Change_status($nameloc['username'], $nameloc['Service_location']);
    if ($dataoutput['status'] == "Unsuccessful") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['notchanged'], $bakinfos);
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "active") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['activedconfig'], $bakinfos);
    } else {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['disabledconfig'], $bakinfos);
    }
} elseif (preg_match('/extend_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if ($nameloc == false || !invoiceBelongsToUser($nameloc, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    savedata("clear", "id_invoice", $nameloc['id_invoice']);
    $panelKb = extend_panels_keyboard($nameloc, 'extpanel_', 'product_' . $nameloc['id_invoice'], false);
    $panelPrompt = "🔄 <b>تمدید / ارتقای سرویس <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code></b>\n"
        . "🌐 پنل فعلی: <b>" . htmlspecialchars((string) $nameloc['Service_location'], ENT_QUOTES, 'UTF-8') . "</b>\n\n"
        . "پنل یا نوع سرویس مورد نظر خود را انتخاب کنید (در صورت انتخاب پنل جدید، سرویس شما منتقل شده و لینک جدید ارسال می‌شود):";
    Editmessagetext($from_id, $message_id, $panelPrompt, $panelKb);
} elseif (preg_match('/^extpanel_(.+)$/', $datain, $dataget)) {
    $userdate = json_decode((string) ($user['Processing_value'] ?? ''), true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'] ?? '', "select");
    if ($nameloc == false || !invoiceBelongsToUser($nameloc, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $dataget[1], "select");
    if (!$marzban_list_get || ($marzban_list_get['status_extend'] ?? '') == "off_extend") {
        sendmessage($from_id, $textbotlang['users']['extend']['notSupportedPanel'], null, 'html');
        return;
    }
    $targetPanelName = (string) $marzban_list_get['name_panel'];
    savedata("save", "ext_target_panel", $targetPanelName);
    $eextraprice = json_decode((string) ($marzban_list_get['pricecustomvolume'] ?? '[]'), true);
    $custompricevalue = $eextraprice[$user['agent']] ?? 0;
    $mainvolume = json_decode((string) ($marzban_list_get['mainvolume'] ?? '[]'), true);
    $mainvolume = $mainvolume[$user['agent']] ?? 1;
    $maxvolume = json_decode((string) ($marzban_list_get['maxvolume'] ?? '[]'), true);
    $maxvolume = $maxvolume[$user['agent']] ?? 500;
    $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :service_location OR Location = '/all') AND agent = :agent AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'");
    $stmt->execute([
        ':service_location' => $targetPanelName,
        ':agent' => $user['agent'],
    ]);
    $product = $stmt->rowCount();
    if ($product == 0) {
        $textcustom = sprintf($textbotlang['users']['sell']['customVolumePrompt'], $custompricevalue, $mainvolume, $maxvolume);
        sendmessage($from_id, $textcustom, $backuser, 'html');
        deletemessage($from_id, $message_id);
        step('gettimecustomvolomforextend', $from_id);
        return;
    }
    if ($targetPanelName === (string) $nameloc['Service_location'] && ($nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnService'])) {
        $textcustom = sprintf($textbotlang['users']['sell']['customVolumePrompt2'], $custompricevalue, $mainvolume, $maxvolume);
        sendmessage($from_id, $textcustom, $backuser, 'html');
        deletemessage($from_id, $message_id);
        step('gettimecustomvolomforextend', $from_id);
        return;
    }
    if ($setting['statuscategory'] == "offcategory" && $setting['statuscategorygenral'] == "oncategorys") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], KeyboardCategory($targetPanelName, $user['agent'], "extend_" . $nameloc['id_invoice'], "extcategorynames_"));
    } elseif ($setting['statuscategory'] == "offcategory") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], extend_product_keyboard($nameloc, $user, null, null, "extend_" . $nameloc['id_invoice'], $targetPanelName));
    } else {
        $monthkeyboard = keyboardTimeCategory($targetPanelName, $user['agent'], "productextendmonths_", "extend_" . $nameloc['id_invoice'], false, true);
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectDuration'], $monthkeyboard);
    }
} elseif ($user['step'] == "gettimecustomvolomforextend" && empty($datain) && $text !== '') {
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'], "select");
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
    $mainvolume = $mainvolume[$user['agent']];
    $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
    $maxvolume = $maxvolume[$user['agent']];
    $maintime = json_decode($marzban_list_get['maintime'], true);
    $maintime = $maintime[$user['agent']];
    $maxtime = json_decode($marzban_list_get['maxtime'], true);
    $maxtime = $maxtime[$user['agent']];
    if (!ctype_digit($text)) {
        sendmessage($from_id, $textbotlang['common']['invalidVolume'], $backuser, 'HTML');
        return;
    }
    if ($text > intval($maxvolume) || $text < intval($mainvolume)) {
        $texttime = strtr($textbotlang['users']['customSellVolume']['invalidVolume'], ['{mainvolume}' => $mainvolume, '{maxvolume}' => $maxvolume]);
        sendmessage($from_id, $texttime, $backuser, 'HTML');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    savedata("save", "volume", $text);
    $textcustom = sprintf($textbotlang['users']['sell']['customTimePrompt'], $customtimevalueprice, $maintime, $maxtime);
    sendmessage($from_id, $textcustom, $backuser, 'html');
    step('getvolumecustomuserforextend', $from_id);
} elseif (preg_match('/productextendmonths_(\w+)/', $datain, $dataget)) {
    $monthenumber = $dataget[1];
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'], "select");
    $targetPanelName = (string) ($userdate['ext_target_panel'] ?? $nameloc['Service_location']);
    if ($setting['statuscategorygenral'] == "oncategorys") {
        savedata("save", "extmonth", $monthenumber);
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], KeyboardCategory($targetPanelName, $user['agent'], "extend_" . $nameloc['id_invoice'], "extcategorynames_"));
        return;
    }
    Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], extend_product_keyboard($nameloc, $user, null, $monthenumber, "extend_" . $nameloc['id_invoice'], $targetPanelName));
} elseif (preg_match('/^serviceextendselect_(.*)/', $datain, $dataget) || ($user['step'] == "getvolumecustomuserforextend" && empty($datain) && $text !== '') || $datain == "exntedagei") {
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'], "select");
    $targetPanelName = ($datain === "exntedagei") ? (string) $nameloc['Service_location'] : (string) ($userdate['ext_target_panel'] ?? $nameloc['Service_location']);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $targetPanelName, "select");
    if ($user['step'] == "getvolumecustomuserforextend") {
        if (!ctype_digit($text)) {
            sendmessage($from_id, $textbotlang['common']['invalidTime'], $backuser, 'HTML');
            return;
        }
        $maintime = json_decode($marzban_list_get['maintime'], true);
        $maintime = $maintime[$user['agent']];
        $maxtime = json_decode($marzban_list_get['maxtime'], true);
        $maxtime = $maxtime[$user['agent']];
        if (intval($text) > intval($maxtime) || intval($text) < intval($maintime)) {
            $texttime = strtr($textbotlang['users']['customSellVolume']['invalidTimeRange'], ['{maintime}' => $maintime, '{maxtime}' => $maxtime]);
            sendmessage($from_id, $texttime, $backuser, 'HTML');
            return;
        }
    } elseif ($datain == "exntedagei") {
        $stmt = $pdo->prepare("SELECT value FROM service_other WHERE username = :username AND type = 'extend_user' AND status = 'paid' ORDER BY time DESC");
        $stmt->execute([
            ':username' => $nameloc['username'],
        ]);
        if ($stmt->rowCount() == 0) {
            $codeproduct = select("product", "*", "name_product", $nameloc['name_product']);
        } else {
            $service_other = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($service_other == false || !(is_string($service_other['value']) && is_array(json_decode($service_other['value'], true)))) {
                sendmessage($from_id, $textbotlang['users']['extend']['planNotAvailable'], $keyboard, 'HTML');
                return;
            }
            $service_other = json_decode($service_other['value'], true);
            $codeproduct = select("product", "code_product", "code_product", $service_other['code_product'], "select");
        }
        if ($codeproduct == false) {
            sendmessage($from_id, $textbotlang['users']['extend']['planNotAvailable'], $keyboard, 'HTML');
            return;
        }
        $codeproduct = $codeproduct['code_product'];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    } else {
        $codeproduct = $dataget[1];
    }
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    if ($user['step'] == "getvolumecustomuserforextend") {
        $product['name_product'] = $nameloc['name_product'];
        $product['code_product'] = "customvolume";
        $product['note'] = "";
        $product['price_product'] = (intval($userdate['volume']) * $custompricevalue) + ($text * $customtimevalueprice);
        $product['Service_time'] = $text;
        $product['Volume_constraint'] = $userdate['volume'];
        step("home", $from_id);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :service_location OR Location = '/all') AND agent = :agent AND code_product = :code_product AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'");
        $stmt->execute([
            ':service_location' => $targetPanelName,
            ':agent' => $user['agent'],
            ':code_product' => $codeproduct,
        ]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if ($product == false) {
        sendmessage($from_id, $textbotlang['users']['extend']['restartError'], $keyboard, 'HTML');
        return;
    }
    savedata("save", "time", $product['Service_time']);
    savedata("save", "data_limit", $product['Volume_constraint']);
    savedata("save", "price_product", $product['price_product']);
    savedata("save", "code_product", $product['code_product']);
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extend']['confirm'], 'callback_data' => "confirmserivce"],
                ['text' => $textbotlang['users']['extend']['discount'], 'callback_data' => "discountextend"],
            ],
            [
                ['text' => $textbotlang['users']['backbtn'], 'callback_data' => "backuser"]
            ]
        ]
    ]);
    if (intval($user['pricediscount']) != 0) {
        $result = ($product['price_product'] * $user['pricediscount']) / 100;
        $pricelastextend = number_format(round($product['price_product'] - $result, 0));
    } else {
        $pricelastextend = $product['price_product'];
    }
    $volFmtExt = formatVolumeGb($product['Volume_constraint']);
    $textextend = stripVolumeTrailingUnit(sprintf($textbotlang['users']['extend']['invoiceCreated'], $nameloc['username'], $product['name_product'], $pricelastextend, $product['Service_time'], $volFmtExt['text'], $product['note'], $user['Balance']), $volFmtExt['has_unit']);
    if ($user['step'] == "getvolumecustomuserforextend") {
        sendmessage($from_id, $textextend, $keyboardextend, 'HTML');
    } else {
        Editmessagetext($from_id, $message_id, $textextend, $keyboardextend);
    }
} elseif ($datain == "discountextend") {
    sendmessage($from_id, $textbotlang['users']['Discount']['getcodesell'], $backuser, 'HTML');
    step('getcodesellDiscountextend', $from_id);
    deletemessage($from_id, $message_id);
} elseif ($user['step'] == "getcodesellDiscountextend" && empty($datain) && $text !== '') {
    cancelPendingGatewayOrders($from_id);
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'], "select");
    $targetPanelName = (string) ($userdate['ext_target_panel'] ?? $nameloc['Service_location']);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $targetPanelName, "select");
    $extProdRow = select("product", "category", "code_product", $userdate['code_product'] ?? '', "select");
    if (!empty($extProdRow['category'])) {
        $extCatChk = select("category", "allow_discount", "remark", $extProdRow['category'], "select");
        if (is_array($extCatChk) && isset($extCatChk['allow_discount']) && (int) $extCatChk['allow_discount'] === 0) {
            sendmessage($from_id, bot_t('cat_no_discount', $user['lang'] ?? 'fa'), $backuser, 'HTML');
            return;
        }
    }
    if (!rowExists("discountsell", "codeDiscount", $text)) {
        sendmessage($from_id, $textbotlang['users']['Discount']['notcode'], $backuser, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM discountsell WHERE (code_product = :code_product OR code_product = 'all') AND (code_panel = :code_panel OR code_panel = '/all') AND codeDiscount = :codeDiscount AND (agent = :agent OR agent = 'allusers') AND (type = 'all' OR type = 'extend')");
    $stmt->bindParam(':code_product', $userdate['code_product'], PDO::PARAM_STR);
    $stmt->bindParam(':code_panel', $marzban_list_get['code_panel'], PDO::PARAM_STR);
    $stmt->bindParam(':agent', $user['agent'], PDO::PARAM_STR);
    $stmt->bindParam(':codeDiscount', $text, PDO::PARAM_STR);
    $stmt->execute();
    $SellDiscountlimit = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT * FROM giftcodeconsumed WHERE id_user = :from_id AND code = :code");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':code', $text, PDO::PARAM_STR);
    $stmt->execute();
    $Checkcodesql = $stmt->rowCount();
    if (intval($SellDiscountlimit['time']) != 0 and time() >= intval($SellDiscountlimit['time'])) {
        sendmessage($from_id, $textbotlang['users']['Discount']['expired'], null, 'HTML');
        return;
    }
    if ($SellDiscountlimit == 0) {
        sendmessage($from_id, $textbotlang['users']['Discount']['invalidCode'], null, 'HTML');
        return;
    }
    if (($SellDiscountlimit['limitDiscount'] <= $SellDiscountlimit['usedDiscount'])) {
        sendmessage($from_id, $textbotlang['users']['Discount']['errorLimit'], null, 'HTML');
        return;
    }
    if (intval($Checkcodesql) >= $SellDiscountlimit['useuser']) {
        $textoncode = strtr($textbotlang['users']['Discount']['useLimit'], ['{useuser}' => $SellDiscountlimit['useuser']]);
        sendmessage($from_id, $textoncode, $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if ($SellDiscountlimit['usefirst'] == "1") {
        $countinvoice = select("invoice", "*", "id_user", $from_id, "count");
        if ($countinvoice != 0) {
            sendmessage($from_id, $textbotlang['users']['Discount']['firstdiscount'], null, 'HTML');
            return;
        }
    }
    sendmessage($from_id, strtr($textbotlang['users']['Discount']['applied'], ['{discount_price}' => $SellDiscountlimit['price']]), $keyboard, 'HTML');
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    if ($nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
        $info_product['code_product'] = "pre";
        $info_product['name_product'] = $nameloc['name_product'];
        $info_product['price_product'] = ($userdate['data_limit'] * $custompricevalue) + ($userdate['time'] * $customtimevalueprice);
        $info_product['Service_time'] = $userdate['time'];
        $info_product['Volume_constraint'] = $userdate['data_limit'];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :Location or Location = '/all') LIMIT 1");
        $stmt->bindParam(':code_product', $userdate['code_product'], PDO::PARAM_STR);
        $stmt->bindParam(':Location', $marzban_list_get['name_panel'], PDO::PARAM_STR);
        $stmt->execute();
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $result = ($SellDiscountlimit['price'] / 100) * $info_product['price_product'];
    $info_product['price_product'] = $info_product['price_product'] - $result;
    $info_product['price_product'] = round($info_product['price_product']);
    if (intval($info_product['Service_time']) == 0)
        $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    if ($info_product['price_product'] < 0)
        $info_product['price_product'] = 0;
    $volFmtExt2 = formatVolumeGb($info_product['Volume_constraint']);
    $textextend = stripVolumeTrailingUnit(sprintf($textbotlang['users']['extend']['invoiceCreated2'], $nameloc['username'], $info_product['name_product'], $info_product['price_product'], $info_product['Service_time'], $volFmtExt2['text'], $info_product['note'], $user['Balance']), $volFmtExt2['has_unit']);
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extend']['confirm'], 'callback_data' => "confirmserdiscount"],
            ]
        ]
    ]);
    sendmessage($from_id, $textextend, $keyboardextend, 'HTML');
    $parametrsendvalue = "dis_" . $text . "_" . $info_product['price_product'];
    update("user", "Processing_value_four", $parametrsendvalue, "id", $from_id);
    step("home", $from_id);
} elseif ($datain == "confirmserivce" || $datain == "confirmserdiscount") {
    Editmessagetext($from_id, $message_id, $text_inline, json_encode(['inline_keyboard' => []]));
    $partsdic = explode("_", $user['Processing_value_four']);
    $userdata = json_decode($user['Processing_value'], true);
    $id_invoice = $userdata['id_invoice'];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if ($nameloc == false || !invoiceBelongsToUser($nameloc, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    $targetPanelName = (string) ($userdata['ext_target_panel'] ?? $nameloc['Service_location']);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $targetPanelName, "select");
    if (!$marzban_list_get || $marzban_list_get['status_extend'] == "off_extend") {
        sendmessage($from_id, $textbotlang['users']['extend']['notSupportedPanel'], null, 'html');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    $randomString = bin2hex(random_bytes(2));
    if ($nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
        if (($userdata['code_product'] ?? null) !== "customvolume" || !ctype_digit((string) ($userdata['data_limit'] ?? '')) || !ctype_digit((string) ($userdata['time'] ?? ''))) {
            sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
            return;
        }
        $prodcut['code_product'] = "custom_volume";
        $prodcut['name_product'] = $nameloc['name_product'];
        $prodcut['price_product'] = ($userdata['data_limit'] * $custompricevalue) + ($userdata['time'] * $customtimevalueprice);
        $prodcut['Service_time'] = $userdata['time'];
        $prodcut['Volume_constraint'] = $userdata['data_limit'];
        $prodcut['inbounds'] = $marzban_list_get['inboundid'];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :service_location OR Location = '/all') AND agent = :agent AND code_product = :code_product AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'");
        $stmt->execute([
            ':service_location' => $targetPanelName,
            ':agent' => $user['agent'],
            ':code_product' => $userdata['code_product'],
        ]);
        $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $pricelastextend = $prodcut['price_product'];
    if ($prodcut == false || !in_array($nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'])) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    if ($datain == "confirmserdiscount") {
        cancelPendingGatewayOrders($from_id);
        $stmt = $pdo->prepare("SELECT * FROM discountsell WHERE (code_product = :code_product OR code_product = 'all') AND (code_panel = :code_panel OR code_panel = '/all') AND codeDiscount = :codeDiscount AND (agent = :agent OR agent = 'allusers') AND (type = 'all' OR type = 'extend')");
        $stmt->execute([
            ':code_product' => $userdata['code_product'],
            ':code_panel' => $marzban_list_get['code_panel'],
            ':codeDiscount' => $partsdic[1],
            ':agent' => $user['agent']
        ]);
        $SellDiscountlimit = $stmt->fetch(PDO::FETCH_ASSOC);
        $usedByUser = $pdo->prepare("SELECT COUNT(*) FROM giftcodeconsumed WHERE id_user = ? AND code = ?");
        $usedByUser->execute([$from_id, $partsdic[1]]);
        if ($SellDiscountlimit == false || (intval($SellDiscountlimit['time']) != 0 && time() >= intval($SellDiscountlimit['time'])) || $SellDiscountlimit['limitDiscount'] <= $SellDiscountlimit['usedDiscount'] || intval($usedByUser->fetchColumn()) >= intval($SellDiscountlimit['useuser'])) {
            sendmessage($from_id, $textbotlang['users']['Discount']['notAllowed'], null, 'HTML');
            return;
        }
        $pricelastextend = max(0, round($pricelastextend - ($SellDiscountlimit['price'] / 100) * $pricelastextend));
    }
    if (intval($user['pricediscount']) != 0) {
        $result = ($pricelastextend * $user['pricediscount']) / 100;
        $pricelastextend = $pricelastextend - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($user['Balance'] < $pricelastextend && $user['agent'] != "n2" && intval($pricelastextend) != 0) {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = json_decode(config_get('pay', "minbalance"), true)[$user['agent']];
            $maxbalance = json_decode(config_get('pay', "maxbalance"), true)[$user['agent']];
            $minbalance = number_format($minbalance);
            $maxbalance = number_format($maxbalance);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            $Balance_prim = $pricelastextend - $user['Balance'];
            cancelPendingGatewayOrders($from_id);
            $discountApplied = $datain == "confirmserdiscount" ? $partsdic[1] : null;
            if ($discountApplied !== null && !consumeDiscountCode($discountApplied, $from_id)) {
                sendmessage($from_id, $textbotlang['users']['Discount']['notAllowed'], null, 'HTML');
                return;
            }
            $stmt = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, status, output, payable_amount) VALUES (?, ?, ?, ?, ?, ?, 'unpaid', '', ?)");
            $stmt->execute([$from_id, $nameloc['username'], json_encode([
                "volumebuy" => $prodcut['Volume_constraint'],
                "Service_time" => $prodcut['Service_time'],
                "oldvolume" => $DataUserOut['data_limit'],
                "oldtime" => $DataUserOut['expire'],
                'code_product' => $prodcut['code_product'],
                'target_panel' => $targetPanelName,
                'id_order' => $randomString,
                'discount_code' => $discountApplied
            ]), 'extend_user', date('Y/m/d H:i:s'), $pricelastextend, $Balance_prim]);
            $service_order_id = $pdo->lastInsertId();
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            update("user", "Processing_value_one", $service_order_id, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['sell']['noCredit'], $step_payment, 'HTML');
            step('get_step_payment_service', $from_id);
            return;
        }
    }
    if ($user['agent'] == "f") {
        $valurcashbackextend = config_get('shop', "chashbackextend");
    } else {
        $valurcashbackextend = json_decode(config_get('shop', "chashbackextend_agent"), true)[$user['agent']];
    }
    $cashbackextend = 0;
    if (intval($valurcashbackextend) != 0 and intval($pricelastextend) != 0) {
        $cashbackextend = ($pricelastextend * $valurcashbackextend) / 100;
        $pricelastextend = max($pricelastextend - $cashbackextend, 0);
    }
    $discountApplied = $datain == "confirmserdiscount" ? $partsdic[1] : null;
    if ($discountApplied !== null && !consumeDiscountCode($discountApplied, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['Discount']['notAllowed'], null, 'HTML');
        return;
    }
    if (!deductBalance($user, $pricelastextend)) {
        if ($discountApplied !== null) {
            releaseDiscountCode($discountApplied, $from_id);
        }
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    if ($discountApplied !== null && strlen($setting['Channel_Report']) > 0) {
        $text_report = strtr($textbotlang['Admin']['reportgroup']['discountUsedRenew'], ['{username}' => $username, '{from_id}' => $from_id, '{discount_code}' => $discountApplied]);
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
    $extend = execute_service_renewal($pdo, $ManagePanel, $nameloc, $prodcut, $marzban_list_get, $user);
    if (empty($extend['status'])) {
        addBalance($from_id, $pricelastextend);
        if ($discountApplied !== null) {
            releaseDiscountCode($discountApplied, $from_id);
        }
        $extend['msg'] = json_encode($extend['msg'] ?? '');
        $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorRenewService'], $marzban_list_get['name_panel'], $nameloc['username'], $extend['msg']);
        sendmessage($from_id, $textbotlang['users']['extend']['errorSupport'], null, 'HTML');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $textreports,
                'parse_mode' => "HTML"
            ]);
        }
        return;
    }
    $finalExtUser = (string) ($extend['username'] ?? $nameloc['username']);
    $isExtMigrated = !empty($extend['migrated']);
    $newExtSub = (string) ($extend['subscription_url'] ?? '');
    if (!$isExtMigrated && $nameloc['name_product'] == $textbotlang['common']['labels']['testService2']) {
        update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']);
        update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']);
    }
    if ($cashbackextend) {
        sendmessage($from_id, sprintf($textbotlang['users']['extend']['giftCharged'], $cashbackextend), null, 'HTML');
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username,value,type,time,price,output,status) VALUES (?, ?, ?, ?,?,?,?,?)");
    $dateacc = date('Y/m/d H:i:s');
    $value = json_encode(array(
        "volumebuy" => $prodcut['Volume_constraint'],
        "Service_time" => $prodcut['Service_time'],
        "oldvolume" => $DataUserOut['data_limit'],
        "oldtime" => $DataUserOut['expire'],
        'code_product' => $prodcut['code_product'],
        'target_panel' => $targetPanelName,
        'id_order' => $randomString
    ));
    $type = "extend_user";
    $status = "paid";
    $extend_json = json_encode($extend);
    $stmt->execute([$from_id, $finalExtUser, $value, $type, $dateacc, $prodcut['price_product'], $extend_json, $status]);
    update("invoice", "Status", "active", "id_invoice", $id_invoice);
    if (intval($setting['scorestatus']) == 1 and !in_array($from_id, $admin_ids)) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
        $scorenew = $user['score'] + 2;
        update("user", "score", $scorenew, "id", $from_id);
    }
    $keyboardextendfnished = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => "backorder"],
            ],
            [
                ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    $priceproductformat = number_format($pricelastextend);
    $balanceformatsell = number_format(select("user", "Balance", "id", $from_id, "select")['Balance'], 0);
    $balanceformatsellbefore = number_format($user['Balance'], 0);
    $textextend = sprintf($textbotlang['users']['extend']['success'], $finalExtUser, $prodcut['name_product'], $priceproductformat);
    if ($isExtMigrated && $newExtSub !== '') {
        $textextend .= "\n\n🔄 <b>سرویس شما با موفقیت به پنل جدید منتقل شد.</b>\n"
            . "🏷 نام کاربری جدید: <code>" . htmlspecialchars($finalExtUser, ENT_QUOTES, 'UTF-8') . "</code>\n"
            . "🔗 لینک اشتراک جدید:\n<code>" . htmlspecialchars($newExtSub, ENT_QUOTES, 'UTF-8') . "</code>\n"
            . "⚠️ لطفاً لینک جدید را در اپلیکیشن خود جایگزین کنید.";
    }
    sendmessage($from_id, $textextend, $keyboardextendfnished, 'HTML');
    if ($isExtMigrated && !empty($extend['wireguard'])) {
        sendWireguardFiles($from_id, $extend['wireguard'], $finalExtUser);
    }
    $timejalali = jdate('Y/m/d H:i:s');
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id],
            ],
        ]
    ]);
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewed'], $from_id, $username, $finalExtUser, $first_name, $marzban_list_get['name_panel'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $prodcut['price_product'], $balanceformatsellbefore, $balanceformatsell, $timejalali);
    if ($isExtMigrated) {
        $text_report .= "\n🔄 <b>انتقال پنل:</b> " . htmlspecialchars((string) $nameloc['Service_location'], ENT_QUOTES, 'UTF-8') . " ⬅️ " . htmlspecialchars((string) $marzban_list_get['name_panel'], ENT_QUOTES, 'UTF-8');
    }
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML",
            'reply_markup' => $Response
        ]);
    }
} elseif (preg_match('/changelink_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    if ($DataUserOut['status'] == "disabled" || $DataUserOut['status'] == "on_hold") {
        sendmessage($from_id, $textbotlang['users']['changeLink']['serviceInactive'], null, 'html');
        return;
    }
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['changeLink']['confirm'], 'callback_data' => "confirmchange_" . $nameloc['id_invoice']],
            ],
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['changeLink']['warnchange'], $keyboardextend);
} elseif (preg_match('/confirmchange_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->Revoke_sub($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['changeLink']['error'], null, 'HTML');
        return;
    }
    $textconfig = $textbotlang['users']['changeLink']['updated'];
    if ($marzban_list_get['sublink'] == "onsublink") {
        $output_config_link = $DataUserOut['subscription_url'];
        $textconfig .= strtr($textbotlang['users']['status']['subscriptionLine'], ['{output_config_link}' => $output_config_link]);
    }
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    if ($marzban_list_get['config'] == "onconfig") {
        Editmessagetext($from_id, $message_id, $textconfig, keyboard_config($DataUserOut['configs'], $nameloc['id_invoice'], true));
    } else {
        Editmessagetext($from_id, $message_id, $textconfig, $bakinfos);
    }
    sendWireguardFiles($from_id, $DataUserOut['wireguard'] ?? [], $nameloc['username']);
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['linkChanged'], $from_id, $username, $nameloc['username'], $first_name, $marzban_list_get['name_panel'], $user['agent'], $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML",
        ]);
    }
} elseif (preg_match('/Extra_volume_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    if ($marzban_list_get['status_extend'] == "off_extend") {
        sendmessage($from_id, $textbotlang['users']['extraVolume']['notSupportedPanel'], null, 'html');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    update("user", "Processing_value", $nameloc['id_invoice'], "id", $from_id);
    $textextra = sprintf($textbotlang['users']['extraVolume']['prompt'], $extrapricevalue);
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textextra, $bakinfos);
    step('getvolumeextra', $from_id);
} elseif ($user['step'] == "getvolumeextra" && empty($datain) && $text !== '') {
    if (!ctype_digit($text)) {
        sendmessage($from_id, $textbotlang['common']['invalidVolume'], $backuser, 'HTML');
        return;
    }
    if ($text < 1) {
        sendmessage($from_id, $textbotlang['users']['extraVolume']['invalidprice'], $backuser, 'HTML');
        return;
    }
    $nameloc = select("invoice", "*", "id_invoice", $user['Processing_value'], "select");
    $marzban_list_get = $nameloc ? select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select") : false;
    $eextraprice = $marzban_list_get ? json_decode($marzban_list_get['priceextravolume'], true) : [];
    $extrapricevalue = $eextraprice[$user['agent']] ?? 0;
    if (!invoiceBelongsToUser($nameloc, $from_id) || intval($extrapricevalue) <= 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $priceextra = $extrapricevalue * $text;
    $keyboardsetting = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extraVolume']['extracheck'], 'callback_data' => 'extravolumebuy_' . $nameloc['id_invoice'] . '_' . intval($text)],
            ]
        ]
    ]);
    $priceextra = number_format($priceextra, 0);
    $extrapricevalues = number_format($extrapricevalue, 0);
    $textextra = sprintf($textbotlang['users']['extraVolume']['invoiceCreated'], $extrapricevalues, $text, $priceextra);
    sendmessage($from_id, $textextra, $keyboardsetting, 'HTML');
    step('home', $from_id);
} elseif (preg_match('/^extravolumebuy_([0-9a-zA-Z]+)_(\d+)$/', $datain, $dataget)) {
    $nameloc = select("invoice", "*", "id_invoice", $dataget[1], "select");
    if (!invoiceBelongsToUser($nameloc, $from_id) || intval($dataget[2]) < 1) {
        return;
    }
    if (!in_array($nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], null, 'HTML');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $eextraprice = json_decode($marzban_list_get['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    if (intval($extrapricevalue) <= 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], null, 'HTML');
        return;
    }
    $volume = intval($dataget[2]) * intval($extrapricevalue);
    if ($user['Balance'] < $volume && $user['agent'] != "n2") {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            $valuevolume = intval($volume) / intval($extrapricevalue);
            if (intval($user['pricediscount']) != 0) {
                $result = ($volume * $user['pricediscount']) / 100;
                $volume = $volume - $result;
                sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
            }
            $Balance_prim = $volume - $user['Balance'];
            $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
            cancelPendingGatewayOrders($from_id);
            $stmt = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, status, output, payable_amount) VALUES (?, ?, ?, ?, ?, ?, 'unpaid', '', ?)");
            $stmt->execute([$from_id, $nameloc['username'], json_encode([
                'volume_value' => $valuevolume,
                'priceـper_gig' => $extrapricevalue,
                'old_volume' => $DataUserOut['data_limit'],
                'expire_old' => $DataUserOut['expire']
            ]), 'extra_user', date('Y/m/d H:i:s'), $volume, $Balance_prim]);
            $service_order_id = $pdo->lastInsertId();
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            update("user", "Processing_value_one", $service_order_id, "id", $from_id);
            Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['noCredit'], $step_payment);
            step('get_step_payment_service', $from_id);
            return;
        }
    }
    deletemessage($from_id, $message_id);
    $volumepricelast = $volume;
    if (intval($user['pricediscount']) != 0) {
        $result = ($volume * $user['pricediscount']) / 100;
        $volumepricelast = $volume - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    if (!deductBalance($user, $volumepricelast)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    $data_for_database = json_encode(array(
        'volume_value' => intval($volume) / intval($extrapricevalue),
        'priceـper_gig' => $extrapricevalue,
        'old_volume' => $DataUserOut['data_limit'],
        'expire_old' => $DataUserOut['expire']
    ));
    $data_limit = intval($volume) / intval($extrapricevalue);
    $extra_volume = $ManagePanel->extra_volume($nameloc['username'], $marzban_list_get['code_panel'], $data_limit);
    if ($extra_volume['status'] == false) {
        addBalance($from_id, $volumepricelast);
        $extra_volume['msg'] = json_encode($extra_volume['msg']);
        $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraVolume'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_volume['msg']);
        sendmessage($from_id, $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $textreports,
                'parse_mode' => "HTML"
            ]);
        }
        return;
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output) VALUES (:id_user, :username, :value, :type, :time, :price, :output)");
    $value = $data_for_database;
    $dateacc = date('Y/m/d H:i:s');
    $type = "extra_user";
    $stmt->execute([
        ':id_user' => $from_id,
        ':username' => $nameloc['username'],
        ':value' => $value,
        ':type' => $type,
        ':time' => $dateacc,
        ':price' => $volumepricelast,
        ':output' => json_encode($extra_volume),
    ]);
    $keyboardextrafnished = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    if (intval($setting['scorestatus']) == 1 and !in_array($from_id, $admin_ids)) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
        $scorenew = $user['score'] + 1;
        update("user", "score", $scorenew, "id", $from_id);
    }
    $volumesformat = number_format($volumepricelast, 0);
    $volumes = $volume / $extrapricevalue;
    $textvolume = sprintf($textbotlang['users']['extraVolume']['success'], $nameloc['username'], $volumes, $volumesformat);
    sendmessage($from_id, $textvolume, $keyboardextrafnished, 'HTML');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraVolume'], $from_id, $volumes, $volumesformat, $nameloc['username'], $user['Balance']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
} elseif (preg_match('/^changeloc_sl_([A-Za-z0-9_\-]+)_(\d+)$/', (string) $datain, $slc)) {
    $id_invoice = $slc[1];
    $newCatId = (int) $slc[2];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $locPerm = bot_invoice_allows_change_location($pdo, $nameloc);
    if (!$locPerm['allowed'] || !$locPerm['is_singleloc']) {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable2'], null, 'html');
        return;
    }
    $newCat = select("category", "*", "id", $newCatId, "select");
    if (!is_array($newCat)) {
        return;
    }
    $pNew = $pdo->prepare("SELECT inbounds FROM product WHERE category = ? AND Location = ? AND inbounds IS NOT NULL LIMIT 1");
    $pNew->execute([(string) $newCat['remark'], (string) $nameloc['Service_location']]);
    $inbJson = (string) ($pNew->fetchColumn() ?: '');
    $inbArr = json_decode($inbJson, true);
    $svcIds = is_array($inbArr['services'] ?? null) ? array_map('intval', $inbArr['services']) : [];
    if (empty($svcIds)) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $modRes = $ManagePanel->Modifyuser($nameloc['username'], $nameloc['Service_location'], ['group_ids' => $svcIds]);
    if (is_array($modRes) && (($modRes['status'] ?? '') === 'Unsuccessful')) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    // Update invoice product flag/label cleanly
    $oldFlag = is_array($locPerm['category']) ? strtok((string) $locPerm['category']['remark'], ' ') : '';
    $newFlag = strtok((string) $newCat['remark'], ' ');
    $newInvName = ($oldFlag !== '' && $newFlag !== '' && str_contains((string) $nameloc['name_product'], $oldFlag))
        ? str_replace($oldFlag, $newFlag, (string) $nameloc['name_product'])
        : ((string) $newCat['remark'] . ' • ' . (string) $nameloc['name_product']);
    update("invoice", "name_product", $newInvName, "id_invoice", $id_invoice);
    $newLim = (int) ($user['limitchangeloc'] ?? 0) + 1;
    update("user", "limitchangeloc", $newLim, "id", $from_id);

    $backKb = json_encode(['inline_keyboard' => [[['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => 'product_' . $id_invoice, 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);
    Editmessagetext(
        $from_id,
        $message_id,
        "✅ <b>لوکیشن سرویس شما با موفقیت تغییر کرد!</b>\n\n🏷 نام کاربری: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n📍 لوکیشن جدید: <b>" . htmlspecialchars((string) $newCat['remark'], ENT_QUOTES, 'UTF-8') . "</b>\n\n🔄 کافی است لینک اشتراک خود را یک بار در اپلیکیشن VPN آپدیت (Refresh) کنید.",
        $backKb
    );
    if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice ?: null,
            'text' => "🌍 <b>تغییر لوکیشن تک‌لوکیشن</b>\n👤 کاربر: <code>{$from_id}</code>\n🏷 سرویس: <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code>\n📍 لوکیشن جدید: <b>" . htmlspecialchars((string) $newCat['remark'], ENT_QUOTES, 'UTF-8') . "</b>",
            'parse_mode' => 'HTML',
        ]);
    }
    return;
} elseif (preg_match('/^changeloc_(\w+)$/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $limitchangeloc = json_decode($setting['limitnumber'], true);
    if ($user['limitchangeloc'] > $limitchangeloc['all'] and intval($setting['statuslimitchangeloc']) == 1) {
        sendmessage($from_id, $textbotlang['users']['changeLocation']['limitReached'], null, 'html');
        return;
    }
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $locPerm = bot_invoice_allows_change_location($pdo, $nameloc);
    if (!$locPerm['allowed']) {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable2'], null, 'html');
        return;
    }
    update("user", "Processing_value", $nameloc['id_invoice'], "id", $from_id);
    if ($locPerm['is_singleloc']) {
        require_once __DIR__ . '/core/TestQuotaManager.php';
        $countries = test_quota_singleloc_countries($pdo);
        $curCatId = (int) ($locPerm['category']['id'] ?? 0);
        $rows = [];
        $cur = [];
        foreach ($countries as $c) {
            if ((int) $c['id'] === $curCatId) {
                continue;
            }
            $cur[] = ['text' => (string) $c['remark'], 'callback_data' => 'changeloc_sl_' . $id_invoice . '_' . (int) $c['id'], 'style' => 'success'];
            if (count($cur) === 2) {
                $rows[] = $cur;
                $cur = [];
            }
        }
        if (!empty($cur)) {
            $rows[] = $cur;
        }
        $rows[] = [['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => 'product_' . $id_invoice, 'style' => 'danger']];
        Editmessagetext($from_id, $message_id, "🌍 <b>کشور جدید مورد نظر خود را انتخاب کنید:</b>\n\n🔄 پس از انتخاب، لوکیشن سرویس شما بدون تغییر لینک اشتراک به‌صورت آنی تغییر می‌کند.", json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    if ($marzban_list_get['changeloc'] == "offchangeloc") {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable2'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful" || $DataUserOut['status'] == "disabled") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_userschange);
} elseif (preg_match('/changelocselectlo-(\w+)/', $datain, $dataget)) {
    update("user", "Processing_value_one", $dataget[1], "id", $from_id);
    $limitchangeloc = json_decode($setting['limitnumber'], true);
    $userlimitlast = $limitchangeloc['all'] - $user['limitchangeloc'];
    $userlimitlastfree = $limitchangeloc['free'] - $user['limitchangeloc'];
    if ($userlimitlastfree < 0)
        $userlimitlastfree = 0;
    $Pricechange = select("marzban_panel", "*", "code_panel", $dataget[1], "select")['priceChangeloc'];
    $textchange = sprintf($textbotlang['users']['changeLocation']['confirmPrompt'], $Pricechange, $userlimitlast, $userlimitlastfree);
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['changeLocation']['confirm'], 'callback_data' => "confirmchangeloccha_" . $user['Processing_value']],
            ],
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $user['Processing_value']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textchange, $keyboardextend);
} elseif (preg_match('/confirmchangeloccha_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $marzban_list_get_new = select("marzban_panel", "*", "code_panel", $user['Processing_value_one'], "select");
    $limitchangeloc = json_decode($setting['limitnumber'], true);
    $limitfree = true;
    if ($user['limitchangeloc'] < $limitchangeloc['free'] and intval($setting['statuslimitchangeloc']) == 1) {
        $limitfree = false;
    }
    if ($user['limitchangeloc'] >= $limitchangeloc['all'] and intval($setting['statuslimitchangeloc']) == 1) {
        sendmessage($from_id, $textbotlang['users']['changeLocation']['limitReached'], null, 'html');
        return;
    }
    if ($marzban_list_get_new['changeloc'] == "offchangeloc") {
        sendmessage($from_id, $textbotlang['users']['featureUnavailable2'], null, 'html');
        return;
    }
    if ($marzban_list_get_new == false) {
        sendmessage($from_id, $textbotlang['users']['genericRestart'], null, 'html');
        return;
    }
    $Pricechange = $marzban_list_get_new['priceChangeloc'];
    if ($nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $nameloc['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
        $prodcut['code_product'] = $textbotlang['users']['customSellVolume']['btnVolume'];
        $prodcut['inbounds'] = null;
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :service_location OR Location = '/all') AND agent= :agent AND name_product = :name_product");
        $stmt->execute([
            ':service_location' => $nameloc['Service_location'],
            ':agent' => $user['agent'],
            'name_product' => $nameloc['name_product']
        ]);
        $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!empty($prodcut['inbounds'])) {
        $marzban_list_get_new['inboundid'] = $prodcut['inbounds'];
    }
    if ($marzban_list_get_new['type'] == "Manualsale" && $marzban_list_get['url_panel'] == $marzban_list_get_new['url_panel']) {
        sendmessage($from_id, $textbotlang['users']['changeLocation']['notPossible'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "on_hold") {
        sendmessage($from_id, $textbotlang['users']['changeLocation']['configUnused'], null, 'html');
        return;
    }
    if ($DataUserOut['status'] != "active") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    if ($limitfree == false) {
        $Pricechange = 0;
    }
    if ($user['Balance'] < $Pricechange && $user['agent'] != "n2" && $limitfree) {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            if (intval($user['pricediscount']) != 0) {
                $result = ($Pricechange * $user['pricediscount']) / 100;
                $Pricechange = $Pricechange - $result;
                sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
            }
            if (intval($Pricechange) != 0) {
                $Balance_prim = $Pricechange - $user['Balance'];
                update("user", "Processing_value", $Balance_prim, "id", $from_id);
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['noCredit'], $step_payment);
                step('get_step_payment', $from_id);
                return;
            }
        }
    }
    if (intval($user['pricediscount']) != 0 and intval($Pricechange) != 0) {
        $result = ($Pricechange * $user['pricediscount']) / 100;
        $Pricechange = $Pricechange - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    if (!deductBalance($user, $Pricechange)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    $value = json_encode(array(
        "old_panel" => $marzban_list_get['code_panel'],
        "new_panel" => $marzban_list_get_new['code_panel'],
        "volume" => $DataUserOut['data_limit'],
        "used_traffic" => $DataUserOut['used_traffic'],
        "expire" => $DataUserOut['expire'],
        "stateus" => $DataUserOut['status']
    ));
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username,value,type,time,price) VALUES (?, ?, ?, ?,?,?)");
    $dateacc = date('Y/m/d H:i:s');
    $type = "change_location";
    $stmt->execute([$from_id, $nameloc['username'], $value, $type, $dateacc, $Pricechange]);
    if ($DataUserOut['data_limit'] == 0 || $DataUserOut['data_limit'] == null) {
        $data_limit = 0;
    } else {
        $data_limit = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    }
    $datac = array(
        'expire' => $DataUserOut['expire'],
        'data_limit' => $data_limit,
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'usertest'
    );
    $expirationDate = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['users']['status']['unlimited'];
    $timeDiff = $DataUserOut['expire'] - time();
    $day = $DataUserOut['expire'] ? floor($timeDiff / 86400) . $textbotlang['users']['status']['day'] : $textbotlang['users']['status']['unlimited'];
    $output = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    $RemainingVolume = $DataUserOut['data_limit'] ? formatBytes($output) : $textbotlang['common']['labels']['unlimitedShort'];
    if ($marzban_list_get['url_panel'] == $marzban_list_get_new['url_panel']) {
        $ManagePanel->RemoveUser($nameloc['Service_location'], $nameloc['username']);
        $dataoutput = $ManagePanel->createUser($marzban_list_get_new['name_panel'], "usertest", $DataUserOut['username'], $datac);
        if ($dataoutput['username'] == null) {
            addBalance($from_id, $Pricechange);
            $dataoutput['msg'] = json_encode($dataoutput['msg']);
            sendmessage($from_id, $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorChangeLocation'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel'], $marzban_list_get_new['name_panel']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
    } else {
        $dataoutput = $ManagePanel->createUser($marzban_list_get_new['name_panel'], "usertest", $DataUserOut['username'], $datac);
        if ($dataoutput['username'] == null) {
            addBalance($from_id, $Pricechange);
            $dataoutput['msg'] = json_encode($dataoutput['msg']);
            sendmessage($from_id, $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorChangeLocation'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel'], $marzban_list_get_new['name_panel']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $ManagePanel->RemoveUser($nameloc['Service_location'], $nameloc['username']);
    }
    $output_config_link = "";
    if ($marzban_list_get_new['sublink'] == "onsublink") {
        $output_config_link = $dataoutput['subscription_url'];
    }
    if ($marzban_list_get_new['config'] == "onconfig") {
        if (is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $configs) {
                $output_config_link .= "\n" . $configs;
            }
        }
    }
    $limitnew = $user['limitchangeloc'] + 1;
    update("user", "limitchangeloc", $limitnew, "id", $from_id);
    $textchangeloc = sprintf($textbotlang['users']['changeLocation']['success'], $marzban_list_get_new['name_panel'], $nameloc['username'], $RemainingVolume, $expirationDate, $day, $output_config_link);
    update("invoice", "Service_location", $marzban_list_get_new['name_panel'], "username", $nameloc['username']);
    if ($marzban_list_get_new['inboundid'] != null) {
        update("invoice", "inboundid", $marzban_list_get_new['inboundid'], "username", $nameloc['username']);
    }
    Editmessagetext($from_id, $message_id, $textchangeloc, $keyboardextend);
    sendWireguardFiles($from_id, $dataoutput['wireguard'] ?? [], $nameloc['username']);
    $balanceformatsell = number_format(select("user", "Balance", "id", $from_id, "select")['Balance'], 0);
    $format_byte = formatBytes($data_limit);
    $textreport = sprintf($textbotlang['Admin']['reportgroup']['locationChanged'], $from_id, $username, $marzban_list_get['name_panel'], $marzban_list_get_new['name_panel'], $nameloc['username'], $format_byte, $balanceformatsell);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $textreport,
            'parse_mode' => "HTML"
        ]);
    }
} elseif (preg_match('/disorder-(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    update("user", "Processing_value", $id_invoice, "id", $from_id);
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $textdisorder = $textbotlang['users']['support']['disruptionPrompt'];
    $keyboarddisorder = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $id_invoice],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textdisorder, $keyboarddisorder);
    step("getdesdisorder", $from_id);
} elseif ($user['step'] == "getdesdisorder") {
    update("user", "Processing_value", $text, "id", $from_id);
    $nameloc = select("invoice", "*", "id_invoice", $user['Processing_value'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $textdisorder = $textbotlang['users']['support']['disruptionConfirm'];
    $keyboarddisorder = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['confirmDisruptionReport'], 'callback_data' => "confirmdisorders-" . $user['Processing_value']],
            ],
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $user['Processing_value']],
            ]
        ]
    ]);
    sendmessage($from_id, $textdisorder, $keyboarddisorder, 'html');
    step("home", $from_id);
} elseif (preg_match('/confirmdisorders-(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Response_' . $from_id, 'style' => 'success'],
                ['text' => '👤 اطلاعات کاربر', 'callback_data' => 'manageuser_' . $from_id, 'style' => 'primary'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    $textdisorder = sprintf($textbotlang['Admin']['reportgroup']['disruption'], $username, $from_id, $nameloc['username'], $nameloc['name_product'], $nameloc['Service_location'], $user['Processing_value']);
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['online_at'] == "online") {
        $lastonline = $textbotlang['common']['connection']['onlineAlt'];
    } elseif ($DataUserOut['online_at'] == "offline") {
        $lastonline = $textbotlang['common']['connection']['offlineAlt'];
    } else {
        if (isset($DataUserOut['online_at']) && $DataUserOut['online_at'] !== null) {
            $dateString = $DataUserOut['online_at'];
            $lastonline = jdate('Y/m/d H:i:s', strtotime($dateString));
        } else {
            $lastonline = $textbotlang['common']['connection']['notConnectedAlt'];
        }
    }
    #-------------status----------------#
    $status = $DataUserOut['status'] ?? 'Unknown';
    $status_var = [
        'active' => $textbotlang['users']['status']['active'],
        'limited' => $textbotlang['users']['status']['limited'],
        'disabled' => $textbotlang['users']['status']['disabled'],
        'expired' => $textbotlang['users']['status']['expired'],
        'on_hold' => $textbotlang['users']['status']['on_hold'],
        'Unknown' => $textbotlang['users']['status']['unknown'],
        'deactivev' => $textbotlang['users']['status']['disabled'],
    ][$status] ?? $textbotlang['users']['status']['unknown'];
    #--------------[ expire ]---------------#
    $expirationDate = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['users']['status']['unlimited'];
    #-------------[ data_limit ]----------------#
    $LastTraffic = $DataUserOut['data_limit'] ? formatBytes($DataUserOut['data_limit']) : $textbotlang['users']['status']['unlimited'];
    #---------------[ RemainingVolume ]--------------#
    $output = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    $RemainingVolume = $DataUserOut['data_limit'] ? formatBytes($output) : $textbotlang['common']['labels']['unlimitedShort'];
    #---------------[ used_traffic ]--------------#
    $usedTrafficGb = $DataUserOut['used_traffic'] ? formatBytes($DataUserOut['used_traffic']) : $textbotlang['users']['status']['notConsumed'];
    #--------------[ day ]---------------#
    $timeDiff = $DataUserOut['expire'] - time();
    $day = $DataUserOut['expire'] ? floor($timeDiff / 86400) . $textbotlang['users']['status']['day'] : $textbotlang['users']['status']['unlimited'];
    #--------------[ subsupdate ]---------------#
    if ($DataUserOut['sub_updated_at'] !== null) {
        $sub_updated = $DataUserOut['sub_updated_at'];
        $dateTime = new DateTime($sub_updated, new DateTimeZone('UTC'));
        $dateTime->setTimezone(new DateTimeZone('Asia/Tehran'));
        $lastupdate = jdate('Y/m/d H:i:s', $dateTime->getTimestamp());
    }
    if ($DataUserOut['data_limit'] != null && $DataUserOut['used_traffic'] != null) {
        $Percent = ($DataUserOut['data_limit'] - $DataUserOut['used_traffic']) * 100 / $DataUserOut['data_limit'];
    } else {
        $Percent = "100";
    }
    if ($Percent < 0)
        $Percent = -($Percent);
    $Percent = round($Percent, 2);
    $textdisorder .= sprintf($textbotlang['users']['status']['summary'], $status_var, $LastTraffic, $usedTrafficGb, $RemainingVolume, $Percent, $expirationDate, $day, $DataUserOut['subscription_url'], $lastonline, $lastupdate, $DataUserOut['sub_last_user_agent']);
    foreach ($admin_ids as $admin) {
        $adminrulecheck = select("admin", "*", "id_admin", $admin, "select");
        if ($adminrulecheck['rule'] == "Seller")
            continue;
        sendmessage($admin, $textdisorder, $Response, 'html');
    }
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_$id_invoice"],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['support']['requestSubmitted'], $bakinfos, 'html');
} elseif (preg_match('/Extra_time_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    if ($marzban_list_get['status_extend'] == "off_extend") {
        sendmessage($from_id, $textbotlang['users']['extraTime']['notSupportedPanel'], null, 'html');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    if ($DataUserOut['status'] == "on_hold") {
        sendmessage($from_id, $textbotlang['users']['extend']['connectFirst'], null, 'html');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['priceextratime'], true);
    $extratimepricevalue = $eextraprice[$user['agent']];
    update("user", "Processing_value", $nameloc['id_invoice'], "id", $from_id);
    $textextra = sprintf($textbotlang['users']['extraTime']['prompt'], $extratimepricevalue);
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textextra, $bakinfos);
    step('gettimeextra', $from_id);
} elseif ($user['step'] == "gettimeextra") {
    if (!ctype_digit($text) || $text < 1) {
        sendmessage($from_id, $textbotlang['common']['invalidTime'], $backuser, 'HTML');
        return;
    }
    $nameloc = select("invoice", "*", "id_invoice", $user['Processing_value'], "select");
    $marzban_list_get = $nameloc ? select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select") : false;
    $eextraprice = $marzban_list_get ? json_decode($marzban_list_get['priceextratime'], true) : [];
    $extratimepricevalue = $eextraprice[$user['agent']] ?? 0;
    if (!invoiceBelongsToUser($nameloc, $from_id) || intval($extratimepricevalue) <= 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $eextraprice = json_decode($marzban_list_get['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    $priceextratime = $extratimepricevalue * $text;
    $keyboardsetting = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extraTime']['extratimecheck'], 'callback_data' => 'extratimebuy_' . $nameloc['id_invoice'] . '_' . intval($text)],
            ]
        ]
    ]);
    $priceextratime = number_format($priceextratime, 0);
    $extrapricevalues = number_format($extrapricevalue, 0);
    $textextra = sprintf($textbotlang['users']['extraTime']['invoiceCreated'], $extratimepricevalue, $text, $priceextratime);
    sendmessage($from_id, $textextra, $keyboardsetting, 'HTML');
    step('home', $from_id);
} elseif (preg_match('/^extratimebuy_([0-9a-zA-Z]+)_(\d+)$/', $datain, $dataget)) {
    $nameloc = select("invoice", "*", "id_invoice", $dataget[1], "select");
    if (!invoiceBelongsToUser($nameloc, $from_id) || intval($dataget[2]) < 1) {
        return;
    }
    if (!in_array($nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], null, 'HTML');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $eextraprice = json_decode($marzban_list_get['priceextratime'], true);
    $extratimepricevalue = $eextraprice[$user['agent']];
    if (intval($extratimepricevalue) <= 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], null, 'HTML');
        return;
    }
    $tmieextra = intval($dataget[2]) * intval($extratimepricevalue);
    $pricelasttime = $tmieextra;
    if ($user['Balance'] < $tmieextra && $user['agent'] != "n2") {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            $valuetime = $tmieextra / $extratimepricevalue;
            if (intval($user['pricediscount']) != 0) {
                $result = ($tmieextra * $user['pricediscount']) / 100;
                $pricelasttime = $tmieextra - $result;
                sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
            }
            if (intval($pricelasttime) != 0) {
                $Balance_prim = $pricelasttime - $user['Balance'];
                $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
                cancelPendingGatewayOrders($from_id);
                $stmt = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, status, output, payable_amount) VALUES (?, ?, ?, ?, ?, ?, 'unpaid', '', ?)");
                $stmt->execute([$from_id, $nameloc['username'], json_encode([
                    'day' => $valuetime,
                    'priceـper_day' => $extratimepricevalue,
                    'old_volume' => $DataUserOut['data_limit'],
                    'expire_old' => $DataUserOut['expire']
                ]), 'extra_time_user', date('Y/m/d H:i:s'), $pricelasttime, $Balance_prim]);
                $service_order_id = $pdo->lastInsertId();
                update("user", "Processing_value", $Balance_prim, "id", $from_id);
                update("user", "Processing_value_one", $service_order_id, "id", $from_id);
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['noCredit'], $step_payment);
                step('get_step_payment_service', $from_id);
                return;
            }
        }
    }
    deletemessage($from_id, $message_id);
    if (intval($user['pricediscount']) != 0 and intval($pricelasttime) != 0) {
        $result = ($tmieextra * $user['pricediscount']) / 100;
        $pricelasttime = $tmieextra - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    if (!deductBalance($user, $pricelasttime)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
    $extratimeday = $tmieextra / $extratimepricevalue;
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    $data_for_database = json_encode(array(
        'day' => $extratimeday,
        'priceـper_day' => $extratimepricevalue,
        'old_volume' => $DataUserOut['data_limit'],
        'expire_old' => $DataUserOut['expire']
    ));
    $timeservice = $DataUserOut['expire'] - time();
    $day = floor($timeservice / 86400);
    $extra_time = $ManagePanel->extra_time($nameloc['username'], $marzban_list_get['code_panel'], $extratimeday);
    if ($extra_time['status'] == false) {
        addBalance($from_id, $pricelasttime);
        $extra_time['msg'] = json_encode($extra_time['msg']);
        $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraTime'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_time['msg']);
        sendmessage($from_id, $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $textreports,
                'parse_mode' => "HTML"
            ]);
        }
        return;
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output) VALUES (:id_user, :username, :value, :type, :time, :price, :output)");
    $value = $data_for_database;
    $dateacc = date('Y/m/d H:i:s');
    $type = "extra_time_user";
    $output = json_encode($extra_time);
    $stmt->execute([
        ':id_user' => $from_id,
        ':username' => $nameloc['username'],
        ':value' => $value,
        ':type' => $type,
        ':time' => $dateacc,
        ':price' => $pricelasttime,
        ':output' => $output,
    ]);
    $keyboardextrafnished = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    if (intval($setting['scorestatus']) == 1 and !in_array($from_id, $admin_ids)) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
        $scorenew = $user['score'] + 1;
        update("user", "score", $scorenew, "id", $from_id);
    }
    $volumesformat = number_format($tmieextra);
    $textextratime = sprintf($textbotlang['users']['extraTime']['success'], $nameloc['username'], $extratimeday, $volumesformat);
    sendmessage($from_id, $textextratime, $keyboardextrafnished, 'HTML');
    $volumes = $tmieextra / $extratimepricevalue;
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraTime'], $from_id, $volumes, $volumesformat, $nameloc['username']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
} elseif (preg_match('/removeserviceuser_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    savedata("clear", "id_invoice", $id_invoice);
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['status']['askDeleteReason'], $bakinfos);
    step("getdisdeleteconfig", $from_id);
} elseif ($user['step'] == "getdisdeleteconfig") {
    $userdata = json_decode($user['Processing_value'], true);
    $id_invoice = $userdata['id_invoice'];
    savedata("save", "descritionsremove", $text);
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if ($nameloc['name_product'] == $textbotlang['common']['labels']['testService3']) {
        sendmessage($from_id, $textbotlang['users']['status']['errorusertest'], null, 'html');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (isset($DataUserOut['status']) && in_array($DataUserOut['status'], ["expired", "limited", "disabled"])) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        step("home", $from_id);
        return;
    }
    $requestcheck = select("cancel_service", "*", "username", $nameloc['username'], "count");
    if ($requestcheck != 0) {
        sendmessage($from_id, $textbotlang['users']['status']['errorexits'], null, 'html');
        return;
    }
    $confirmremove = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['confirmDeleteService'], 'callback_data' => "confirmremoveservices-$id_invoice"],
            ],
        ]
    ]);
    sendmessage($from_id, $textbotlang['users']['status']['descriptionsRemoveService'], $confirmremove, "html");
    step("home", $from_id);
} elseif (preg_match('/confirmremoveservices-(\w+)/', $datain, $dataget)) {
    $userdata = json_decode($user['Processing_value'], true);
    $stmt = $pdo->prepare("SELECT * FROM cancel_service WHERE id_user = :from_id AND status = 'waiting'");
    $stmt->execute([
        ':from_id' => $from_id
    ]);
    $checkcancelservicecount = $stmt->rowCount();
    if ($checkcancelservicecount != 0) {
        sendmessage($from_id, $textbotlang['users']['status']['exitsRequests'], null, 'HTML');
        return;
    }
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $stmt = $pdo->prepare("INSERT IGNORE INTO cancel_service (id_user, username,description,status) VALUES (?, ?, ?, ?)");
    $descriptions = "0";
    $Status = "waiting";
    $stmt->execute([$from_id, $nameloc['username'], $descriptions, $Status]);
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (isset($DataUserOut['msg']) && $DataUserOut['msg'] == "User not found") {
        sendmessage($from_id, $textbotlang['users']['status']['userNotFound'], null, 'html');
        step('home', $from_id);
        return;
    }
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['status']['panelNotConnected'], null, 'html');
        step('home', $from_id);
        return;
    }
    #-------------status----------------#
    if ($DataUserOut['online_at'] == "online") {
        $lastonline = $textbotlang['common']['connection']['onlineAlt'];
    } elseif ($DataUserOut['online_at'] == "offline") {
        $lastonline = $textbotlang['common']['connection']['offlineAlt'];
    } else {
        if (isset($DataUserOut['online_at']) && $DataUserOut['online_at'] !== null) {
            $dateString = $DataUserOut['online_at'];
            $lastonline = jdate('Y/m/d H:i:s', strtotime($dateString));
        } else {
            $lastonline = $textbotlang['common']['connection']['notConnectedAlt'];
        }
    }
    $status = $DataUserOut['status'];
    $status_var = [
        'active' => $textbotlang['users']['status']['active'],
        'limited' => $textbotlang['users']['status']['limited'],
        'disabled' => $textbotlang['users']['status']['disabled'],
        'expired' => $textbotlang['users']['status']['expired'],
        'on_hold' => $textbotlang['users']['status']['on_hold'],
        'Unknown' => $textbotlang['users']['status']['unknown'],
        'deactivev' => $textbotlang['users']['status']['disabled'],

    ][$status];
    #--------------[ expire ]---------------#
    $expirationDate = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['users']['status']['unlimited'];
    #-------------[ data_limit ]----------------#
    $LastTraffic = $DataUserOut['data_limit'] ? formatBytes($DataUserOut['data_limit']) : $textbotlang['users']['status']['unlimited'];
    #---------------[ RemainingVolume ]--------------#
    $output = $DataUserOut['data_limit'] - $DataUserOut['used_traffic'];
    $RemainingVolume = $DataUserOut['data_limit'] ? formatBytes($output) : $textbotlang['common']['labels']['unlimitedShort'];
    #---------------[ used_traffic ]--------------#
    $usedTrafficGb = $DataUserOut['used_traffic'] ? formatBytes($DataUserOut['used_traffic']) : $textbotlang['users']['status']['notConsumed'];
    #--------------[ day ]---------------#
    $timeDiff = $DataUserOut['expire'] - time();
    $day = $DataUserOut['expire'] ? floor($timeDiff / 86400) . $textbotlang['users']['status']['day'] : $textbotlang['users']['status']['unlimited'];
    #-----------------------------#
    $textinfoadmin = sprintf($textbotlang['Admin']['reportgroup']['deleteServiceRequest'], $from_id, $username, $nameloc['username'], $status_var, $nameloc['Service_location'], $nameloc['id_invoice'], $lastonline, $usedTrafficGb, $LastTraffic, $RemainingVolume, $expirationDate, $day, $userdata['descritionsremove']);
    $confirmremoveadmin = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['manualDelete'], 'callback_data' => "remoceserviceadminmanual-{$nameloc['id_invoice']}"],
                ['text' => $textbotlang['keyboard']['rejectDelete'], 'callback_data' => "rejectremoceserviceadmin-{$nameloc['id_invoice']}"],
            ],
        ]
    ]);
    foreach ($admin_ids as $admin) {
        sendmessage($admin, $textinfoadmin, $confirmremoveadmin, 'html');
        step("home", $admin);
    }
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['status']['sendrequestsremove'], $keyboard, 'html');
} elseif (preg_match('/transfer_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    if ($nameloc['name_product'] == $textbotlang['common']['labels']['testService4']) {
        sendmessage($from_id, $textbotlang['users']['transfer']['transferNotValid'], null, 'html');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (isset($DataUserOut['status']) && in_array($DataUserOut['status'], ["expired", "limited", "disabled"])) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $nameloc['id_invoice']],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['transfer']['description'], $bakinfos);
    step("getidfortransfer", $from_id);
    savedata("clear", "transfer_invoice", $nameloc['id_invoice']);
} elseif ($user['step'] == "getidfortransfer") {
    if (!rowExists("user", "id", $text)) {
        sendmessage($from_id, $textbotlang['users']['transfer']['notUserTrans'], $backuser, 'HTML');
        return;
    }
    savedata("save", "transfer_to", $text);
    $confirmtransfer = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['confirmTransferService'], 'callback_data' => "confrimtransfers"],
            ],
        ]
    ]);
    sendmessage($from_id, $textbotlang['users']['transfer']['confirm'], $confirmtransfer, 'HTML');
    step("home", $from_id);
} elseif ($datain == "confrimtransfers") {
    $userdata = json_decode((string) $user['Processing_value'], true);
    if (empty($userdata['transfer_invoice']) || empty($userdata['transfer_to'])) {
        return;
    }
    $transferTo = $userdata['transfer_to'];
    if ($from_id == $transferTo) {
        sendmessage($from_id, $textbotlang['users']['transfer']['notSendServiceYou'], $keyboard, 'HTML');
        return;
    }
    if (!rowExists("user", "id", $transferTo)) {
        sendmessage($from_id, $textbotlang['users']['transfer']['notUserTrans'], $keyboard, 'HTML');
        return;
    }
    $id_invoice = $userdata['transfer_invoice'];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    savedata("clear", "transfer_invoice", null);
    update("invoice", "id_user", $transferTo, "id_invoice", $id_invoice);
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "backorder"],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['transfer']['confirmed'], $bakinfos);
    $texttransfer = strtr($textbotlang['users']['transfer']['receivedNotice'], ['{service_username}' => $nameloc['username'], '{from_id}' => $from_id]);
    sendmessage($transferTo, $texttransfer, $keyboard, 'HTML');
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username,value,type,time,price) VALUES (?, ?, ?, ?,?,?)");
    $value = $transferTo;
    $dateacc = date('Y/m/d H:i:s');
    $type = "transfertouser";
    $price = "0";
    $stmt->execute([$from_id, $nameloc['username'], $value, $type, $dateacc, $price]);
} elseif (preg_match('/^usertest_catgroup_(\d+)(?:_(.+))?$/', (string) $datain, $cgM) || preg_match('/^usertest_singleloc(?:_(.+))?$/', (string) $datain, $slPanelM)) {
    require_once __DIR__ . '/core/TestQuotaManager.php';
    $tqCfg = test_quota_get_config();
    $uLangT = (string) ($user['lang'] ?? 'fa');
    $parentCatId = 0;
    $slPanelCode = '';
    if (!empty($cgM)) {
        $parentCatId = (int) $cgM[1];
        $slPanelCode = trim((string) ($cgM[2] ?? ''));
    } else {
        $slPanelCode = trim((string) ($slPanelM[1] ?? ''));
        $defParent = test_quota_singleloc_parent($pdo);
        $parentCatId = is_array($defParent) ? (int) ($defParent['id'] ?? 0) : 0;
    }
    $parentCatRow = $parentCatId > 0 ? select('category', '*', 'id', $parentCatId, 'select') : null;
    $slPanelName = '';
    if ($slPanelCode !== '') {
        $slPanelRow = select('marzban_panel', '*', 'code_panel', $slPanelCode, 'select');
        if (is_array($slPanelRow) && !empty($slPanelRow['name_panel'])) {
            $slPanelName = (string) $slPanelRow['name_panel'];
        }
    }
    $countries = $parentCatId > 0 ? test_quota_category_children($pdo, $parentCatId, $slPanelName) : [];
    if ($slPanelCode === '' && !empty($countries[0]['panel_name'])) {
        $slPanelRow = select('marzban_panel', '*', 'name_panel', (string) $countries[0]['panel_name'], 'select');
        if (is_array($slPanelRow) && !empty($slPanelRow['code_panel'])) {
            $slPanelCode = (string) $slPanelRow['code_panel'];
        }
    }
    if (empty($countries)) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    $rows = [];
    $cur = [];
    foreach ($countries as $c) {
        $cur[] = ['text' => (string) $c['remark'], 'callback_data' => 'locationtest_cat_' . (int) $c['id'], 'style' => 'success'];
        if (count($cur) === 2) {
            $rows[] = $cur;
            $cur = [];
        }
    }
    if (!empty($cur)) {
        $rows[] = $cur;
    }
    $slBackCb = $slPanelCode !== '' ? ('locationtest_' . $slPanelCode) : 'usertestback';
    $rows[] = [['text' => $textbotlang['keyboard']['backToPreviousMenu'] ?? $textbotlang['users']['backbtn'], 'callback_data' => $slBackCb, 'style' => 'danger']];
    $slHrs = (int) $tqCfg['singleloc_hours'];
    $slDurFa = ($slHrs % 24 === 0) ? ((int) ($slHrs / 24) . ' روزه') : ($slHrs . ' ساعته');
    $parentLabelSafe = htmlspecialchars((string) ($parentCatRow['remark'] ?? ''), ENT_QUOTES, 'UTF-8');
    $title = match ($uLangT) {
        'en' => "📌 <b>Select a subcategory for {$parentLabelSafe} test ({$tqCfg['singleloc_mb']}MB • {$slHrs}h):</b>",
        'ar' => "📌 <b>اختر القسم الفرعي لحساب التجربة ({$parentLabelSafe} • {$tqCfg['singleloc_mb']}MB • {$slHrs}h):</b>",
        'ru' => "📌 <b>Выберите подкатегорию для теста {$parentLabelSafe} ({$tqCfg['singleloc_mb']}MB • {$slHrs}ч):</b>",
        'zh' => "📌 <b>选择 {$parentLabelSafe} 测试子分类（{$tqCfg['singleloc_mb']}MB • {$slHrs}h）：</b>",
        default => "📌 <b>گزینه مورد نظر در بخش {$parentLabelSafe} ({$tqCfg['singleloc_mb']} مگابایت • {$slDurFa}) را انتخاب کنید:</b>",
    };
    Editmessagetext($from_id, $message_id, $title, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
    return;
} elseif (preg_match('/^locationtest_cat_(\d+)$/', (string) $datain, $slm)) {
    require_once __DIR__ . '/core/TestQuotaManager.php';
    $catId = (int) $slm[1];
    $catRow = select('category', '*', 'id', $catId, 'select');
    if (!is_array($catRow)) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    $prodStmt = $pdo->prepare("SELECT code_product, Location FROM product WHERE category = ? AND status_product != 'disable' ORDER BY is_custom_volume ASC, id ASC LIMIT 1");
    $prodStmt->execute([(string) $catRow['remark']]);
    $sampleProd = $prodStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sampleProd) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    $marzban_list_get = select('marzban_panel', '*', 'name_panel', (string) $sampleProd['Location'], 'select');
    if (!is_array($marzban_list_get) || ($marzban_list_get['status'] ?? '') !== 'active') {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    if (!in_array($from_id, $admin_ids)) {
        $qCheck = test_quota_check_user($pdo, (string) $from_id, (string) $marzban_list_get['name_panel'], (string) $marzban_list_get['code_panel'], $catRow);
        if (!$qCheck['allowed']) {
            $uLangQ = (string) ($user['lang'] ?? 'fa');
            if ($qCheck['limit'] === 0) {
                $limMsg = match ($uLangQ) {
                    'en' => '⛔ Free test accounts are disabled for this category.',
                    'ar' => '⛔ حسابات التجربة معطّلة لهذه الفئة.',
                    'ru' => '⛔ Бесплатные тесты для этой категории отключены.',
                    'zh' => '⛔ 该分类暂未开放免费测试账号。',
                    default => '⛔ دریافت اکانت تست برای این دسته‌بندی غیرفعال است.',
                };
            } else {
                $limMsg = match ($uLangQ) {
                    'en' => "⚠️ You have reached your test account limit for this section ({$qCheck['used']}/{$qCheck['limit']}).",
                    'ar' => "⚠️ لقد وصلت إلى الحد الأقصى لحسابات التجربة لهذا القسم ({$qCheck['used']}/{$qCheck['limit']}).",
                    'ru' => "⚠️ Вы исчерпали лимит тестовых аккаунтов для этого раздела ({$qCheck['used']}/{$qCheck['limit']}).",
                    'zh' => "⚠️ 您在此分类下的测试账号额度已用完（{$qCheck['used']}/{$qCheck['limit']}）。",
                    default => "⚠️ سقف دریافت اکانت تست شما برای این بخش ({$qCheck['used']}/{$qCheck['limit']}) تکمیل شده است.",
                };
            }
            sendmessage($from_id, $limMsg, $keyboard_buy, 'HTML');
            return;
        }
    }
    deletemessage($from_id, $message_id);
    $tqCfg = test_quota_get_config();
    $testMb = (int) $tqCfg['singleloc_mb'];
    $testHours = (int) $tqCfg['singleloc_hours'];
    $randomString = bin2hex(random_bytes(4));
    $username_ac = strtolower(generateUsername($from_id, $marzban_list_get['MethodUsername'], $user['username'], $randomString, 'sltest', $marzban_list_get['namecustom'], $user['namecustom']));
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_ac);
    if (isset($DataUserOut['username']) || rowExists('invoice', 'username', $username_ac)) {
        $username_ac = random_int(1000000, 9999999) . '_' . $username_ac;
    }
    $datac = [
        'expire' => time() + ($testHours * 3600),
        'data_limit' => $testMb * 1048576,
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'usertest',
    ];
    $invProdName = 'تست • ' . (string) $catRow['remark'];
    $notifctions = json_encode(['volume' => false, 'time' => false]);
    $insInv = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, ?, '0', ?, ?, 'active', ?)");
    $insInv->execute([$from_id, $randomString, $username_ac, time(), $marzban_list_get['name_panel'], $invProdName, $testMb, $testHours, $notifctions]);
    $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], (string) $sampleProd['code_product'], $username_ac, $datac);
    if (!is_array($dataoutput) || empty($dataoutput['username'])) {
        update('invoice', 'Status', 'Unsuccessful', 'id_invoice', $randomString);
        sendmessage($from_id, $textbotlang['users']['usertest']['errorcreat'], $keyboard, 'HTML');
        return;
    }
    $subLink = (string) ($dataoutput['subscription_url'] ?? '');
    $uLangC = (string) ($user['lang'] ?? 'fa');
    $catRemarkSafe = htmlspecialchars((string) $catRow['remark'], ENT_QUOTES, 'UTF-8');
    $subLinkSafe = htmlspecialchars($subLink, ENT_QUOTES, 'UTF-8');
    $text_test = match ($uLangC) {
        'en' => "✅ <b>Test Account Created Successfully</b>\n\n👤 Username: <code>{$username_ac}</code>\n📂 Category: <b>{$catRemarkSafe}</b>\n⏳ Duration: <b>{$testHours}h</b>\n📊 Volume: <b>{$testMb} MB</b>\n\n🔗 Subscription Link:\n<code>{$subLinkSafe}</code>",
        'ar' => "✅ <b>تم إنشاء حساب التجربة بنجاح</b>\n\n👤 اسم المستخدم: <code>{$username_ac}</code>\n📂 الفئة: <b>{$catRemarkSafe}</b>\n⏳ المدة: <b>{$testHours} ساعة</b>\n📊 الحجم: <b>{$testMb} ميجابايت</b>\n\n🔗 رابط الاتصال:\n<code>{$subLinkSafe}</code>",
        'ru' => "✅ <b>Тестовый аккаунт успешно создан</b>\n\n👤 Имя: <code>{$username_ac}</code>\n📂 Категория: <b>{$catRemarkSafe}</b>\n⏳ Срок: <b>{$testHours} ч.</b>\n📊 Трафик: <b>{$testMb} МБ</b>\n\n🔗 Ссылка подписки:\n<code>{$subLinkSafe}</code>",
        'zh' => "✅ <b>免费测试账号创建成功</b>\n\n👤 用户名：<code>{$username_ac}</code>\n📂 分类：<b>{$catRemarkSafe}</b>\n⏳ 时长：<b>{$testHours} 小时</b>\n📊 流量：<b>{$testMb} MB</b>\n\n🔗 订阅链接：\n<code>{$subLinkSafe}</code>",
        default => "✅ <b>اکانت تست با موفقیت ایجاد شد</b>\n\n👤 نام کاربری: <code>{$username_ac}</code>\n📂 دسته‌بندی: <b>{$catRemarkSafe}</b>\n⏳ مدت زمان: <b>{$testHours} ساعت</b>\n📊 حجم سرویس: <b>{$testMb} مگابایت</b>\n\n🔗 لینک اتصال:\n<code>{$subLinkSafe}</code>",
    };
    $kbDone = json_encode([
        'inline_keyboard' => [
            [['text' => match ($uLangC) { 'en' => '📚 View Setup Guide', 'ar' => '📚 عرض دليل الاستخدام', 'ru' => '📚 Инструкция по подключению', 'zh' => '📚 查看使用教程', default => '📚 مشاهده آموزش استفاده' }, 'callback_data' => 'helpbtn', 'style' => 'primary']],
            [['text' => match ($uLangC) { 'en' => '🛍 Buy Full Subscription', 'ar' => '🛍 شراء اشتراك كامل', 'ru' => '🛍 Купить полную подписку', 'zh' => '🛍 购买正式套餐', default => '🛍 خرید اشتراک اصلی' }, 'callback_data' => 'buy', 'style' => 'success']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    if ($subLink !== '' && function_exists('generateQRCode')) {
        $qrFile = generateQRCode($subLink, __DIR__ . '/images.jpg');
        if ($qrFile && is_file($qrFile)) {
            telegram('sendPhoto', [
                'chat_id' => $from_id,
                'photo' => new CURLFile($qrFile),
                'caption' => $text_test,
                'parse_mode' => 'HTML',
                'reply_markup' => $kbDone,
            ]);
            @unlink($qrFile);
        } else {
            sendmessage($from_id, $text_test, $kbDone, 'HTML');
        }
    } else {
        sendmessage($from_id, $text_test, $kbDone, 'HTML');
    }
    if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $reporttest ?: null,
            'text' => "🧪 <b>اکانت تست دسته‌بندی ساخته شد</b>\n👤 کاربر: <code>{$from_id}</code> (@{$username})\n📂 دسته‌بندی: <b>" . htmlspecialchars((string) $catRow['remark'], ENT_QUOTES, 'UTF-8') . "</b>\n🏷 نام کاربری: <code>{$username_ac}</code>\n📊 {$testMb}MB / {$testHours}h",
            'parse_mode' => 'HTML',
        ]);
    }
    return;
} elseif ($user['step'] == "createusertest" || preg_match('/^locationtest_(.*)$/', (string) $datain, $dataget) || $text == $textbotlang['textbot']['userTest'] || $datain == "usertestbtn" || $datain == "usertestback" || $text == "usertest" || $text == "/free") {
    require_once __DIR__ . '/core/TestQuotaManager.php';
    if (!check_active_btn($setting['keyboardmain'], "text_usertest")) {
        sendmessage($from_id, $textbotlang['users']['usertest']['unavailable'], null, 'HTML');
        return;
    }
    $userlimit = select("user", "*", "id", $from_id, "select");
    $tqCfgMain = test_quota_get_config();
    if ($tqCfgMain['global_max'] > 0 && !in_array($from_id, $admin_ids)) {
        $gCntStmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND CAST(price_product AS UNSIGNED) = 0 AND Status != 'Unsuccessful'");
        $gCntStmt->execute([$from_id]);
        if ((int) $gCntStmt->fetchColumn() >= $tqCfgMain['global_max']) {
            sendmessage($from_id, $textbotlang['users']['usertest']['limitwarning'], $keyboard_buy, 'html');
            return;
        }
    } elseif ($userlimit['limit_usertest'] <= 0 && !in_array($from_id, $admin_ids) && $tqCfgMain['global_max'] === 0) {
        // global_max=0 means rely on per-panel/per-category limits below
    }
    if ($setting['get_number'] == "onAuthenticationphone" && $user['step'] != "get_number" && $user['number'] == "none") {
        sendmessage($from_id, $textbotlang['users']['number']['confirming'], $request_contact, 'HTML');
        step('get_number', $from_id);
    }
    if ($user['number'] == "none" && $setting['get_number'] == "onAuthenticationphone")
        return;
    $testPanelStmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE status = 'active' AND TestAccount = 'ONTestAccount' AND (agent = ? OR agent = 'all') ORDER BY display_order, id");
    $testPanelStmt->execute([$user['agent']]);
    $activeTestPanels = $testPanelStmt->fetchAll(PDO::FETCH_ASSOC);
    $locationproduct = count($activeTestPanels);
    if ($locationproduct == 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    $isDirectTest = false;
    if ($locationproduct == 1) {
        $location = $activeTestPanels[0]['code_panel'];
        if (isset($dataget[1]) && str_starts_with((string) $dataget[1], 'direct_')) {
            $isDirectTest = true;
            $location = substr((string) $dataget[1], 7);
        }
    } else {
        if (isset($dataget[1])) {
            if (str_starts_with((string) $dataget[1], 'direct_')) {
                $isDirectTest = true;
                $location = substr((string) $dataget[1], 7);
            } else {
                $location = $dataget[1];
            }
        } elseif ($user['step'] == "createusertest") {
            $location = $user['Processing_value_one'];
            $isDirectTest = true;
        } else {
            if ($datain === 'usertestback') {
                Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_usertest);
            } else {
                sendmessage($from_id, $textbotlang['textbot']['selectLocation'], $list_marzban_usertest, 'html');
            }
            return;
        }
    }
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $location, "select");
    if ($marzban_list_get == false || ($marzban_list_get['status'] ?? '') !== 'active' || $marzban_list_get['TestAccount'] != "ONTestAccount" || in_array($from_id, json_decode($marzban_list_get['hide_user'] ?? '[]', true) ?: [])) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    if (!$isDirectTest && $user['step'] != "createusertest") {
        $panelParentCats = test_quota_panel_parent_categories($pdo, (string) $marzban_list_get['name_panel']);
        if (!empty($panelParentCats)) {
            $uLangT = (string) ($user['lang'] ?? 'fa');
            $pTestHours = max(1, (int) ($marzban_list_get['time_usertest'] ?: ($setting['time_usertest'] ?? 24)));
            $pTestMb = max(50, (int) ($marzban_list_get['val_usertest'] ?: ($setting['val_usertest'] ?? 200)));
            $pDurFa = ($pTestHours % 24 === 0) ? ((int) ($pTestHours / 24) . ' روزه') : ($pTestHours . ' ساعته');
            $slHrs = (int) $tqCfgMain['singleloc_hours'];
            $slDurFa = ($slHrs % 24 === 0) ? ((int) ($slHrs / 24) . ' روزه') : ($slHrs . ' ساعته');
            $pNameSafe = htmlspecialchars((string) $marzban_list_get['name_panel'], ENT_QUOTES, 'UTF-8');
            $normalTestLbl = match ($uLangT) {
                'en' => "⚡ Standard {$marzban_list_get['name_panel']} Test ({$pTestMb}MB • {$pTestHours}h)",
                'ar' => "⚡ تجربة {$marzban_list_get['name_panel']} العادية ({$pTestMb}MB • {$pTestHours}h)",
                'ru' => "⚡ Обычный тест {$marzban_list_get['name_panel']} ({$pTestMb}MB • {$pTestHours}ч)",
                'zh' => "⚡ 标准 {$marzban_list_get['name_panel']} 测试（{$pTestMb}MB • {$pTestHours}h）",
                default => "⚡ تست عادی {$marzban_list_get['name_panel']} ({$pTestMb} مگابایت • {$pDurFa})",
            };
            $subTitle = match ($uLangT) {
                'en' => "📌 <b>Select test category for {$pNameSafe}:</b>",
                'ar' => "📌 <b>اختر فئة التجربة لـ {$pNameSafe}:</b>",
                'ru' => "📌 <b>Выберите категорию теста {$pNameSafe}:</b>",
                'zh' => "📌 <b>选择 {$pNameSafe} 测试分类：</b>",
                default => "📌 <b>نوع سرویس تست {$pNameSafe} را انتخاب نمایید:</b>",
            };
            $subRows = [
                [['text' => $normalTestLbl, 'callback_data' => 'locationtest_direct_' . $marzban_list_get['code_panel'], 'style' => 'success']],
            ];
            foreach ($panelParentCats as $pCat) {
                $catLbl = match ($uLangT) {
                    'en', 'ar', 'zh' => (string) $pCat['remark'] . " ({$tqCfgMain['singleloc_mb']}MB • {$slHrs}h)",
                    'ru' => (string) $pCat['remark'] . " ({$tqCfgMain['singleloc_mb']}MB • {$slHrs}ч)",
                    default => (string) $pCat['remark'] . " ({$tqCfgMain['singleloc_mb']} مگابایت • {$slDurFa})",
                };
                $subRows[] = [
                    ['text' => $catLbl, 'callback_data' => 'usertest_catgroup_' . (int) $pCat['id'] . '_' . $marzban_list_get['code_panel'], 'style' => 'primary'],
                ];
            }
            $subRows[] = [
                ['text' => ($locationproduct > 1 ? ($textbotlang['keyboard']['backToPreviousMenu'] ?? $textbotlang['users']['backbtn']) : $textbotlang['users']['backbtn']), 'callback_data' => ($locationproduct > 1 ? 'usertestback' : 'backuser'), 'style' => 'danger'],
            ];
            $subKb = json_encode(['inline_keyboard' => $subRows], JSON_UNESCAPED_UNICODE);
            if (is_string($datain) && (str_starts_with($datain, 'locationtest_') || str_starts_with($datain, 'usertest_'))) {
                Editmessagetext($from_id, $message_id, $subTitle, $subKb);
            } else {
                sendmessage($from_id, $subTitle, $subKb, 'HTML');
            }
            return;
        }
    }
    if (!in_array($from_id, $admin_ids)) {
        $qPanelCheck = test_quota_check_user($pdo, (string) $from_id, (string) $marzban_list_get['name_panel'], (string) $marzban_list_get['code_panel'], null);
        if (!$qPanelCheck['allowed']) {
            $uLangQ = (string) ($user['lang'] ?? 'fa');
            if ($qPanelCheck['limit'] === 0) {
                $limMsg = match ($uLangQ) {
                    'en' => '⛔ Free test accounts are disabled for this service.',
                    'ar' => '⛔ حسابات التجربة معطّلة لهذه الخدمة.',
                    'ru' => '⛔ Бесплатные тесты для этого сервиса отключены.',
                    'zh' => '⛔ 该服务暂未开放免费测试账号。',
                    default => '⛔ دریافت اکانت تست برای این سرویس غیرفعال است.',
                };
            } else {
                $limMsg = match ($uLangQ) {
                    'en' => "⚠️ You have reached your test account limit for this service ({$qPanelCheck['used']}/{$qPanelCheck['limit']}).",
                    'ar' => "⚠️ لقد وصلت إلى الحد الأقصى لحسابات التجربة لهذه الخدمة ({$qPanelCheck['used']}/{$qPanelCheck['limit']}).",
                    'ru' => "⚠️ Вы исчерпали лимит тестовых аккаунтов для этого сервиса ({$qPanelCheck['used']}/{$qPanelCheck['limit']}).",
                    'zh' => "⚠️ 您在该服务下的测试账号额度已用完（{$qPanelCheck['used']}/{$qPanelCheck['limit']}）。",
                    default => "⚠️ سقف دریافت اکانت تست شما برای این سرویس ({$qPanelCheck['used']}/{$qPanelCheck['limit']}) تکمیل شده است.",
                };
            }
            sendmessage($from_id, $limMsg, $keyboard_buy, 'HTML');
            return;
        }
    }
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        if ($user['step'] != "createusertest") {
            step('createusertest', $from_id);
            update("user", "Processing_value_one", $location, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
            return;
        }
    } else {
        $name_panel = $location;
    }
    if ($user['step'] == "createusertest") {
        $name_panel = $user['Processing_value_one'];
        if (!preg_match('~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i', $text)) {
            sendmessage($from_id, $textbotlang['users']['invalidusername'], $backuser, 'HTML');
            return;
        }
    } else {
        deletemessage($from_id, $message_id);
    }
    if ($marzban_list_get['type'] == "Manualsale") {
        $stmt = $pdo->prepare("SELECT * FROM manualsell WHERE codepanel = :codepanel AND codeproduct = :codeproduct AND status = 'active'");
        $value = "usertest";
        $stmt->bindParam(':codepanel', $marzban_list_get['code_panel']);
        $stmt->bindParam(':codeproduct', $value);
        $stmt->execute();
        $configexits = $stmt->rowCount();
        if (intval($configexits) == 0) {
            sendmessage($from_id, $textbotlang['users']['sell']['stockFinished'], null, 'HTML');
            return;
        }
    }
    $limit_usertest = $userlimit['limit_usertest'] - 1;
    update("user", "limit_usertest", $limit_usertest, "id", $from_id);
    $randomString = bin2hex(random_bytes(4));
    $text = strtolower($text);
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $name_panel, "select");
    $text = strtolower($text);
    $username_ac = generateUsername($from_id, $marzban_list_get['MethodUsername'], $user['username'], $randomString, $text, $marzban_list_get['namecustom'], $user['namecustom']);
    $username_ac = strtolower($username_ac);
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_ac);
    $random_number = random_int(1000000, 9999999);
    if (isset($DataUserOut['username']) || rowExists("invoice", "username", $username_ac)) {
        $username_ac = $random_number . "_" . $username_ac;
    }
    $testHours = max(1, (int) ($marzban_list_get['time_usertest'] ?: ($setting['time_usertest'] ?? 24)));
    $testMb = max(50, (int) ($marzban_list_get['val_usertest'] ?: ($setting['val_usertest'] ?? 200)));
    $datac = array(
        'expire' => time() + ($testHours * 3600),
        'data_limit' => $testMb * 1048576,
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'usertest'
    );
    $date = time();
    $notifctions = json_encode(array(
        'volume' => false,
        'time' => false,
    ));
    $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username,time_sell, Service_location, name_product, price_product, Volume, Service_time,Status,notifctions) VALUES (?, ?,  ?, ?, ?, ?, ?,?,?,?,?)");
    $Status = "active";
    $info_product['name_product'] = $textbotlang['common']['labels']['testService5'];
    $info_product['price_product'] = "0";
    $Status = "active";
    $stmt->execute([$from_id, $randomString, $username_ac, $date, $marzban_list_get['name_panel'], $info_product['name_product'], $info_product['price_product'], $testMb, $testHours, $Status, $notifctions]);
    $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], "usertest", $username_ac, $datac);
    if (!is_array($dataoutput) || empty($dataoutput['username'])) {
        $dataoutput['msg'] = json_encode($dataoutput['msg'] ?? $dataoutput ?? 'unknown error');
        sendmessage($from_id, $textbotlang['users']['usertest']['errorcreat'], $keyboard, 'html');
        $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorTestAccountCreate'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $texterros,
                'parse_mode' => "HTML"
            ]);
        }
        step('home', $from_id);
        update("invoice", "Status", "Unsuccessful", "id_invoice", $randomString);
        update("user", "limit_usertest", $userlimit['limit_usertest'], "id", $from_id);
        return;
    }
    $output_config_link = "";
    $config = "";
    $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
    if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
        for ($i = 0; $i < count($dataoutput['configs']); ++$i) {
            $output_config_link .= "\n" . $dataoutput['configs'][$i];
        }
    }

    $usertestinfo = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => "helpbtn"],
            ]
        ]
    ]);
    if ($marzban_list_get['type'] == "WGDashboard") {
        $textbotlang['textbot']['afterText'] = $textbotlang['users']['sell']['created'];
    }
    $textbotlang['textbot']['afterText'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterText'];
    $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterText']);
    $textcreatuser = str_replace('{name_service}', $textbotlang['common']['labels']['test'], $textcreatuser);
    $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
    $textcreatuser = str_replace('{day}', (string) $testHours, $textcreatuser);
    $textcreatuser = str_replace('{volume}', (string) $testMb, $textcreatuser);
    $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
    $textcreatuser = str_replace('{links}', $config, $textcreatuser);
    $textcreatuser = str_replace('{links2}', $output_config_link, $textcreatuser);
    if ($marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
        $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
        update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $randomString);
    }
    sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $usertestinfo, $textcreatuser, $randomString, wireguard: $dataoutput['wireguard'] ?? []);
    sendmessage($from_id, $textbotlang['users']['selectoption'], $keyboard, 'HTML');
    step('home', $from_id);
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
        $value = intval($user['number_username']) + 1;
        update("user", "number_username", $value, "id", $from_id);
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($setting['numbercount']) + 1;
            config_set('setting', "numbercount", $value);
        }
    }
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id],
            ],
        ]
    ]);
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['testAccountCreated'], $from_id, $username, $username_ac, $first_name, $marzban_list_get['name_panel'], $testHours, $testMb, $randomString, $user['agent'], $user['number'], $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $reporttest,
            'text' => $text_report,
            'parse_mode' => "HTML",
            'reply_markup' => $Response
        ]);
    }
} elseif ($text == $textbotlang['textbot']['help'] || $datain == "helpbtn" || $datain == "helpbtns" || $text == "/help" || $text == "help") {
    if (!check_active_btn($setting['keyboardmain'], "text_help")) {
        sendmessage($from_id, $textbotlang['users']['help']['disablehelp'], null, 'HTML');
        return;
    }
    if ($setting['categoryhelp'] == "1") {
        if ($datain == "helpbtns") {
            Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategoryShort'], $json_list_helpـcategory, 'HTML');
        } else {
            sendmessage($from_id, $textbotlang['users']['sell']['selectCategoryShort'], $json_list_helpـcategory, 'HTML');
        }
    } else {
        $helplist = select("help", "*", null, null, "fetchAll");
        $helpidos = ['inline_keyboard' => []];
        foreach ($helplist as $result) {
            $helpidos['inline_keyboard'][] = [
                ['text' => $result['name_os'], 'callback_data' => "helpos_{$result['id']}"]
            ];
        }
        if ($setting['linkappstatus'] == "1") {
            $helpidos['inline_keyboard'][] = [
                ['text' => $textbotlang['keyboard']['appDownloadLink'], 'callback_data' => "linkappdownlod"],
            ];
        }
        $helpidos['inline_keyboard'][] = [
            ['text' => $textbotlang['users']['backmenu'], 'callback_data' => "backuser"],
        ];
        $json_list_help = json_encode($helpidos);
        if ($datain == "helpbtns") {
            Editmessagetext($from_id, $message_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
        } else {
            sendmessage($from_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
        }
    }
} elseif (preg_match('/^helpctg_([0-9a-f]+)/', $datain, $dataget) || preg_match('/^helpctgoryـ(.*)/', $datain, $dataget)) {
    if (isset($helpCategoryMap) && isset($helpCategoryMap[$dataget[1]])) {
        $helpCategoryName = $helpCategoryMap[$dataget[1]];
    } else {
        $helpCategoryName = $dataget[1];
    }
    $helplist = select("help", "*", "category", $helpCategoryName, "fetchAll");
    $helpidos = ['inline_keyboard' => []];
    foreach ($helplist as $result) {
        $helpidos['inline_keyboard'][] = [
            ['text' => $result['name_os'], 'callback_data' => "helpos_{$result['id']}"]
        ];
    }
    $helpidos['inline_keyboard'][] = [
        ['text' => $textbotlang['users']['backmenu'], 'callback_data' => "helpbtns"],
    ];
    $json_list_help = json_encode($helpidos);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
} elseif (preg_match('/^helpos_(.*)/', $datain, $dataget)) {
    deletemessage($from_id, $message_id);
    $backinfoss = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "helpbtns"],
            ]
        ]
    ]);
    $helpid = $dataget[1];
    $helpdata = select("help", "*", "id", $helpid, "select");
    if ($helpdata !== false) {
        if (strlen($helpdata['Media_os']) != 0) {
            if ($helpdata['type_Media_os'] == "video") {
                $backinfoss = json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "helpbtn"],
                        ]
                    ]
                ]);
                telegram('sendvideo', [
                    'chat_id' => $from_id,
                    'video' => $helpdata['Media_os'],
                    'caption' => $helpdata['Description_os'],
                    'reply_markup' => $backinfoss,
                    'parse_mode' => "HTML"
                ]);
            } elseif ($helpdata['type_Media_os'] == "document") {
                $backinfoss = json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "helpbtn"],
                        ]
                    ]
                ]);
                telegram('sendDocument', [
                    'chat_id' => $from_id,
                    'document' => $helpdata['Media_os'],
                    'caption' => $helpdata['Description_os'],
                    'reply_markup' => $backinfoss,
                    'parse_mode' => "HTML"
                ]);
            } elseif ($helpdata['type_Media_os'] == "photo") {
                $backinfoss = json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "helpbtn"],
                        ]
                    ]
                ]);
                telegram('sendphoto', [
                    'chat_id' => $from_id,
                    'photo' => $helpdata['Media_os'],
                    'caption' => $helpdata['Description_os'],
                    'reply_markup' => $backinfoss,
                    'parse_mode' => "HTML"
                ]);
            }
        } else {
            $backinfoss = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "helpbtn", 'style' => 'danger'],
                    ]
                ]
            ], JSON_UNESCAPED_UNICODE);
            sendmessage($from_id, $helpdata['Description_os'], $backinfoss, 'HTML');
        }
    }
} elseif ($text == $textbotlang['textbot']['support'] || $datain == "supportbtns" || $text == "/support") {
    if (!check_active_btn($setting['keyboardmain'], "text_support")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    if ($datain == "supportbtns") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['support']['btnsupport'], $supportoption);
    } else {
        sendmessage($from_id, $textbotlang['users']['support']['btnsupport'], $supportoption, 'HTML');
    }
} elseif ($datain == "support") {
    $depKb = json_decode((string) $list_departman, true);
    if (bot_feature_enabled('feature_error_scanner', true) && is_array($depKb) && isset($depKb['inline_keyboard']) && is_file(__DIR__ . '/core/DelightI18n.php')) {
        require_once __DIR__ . '/core/DelightI18n.php';
        array_unshift($depKb['inline_keyboard'], [['text' => delight_t('btn_scanner_fast', (string) ($user['lang'] ?? 'fa')), 'callback_data' => 'error_scan_start', 'style' => 'success']]);
        $list_departman = json_encode($depKb, JSON_UNESCAPED_UNICODE);
    }
    Editmessagetext($from_id, $message_id, $textbotlang['users']['support']['selectDepartment'], $list_departman, 'HTML');
} elseif (preg_match('/^departman_(.*)/', $datain, $dataget)) {
    $iddeparteman = $dataget[1];
    savedata("clear", "iddeparteman", $iddeparteman);
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['support']['sendMessage'], $backuser, 'HTML');
    step("gettextticket", $from_id);
} elseif ($user['step'] == "gettextticket" && $text) {
    $userdata = json_decode($user['Processing_value'], true);
    $departeman = select("departman", "*", "id", $userdata['iddeparteman'], "select");
    $time = date('Y/m/d H:i:s');
    $timejalali = jdate('Y/m/d H:i:s');
    $randomString = bin2hex(random_bytes(4));
    $stmt = $pdo->prepare("INSERT IGNORE INTO support_message (Tracking,idsupport,iduser,name_departman,text,time,status) VALUES (:Tracking,:idsupport,:iduser,:name_departman,:text,:time,:status)");
    $status = "Unseen";
    $stmt->bindParam(':Tracking', $randomString);
    $stmt->bindParam(':idsupport', $departeman['idsupport']);
    $stmt->bindParam(':iduser', $from_id);
    $stmt->bindParam(':name_departman', $departeman['name_departman']);
    $stmt->bindParam(':text', $text, PDO::PARAM_STR);
    $stmt->bindParam(':time', $time);
    $stmt->bindParam(':status', $status);
    $stmt->execute();
    if ($photo) {
        sendphoto($departeman['idsupport'], $photoid, null);
    }
    if ($video) {
        sendvideo($departeman['idsupport'], $videoid, null);
    }
    $textsuppoer = sprintf($textbotlang['Admin']['reportgroup']['supportMessage'], $from_id, $from_id, $timejalali, $username, $departeman['name_departman'], $text, $caption);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Responsesupport_' . $randomString, 'style' => 'primary'],
            ],
            [
                ['text' => '👤 مشاهده اطلاعات کاربر', 'callback_data' => 'manageuser_' . $from_id, 'style' => 'success'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    sendmessage($departeman['idsupport'], $textsuppoer, $Response, 'HTML');
    sendmessage($from_id, $textbotlang['users']['support']['sentForReview'], $keyboard, 'HTML');
    step("home", $from_id);
    step("home", $departeman['idsupport']);
} elseif (preg_match('/Responsesupport_(\w+)/', $datain, $dataget)) {
    $idtraking = $dataget[1];
    $trakingdetail = select("support_message", "*", "Tracking", $idtraking);
    if ($trakingdetail['status'] == "Answered") {
        sendmessage($from_id, $textbotlang['Admin']['messageBulk']['answeredByOther'], null, 'HTML');
        return;
    }
    sendmessage($from_id, $textbotlang['users']['support']['sendMessageText'], $backuser, 'HTML');
    update("user", "Processing_value", $idtraking, "id", $from_id);
    step("getextsupport", $from_id);
} elseif ($user['step'] == "getextsupport") {
    $trakingdetail = select("support_message", "*", "Tracking", $user['Processing_value']);
    $time = date('Y/m/d H:i:s');
    update("support_message", "status", "Answered", "Tracking", $user['Processing_value']);
    update("support_message", "result", $text, "Tracking", $user['Processing_value']);
    $textSendAdminToUser = sprintf($textbotlang['users']['support']['messageFromAdmin'], $text);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Responsesusera_' . $trakingdetail['Tracking']],
            ],
        ]
    ]);
    sendmessage($trakingdetail['iduser'], $textSendAdminToUser, $Response, 'HTML');
    sendmessage($from_id, $textbotlang['users']['support']['sentSuccess'], null, 'HTML');
    step("home", $from_id);
} elseif (preg_match('/Responsesusera_(\w+)/', $datain, $dataget)) {
    $idtraking = $dataget[1];
    sendmessage($from_id, $textbotlang['users']['support']['sendMessageText'], $backuser, 'HTML');
    update("user", "Processing_value", $idtraking, "id", $from_id);
    step("getextuserfors", $from_id);
} elseif ($user['step'] == "getextuserfors") {
    $trakingdetail = select("support_message", "*", "Tracking", $user['Processing_value']);
    step("home", $from_id);
    $time = date('Y/m/d H:i:s');
    $timejalali = jdate('Y/m/d H:i:s');
    Editmessagetext($from_id, $message_id, $text_inline, json_encode(['inline_keyboard' => []]));
    $randomString = bin2hex(random_bytes(4));
    $stmt = $pdo->prepare("INSERT IGNORE INTO support_message (Tracking,idsupport,iduser,name_departman,text,time,status) VALUES (:Tracking,:idsupport,:iduser,:name_departman,:text,:time,:status)");
    $status = "Customerresponse";
    $stmt->bindParam(':Tracking', $randomString);
    $stmt->bindParam(':idsupport', $trakingdetail['idsupport']);
    $stmt->bindParam(':iduser', $trakingdetail['iduser']);
    $stmt->bindParam(':name_departman', $trakingdetail['name_departman']);
    $stmt->bindParam(':text', $text, PDO::PARAM_STR);
    $stmt->bindParam(':time', $time);
    $stmt->bindParam(':status', $status);
    $stmt->execute();
    $textsuppoer = sprintf($textbotlang['Admin']['reportgroup']['supportMessage2'], $from_id, $from_id, $timejalali, $username, $trakingdetail['name_departman'], $text);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Responsesupport_' . $randomString, 'style' => 'primary'],
            ],
            [
                ['text' => '👤 مشاهده اطلاعات کاربر', 'callback_data' => 'manageuser_' . $from_id, 'style' => 'success'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    if ($photo) {
        sendphoto($trakingdetail['idsupport'], $photoid, null);
    }
    if ($video) {
        sendvideo($trakingdetail['idsupport'], $videoid, null);
    }
    sendmessage($trakingdetail['idsupport'], $textsuppoer, $Response, 'HTML');
    sendmessage($from_id, $textbotlang['users']['support']['sentForRequestReview'], null, 'HTML');
} elseif ($datain == "fqQuestions") {
    sendmessage($from_id, $textbotlang['textbot']['faqDesc'], null, 'HTML');
} elseif ($text == $textbotlang['textbot']['accountWallet'] || $datain == "account" || $text == "/wallet") {
    $dateacc = jdate('Y/m/d');
    $current_time = time();
    $timeacc = jdate('H:i:s', $current_time);
    if ($user['codeInvitation'] == null) {
        $randomString = bin2hex(random_bytes(6));
        update("user", "codeInvitation", $randomString, "id", $from_id);
        $user['codeInvitation'] = $randomString;
    }
    $first_name = htmlspecialchars($first_name);
    $Balanceuser = number_format($user['Balance'], 0);
    if ($user['number'] == "none") {
        $numberphone = $textbotlang['common']['labels']['notSent'];
    } else {
        $numberphone = $user['number'];
    }
    if ($user['number'] == "confrim number by admin") {
        $numberphone = $textbotlang['common']['labels']['confirmedByAdminAlt'];
    } else {
        $numberphone = $numberphone;
    }
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :id_user AND name_product != :mp1 AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold')");
    $stmt->bindValue(':mp1', $textbotlang['common']['labels']['testServiceName'], PDO::PARAM_STR);
    $stmt->bindValue(':id_user', $from_id, PDO::PARAM_INT);
    $stmt->execute();
    $countorder = $stmt->rowCount();
    $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE id_user = :from_id AND payment_Status = 'paid'");
    $stmt->execute([
        ':from_id' => $from_id
    ]);
    $countpayment = $stmt->rowCount();
    $groupuser = [
        'f' => $textbotlang['common']['roles']['normalAlt'],
        'n' => $textbotlang['common']['roles']['agentAlt'],
        'n2' => $textbotlang['common']['roles']['advancedAgentAlt'],
    ][$user['agent']];
    $userjoin = jdate('Y/m/d H:i:s', $user['register']);
    if (intval($setting['scorestatus']) == 1) {
        $textscore = strtr($textbotlang['users']['affiliates']['accountScore'], ['{score}' => $user['score']]);
    } else {
        $textscore = "";
    }
    $textinvite = "";
    if ($setting['verifybucodeuser'] == "onverify" and $setting['verifystart'] == "onverify") {
        $textscore = sprintf($textbotlang['users']['affiliates']['referralLink'], $usernamebot, $user['codeInvitation']);
    }
    $text_account = sprintf($textbotlang['users']['account']['info'], $from_id, $first_name, $user['codeInvitation'], $numberphone, $userjoin, $Balanceuser, $countorder, $countpayment, $user['affiliatescount'], $groupuser, $textscore, $textinvite, $dateacc, $timeacc);
    if ($datain == "account") {
        Editmessagetext($from_id, $message_id, $text_account, $keyboardPanel);
    } else {
        sendmessage($from_id, $text_account, $keyboardPanel, 'HTML');
    }
    step('home', $from_id);
    return;
} elseif (($text == $textbotlang['textbot']['sell'] || $datain == "buy" || $datain == "buyback" || $text == "/buy" || $text == "buy") && $statusnote) {
    if ($setting['get_number'] == "onAuthenticationphone" && $user['step'] != "get_number" && $user['number'] == "none") {
        sendmessage($from_id, $textbotlang['users']['number']['confirming'], $request_contact, 'HTML');
        step('get_number', $from_id);
    }
    if ($user['number'] == "none" && $setting['get_number'] == "onAuthenticationphone")
        return;
    if (!check_active_btn($setting['keyboardmain'], "text_sell")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    if ($datain == "buy") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['notestep'], $backuser);
    } elseif ($datain == "buyback") {
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['sell']['notestep'], $backuser, 'HTML');
    } else {
        sendmessage($from_id, $textbotlang['users']['sell']['notestep'], $backuser, 'HTML');
    }
    step("statusnamecustom", $from_id);
    return;
} elseif ($text == $textbotlang['textbot']['sell'] || $datain == "buy" || $datain == "buybacktow" || $datain == "buyback" || $text == "/buy" || $text == "buy" || $user['step'] == "statusnamecustom") {
    if (!in_array($from_id, $admin_ids) && !bot_sales_enabled($setting)) {
        sendmessage($from_id, bot_t('sales_paused', $user['lang'] ?? 'fa'), $keyboard, 'HTML');
        return;
    }
    if (!in_array($from_id, $admin_ids)) {
        $buyLim = bot_check_daily_buy_limit($pdo, (string) $from_id, $setting);
        if (!$buyLim['allowed']) {
            sendmessage($from_id, bot_t('daily_buy_limit', $user['lang'] ?? 'fa', ['used' => $buyLim['used'], 'limit' => $buyLim['limit']]), $keyboard, 'HTML');
            return;
        }
    }
    if (!check_active_btn($setting['keyboardmain'], "text_sell")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    $locationproduct = $pdo->prepare("SELECT * FROM marzban_panel  WHERE status = 'active' AND (agent = ? OR agent = 'all') ORDER BY display_order, id");
    $locationproduct->bindValue(1, $user['agent'], PDO::PARAM_STR);
    $locationproduct->execute();
    if (($locationproduct)->rowCount() == 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    if ($setting['get_number'] == "onAuthenticationphone" && $user['step'] != "get_number" && $user['number'] == "none") {
        sendmessage($from_id, $textbotlang['users']['number']['confirming'], $request_contact, 'HTML');
        step('get_number', $from_id);
    }
    if ($user['number'] == "none" && $setting['get_number'] == "onAuthenticationphone")
        return;
    #-----------------------#
    if (($locationproduct)->rowCount() == 1) {
        $location = ($locationproduct)->fetch(PDO::FETCH_ASSOC)['name_panel'];
        $locationproduct = select("marzban_panel", "*", "name_panel", $location, "select");
        if ($locationproduct['hide_user'] != null) {
            $list_user = json_decode($locationproduct['hide_user'], true);
            if (in_array($from_id, $list_user)) {
                sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
                return;
            }
        }
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE (status = 'active' OR status = 'end_of_time' OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') AND Service_location = :mp2");
        $stmt->execute([':mp2' => $location]);
        $countinovoice = $stmt->rowCount();
        if (is_numeric($locationproduct['limit_panel'])) {
            if ($countinovoice >= intval($locationproduct['limit_panel'])) {
                sendmessage($from_id, $textbotlang['users']['sell']['capacityFull'], null, 'HTML');
                return;
            }
        }
        if ($user['step'] == "statusnamecustom") {
            savedata('clear', "nameconfig", $text);
            savedata('save', "name_panel", $location);
            step("home", $from_id);
        } else {
            savedata('clear', "name_panel", $location);
        }
        if ($setting['statuscategory'] == "offcategory") {
            $marzban_list_get = $locationproduct;
            $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
            $custompricevalue = $eextraprice[$user['agent']];
            $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
            $mainvolume = $mainvolume[$user['agent']];
            $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
            $maxvolume = $maxvolume[$user['agent']];
            $nullproduct = select("product", "*", null, null, "count");
            if ($nullproduct == 0) {
                $textcustom = sprintf($textbotlang['users']['sell']['customVolumePrompt3'], $custompricevalue, $mainvolume, $maxvolume);
                sendmessage($from_id, $textcustom, $backuser, 'html');
                step('gettimecustomvol', $from_id);
                return;
            }
            if ($setting['statuscategorygenral'] == "oncategorys") {
                $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
                if ($statusnote) {
                    $backtarget = "buyback";
                } else {
                    $backtarget = "backuser";
                }
                if ($datain == "buy") {
                    Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategory'], KeyboardCategory($location, $user['agent'], $backtarget));
                } else {
                    sendmessage($from_id, $textbotlang['users']['sell']['selectCategory'], KeyboardCategory($location, $user['agent'], $backtarget), 'HTML');
                }
            } else {
                $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent ORDER BY display_order, id";
                $queryParams = [':loc' => $location, ':agent' => $user['agent']];
                $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
                $statuscustomvolume = json_decode($marzban_list_get['customvolume'], true)[$user['agent']];
                if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
                    $datakeyboard = "prodcutservices_";
                } else {
                    $datakeyboard = "prodcutservice_";
                }
                if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale") {
                    $statuscustom = true;
                } else {
                    $statuscustom = false;
                }
                $textproduct = $textbotlang['users']['sell']['serviceSelectFirst'];
                if ($datain == "buy") {
                    Editmessagetext($from_id, $message_id, $textproduct, KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, "backuser", null, "customsellvolume", $queryParams));
                } else {
                    sendmessage($from_id, $textproduct, KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, "backuser", null, "customsellvolume", $queryParams), 'HTML');
                }
            }
        } else {
            $nullproduct = select("product", "*", null, null, "count");
            if ($nullproduct == 0) {
                sendmessage($from_id, $textbotlang['users']['sell']['nullProduct'], null, 'HTML');
                return;
            }
            $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
            $statuscustom = false;
            $statuscustomvolume = json_decode($marzban_list_get['customvolume'], true)[$user['agent']];
            if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale")
                $statuscustom = true;
            if ($statusnote) {
                $back = "buyback";
            } else {
                $back = "backuser";
            }
            $monthkeyboard = keyboardTimeCategory($marzban_list_get['name_panel'], $user['agent'], "productmonth_", $back, $statuscustom, false);
            if ($datain == "buy" || $datain == "buybacktow") {
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectDuration'], $monthkeyboard);
            } else {
                sendmessage($from_id, $textbotlang['users']['sell']['selectDuration'], $monthkeyboard, 'HTML');
            }
        }
        return;
    }
    if ($user['step'] == "statusnamecustom") {
        savedata('clear', "nameconfig", $text);
        step("home", $from_id);
    }
    if ($datain == "buy" || $datain == "buybacktow" || $datain == "buyback") {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user);
    } else {
        sendmessage($from_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user, 'HTML');
    }
} elseif (preg_match('/^location_(.*)/', $datain, $dataget) || $datain == "backproduct") {
    $userdate = json_decode($user['Processing_value'], true);
    if ($datain != "backproduct") {
        $location = select("marzban_panel", "*", "code_panel", $dataget[1], "select")['name_panel'];
    } else {
        $location = $userdate['name_panel'];
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE (status = 'active' OR status = 'end_of_time' OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') AND  Service_location = :mp2");
    $stmt->execute([':mp2' => $marzban_list_get['name_panel']]);
    $countinovoice = $stmt->rowCount();
    if (is_numeric($marzban_list_get['limit_panel'])) {
        if ($countinovoice >= intval($marzban_list_get['limit_panel'])) {
            sendmessage($from_id, $textbotlang['users']['sell']['panelCapacityFull'], null, 'HTML');
            return;
        }
    }
    if ($statusnote) {
        savedata('save', "name_panel", $location);
    } else {
        savedata('clear', "name_panel", $location);
    }
    $nullproduct = select("product", "*", null, null, "count");
    if ($nullproduct == 0) {
        $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
        $custompricevalue = $eextraprice[$user['agent']];
        $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
        $mainvolume = $mainvolume[$user['agent']];
        $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
        $maxvolume = $maxvolume[$user['agent']];
        $textcustom = sprintf($textbotlang['users']['sell']['customVolumePrompt4'], $custompricevalue, $mainvolume, $maxvolume);
        sendmessage($from_id, $textcustom, $backuser, 'html');
        step('gettimecustomvol', $from_id);
        return;
    }
    $activePanelCount = $pdo->prepare("SELECT COUNT(*) FROM marzban_panel WHERE status = 'active' AND (agent = :agent OR agent = 'all')");
    $activePanelCount->execute([':agent' => $user['agent']]);
    $panelBack = $activePanelCount->fetchColumn() == 1 ? ($statusnote ? "buyback" : "backuser") : "buybacktow";
    if ($setting['statuscategory'] == "offcategory") {
        if ($setting['statuscategorygenral'] == "oncategorys") {
            $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
            $catKbJson = KeyboardCategory($location, $user['agent'], $panelBack);
            $catKb = json_decode($catKbJson, true);
            $catButtons = array_slice($catKb['inline_keyboard'] ?? [], 0, -1);
            // Also include uncategorized products (e.g. custom-volume plans) below categories so none are hidden
            $uncatQuery = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND (category IS NULL OR category = '') ORDER BY display_order, id";
            $uncatParams = [':loc' => $location, ':agent' => $user['agent']];
            $datakeyboard = in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)
                ? "prodcutservices_"
                : "prodcutservice_";
            $uncatKb = json_decode(KeyboardProduct($marzban_list_get['name_panel'], $uncatQuery, $user['pricediscount'], $datakeyboard, false, $panelBack, null, "customsellvolume", $uncatParams), true);
            $uncatButtons = array_slice($uncatKb['inline_keyboard'] ?? [], 0, -1);
            if (!empty($catButtons) && !empty($uncatButtons)) {
                $mergedLocKb = json_encode([
                    'inline_keyboard' => array_merge(
                        $catButtons,
                        $uncatButtons,
                        [[['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $panelBack]]]
                    )
                ]);
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategory'], $mergedLocKb);
            } elseif (!empty($catButtons)) {
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategory'], $catKbJson);
            } else {
                $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent ORDER BY display_order, id";
                $queryParams = [':loc' => $location, ':agent' => $user['agent']];
                $statuscustomvolume = json_decode((string) ($marzban_list_get['customvolume'] ?? '[]'), true)[$user['agent']] ?? null;
                $statuscustom = ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale");
                Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['serviceSelect'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, $panelBack, null, "customsellvolume", $queryParams));
            }
        } else {
            $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent ORDER BY display_order, id";
            $queryParams = [':loc' => $location, ':agent' => $user['agent']];
            $statuscustomvolume = json_decode((string) ($marzban_list_get['customvolume'] ?? '[]'), true)[$user['agent']] ?? null;
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
                $datakeyboard = "prodcutservices_";
            } else {
                $datakeyboard = "prodcutservice_";
            }
            if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale") {
                $statuscustom = true;
            } else {
                $statuscustom = false;
            }
            if (isset($userdate['nameconfig'])) {
                $back = "buybacktow";
            } else {
                $back = "buyback";
            }
            Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['serviceSelect'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, $back, null, "customsellvolume", $queryParams));
        }
    } else {
        $nullproduct = select("product", "*", null, null, "count");
        if ($nullproduct == 0) {
            sendmessage($from_id, $textbotlang['users']['sell']['nullProduct'], null, 'HTML');
            return;
        }
        $statuscustom = false;
        $statuscustomvolume = json_decode((string) ($marzban_list_get['customvolume'] ?? '[]'), true)[$user['agent']] ?? null;
        if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale")
            $statuscustom = true;
        $monthkeyboard = keyboardTimeCategory($marzban_list_get['name_panel'], $user['agent'], "productmonth_", $panelBack, $statuscustom, false);
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectDuration'], $monthkeyboard);
    }
} elseif ($datain == "extendcatback") {
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'] ?? '', "select");
    if (!$nameloc || !invoiceBelongsToUser($nameloc, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    $targetPanelName = (string) ($userdate['ext_target_panel'] ?? $nameloc['Service_location']);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], KeyboardCategory($targetPanelName, $user['agent'], "extend_" . $nameloc['id_invoice'], "extcategorynames_"));
} elseif (preg_match('/^extcategorynames_(\d+)$/', $datain, $dataget)) {
    $extCatRow = select("category", "*", "id", $dataget[1], "select");
    $catname = $extCatRow['remark'] ?? null;
    $userdate = json_decode($user['Processing_value'], true);
    $nameloc = select("invoice", "*", "id_invoice", $userdate['id_invoice'] ?? '', "select");
    if ($catname === null || !$nameloc || !invoiceBelongsToUser($nameloc, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['extend']['error'], null, 'HTML');
        return;
    }
    $targetPanelName = (string) ($userdate['ext_target_panel'] ?? $nameloc['Service_location']);
    $extCatEff = bot_effective_category_rule($pdo, is_array($extCatRow) ? $extCatRow : null);
    if ($extCatEff['sales_status'] === 'paused' && !in_array($from_id, $admin_ids)) {
        $pMsg = $extCatEff['pause_message'] !== '' ? $extCatEff['pause_message'] : bot_t('cat_paused', $user['lang'] ?? 'fa');
        $catBackKb = json_encode(['inline_keyboard' => [[['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'extendcatback', 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, $pMsg, $catBackKb, 'HTML');
        return;
    }
    $extCatId = (int) $dataget[1];
    $extChildCnt = 0;
    try {
        $chSt = $pdo->prepare("SELECT COUNT(*) FROM category WHERE parent_id = ?");
        $chSt->execute([$extCatId]);
        $extChildCnt = (int) $chSt->fetchColumn();
    } catch (Throwable $e) {
    }
    if ($extChildCnt > 0) {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], KeyboardCategory($targetPanelName, $user['agent'], "extendcatback", "extcategorynames_", $extCatId));
    } else {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], extend_product_keyboard($nameloc, $user, $catname, $userdate['extmonth'] ?? null, "extendcatback", $targetPanelName));
    }
} elseif (preg_match('/^categorynames_(.*)/', $datain, $dataget)) {
    $catId = (int) $dataget[1];
    $catRow = select("category", "*", "id", $catId, "select");
    $categorynames = $catRow['remark'] ?? '';
    $parentCatId = (int) ($catRow['parent_id'] ?? 0);
    if (is_array($catRow) && !in_array($from_id, $admin_ids)) {
        $catEff = bot_effective_category_rule($pdo, $catRow);
        $cSt = $catEff['sales_status'];
        $catBackKb = json_encode(['inline_keyboard' => [[['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'buy', 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);
        if ($cSt === 'paused') {
            $pMsg = $catEff['pause_message'] !== '' ? $catEff['pause_message'] : bot_t('cat_paused', $user['lang'] ?? 'fa');
            sendmessage($from_id, $pMsg, $catBackKb, 'HTML');
            return;
        }
        if ($cSt === 'renew_only') {
            $pMsg = $catEff['pause_message'] !== '' ? $catEff['pause_message'] : bot_t('cat_renew_only', $user['lang'] ?? 'fa');
            sendmessage($from_id, $pMsg, $catBackKb, 'HTML');
            return;
        }
        if ($cSt === 'new_users_only' && !bot_user_is_new_buyer($pdo, (string) $from_id)) {
            $pMsg = $catEff['pause_message'] !== '' ? $catEff['pause_message'] : bot_t('cat_new_users_only', $user['lang'] ?? 'fa');
            sendmessage($from_id, $pMsg, $catBackKb, 'HTML');
            return;
        }
        $catMaxBuy = (int) $catEff['max_buy_per_user'];
        if ($catMaxBuy > 0 && $categorynames !== '') {
            $cCntStmt = $pdo->prepare("
                SELECT COUNT(*) FROM invoice i
                INNER JOIN product p ON p.name_product = i.name_product AND (p.Location = i.Service_location OR p.Location = '/all')
                WHERE i.id_user = ? AND i.Status IN ('active','end_of_time','end_of_volume') AND p.category = ?
            ");
            $cCntStmt->execute([$from_id, $categorynames]);
            if ((int) $cCntStmt->fetchColumn() >= $catMaxBuy) {
                sendmessage($from_id, bot_t('cat_max_buy', $user['lang'] ?? 'fa', ['cat' => htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8'), 'limit' => $catMaxBuy]), $catBackKb, 'HTML');
                return;
            }
        }
    }
    $userdate = json_decode((string) ($user['Processing_value'] ?? ''), true);
    if (!is_array($userdate) || empty($userdate['name_panel'])) {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user);
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if (empty($marzban_list_get)) {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user);
        return;
    }
    $statuscustomvolume = json_decode((string) ($marzban_list_get['customvolume'] ?? '[]'), true)[$user['agent']] ?? null;
    $datakeyboard = in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)
        ? "prodcutservices_"
        : "prodcutservice_";
    $statuscustom = ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale");
    $rootBack = isset($userdate['monthproduct']) ? "productmonth_" . $userdate['monthproduct'] : "backproduct";
    $backcat = $parentCatId > 0 ? ("categorynames_" . $parentCatId) : $rootBack;

    // Check for child subcategories that contain products for this location & agent
    $subKb = json_decode(KeyboardCategory($marzban_list_get['name_panel'], $user['agent'], $backcat, "categorynames_", $catId), true);
    $subButtons = array_slice($subKb['inline_keyboard'] ?? [], 0, -1);

    if (isset($userdate['monthproduct'])) {
        $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND category = :category AND Service_time = :stime ORDER BY display_order, id";
        $queryParams = [':loc' => $userdate['name_panel'], ':agent' => $user['agent'], ':category' => $categorynames, ':stime' => $userdate['monthproduct']];
    } else {
        $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND category = :category ORDER BY display_order, id";
        $queryParams = [':loc' => $userdate['name_panel'], ':agent' => $user['agent'], ':category' => $categorynames];
    }

    if (!empty($subButtons)) {
        $prodKb = json_decode(KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, $backcat, null, "customsellvolume", $queryParams), true);
        $prodButtons = array_slice($prodKb['inline_keyboard'] ?? [], 0, -1);
        $mergedKb = [
            'inline_keyboard' => array_merge(
                $subButtons,
                $prodButtons,
                [[['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $backcat]]]
            )
        ];
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategory'], json_encode($mergedKb));
    } else {
        // If leaf category has 2+ distinct paid durations (e.g. single-location 30/60/90/180 days), let user pick duration first
        $durRows = [];
        if (!isset($userdate['monthproduct'])) {
            $durStmt = $pdo->prepare("
                SELECT DISTINCT CAST(Service_time AS UNSIGNED) AS st
                FROM product
                WHERE (Location = :loc OR Location = '/all')
                  AND agent = :agent
                  AND category = :category
                  AND status_product != 'disable'
                  AND CAST(Service_time AS UNSIGNED) > 0
                  AND CAST(price_product AS UNSIGNED) > 0
                ORDER BY st ASC
            ");
            $durStmt->execute([':loc' => $userdate['name_panel'], ':agent' => $user['agent'], ':category' => $categorynames]);
            $durRows = $durStmt->fetchAll(PDO::FETCH_COLUMN);
        }
        if (count($durRows) >= 2) {
            $uLangDur = (string) ($user['lang'] ?? 'fa');
            $durBtns = [];
            $curRow = [];
            foreach ($durRows as $dDays) {
                $dDays = (int) $dDays;
                $mNum = ($dDays % 30 === 0) ? (int) ($dDays / 30) : 0;
                if ($mNum > 0) {
                    $lbl = match ($uLangDur) {
                        'en' => "📅 {$mNum} Month" . ($mNum > 1 ? 's' : '') . " ({$dDays}d)",
                        'ar' => "📅 {$mNum} شهر ({$dDays} يوم)",
                        'ru' => "📅 {$mNum} мес. ({$dDays} дн.)",
                        'zh' => "📅 {$mNum} 个月 ({$dDays}天)",
                        default => "📅 {$mNum} ماهه ({$dDays} روزه)",
                    };
                } else {
                    $lbl = "📅 {$dDays} " . ($textbotlang['common']['units']['dayShort'] ?? 'روز');
                }
                $curRow[] = ['text' => $lbl, 'callback_data' => "catmonth_{$catId}_{$dDays}", 'style' => 'primary'];
                if (count($curRow) === 2) {
                    $durBtns[] = $curRow;
                    $curRow = [];
                }
            }
            if (!empty($curRow)) {
                $durBtns[] = $curRow;
            }
            $durBtns[] = [['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $backcat, 'style' => 'danger']];
            $durTitle = match ($uLangDur) {
                'en' => "⏳ <b>Select duration for " . htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8') . ":</b>",
                'ar' => "⏳ <b>اختر المدة لـ " . htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8') . ":</b>",
                'ru' => "⏳ <b>Выберите срок для " . htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8') . ":</b>",
                'zh' => "⏳ <b>请选择 " . htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8') . " 的时长：</b>",
                default => "⏳ <b>مدت زمان سرویس " . htmlspecialchars($categorynames, ENT_QUOTES, 'UTF-8') . " را انتخاب کنید:</b>",
            };
            Editmessagetext($from_id, $message_id, $durTitle, json_encode(['inline_keyboard' => $durBtns], JSON_UNESCAPED_UNICODE));
        } else {
            Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['serviceSelectFirst'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, $backcat, null, "customsellvolume", $queryParams));
        }
    }
} elseif (preg_match('/^catmonth_(\d+)_(\d+)$/', $datain, $dataget)) {
    $catId = (int) $dataget[1];
    $selDays = (int) $dataget[2];
    $catRow = select("category", "*", "id", $catId, "select");
    $categorynames = $catRow['remark'] ?? '';
    $userdate = json_decode((string) ($user['Processing_value'] ?? ''), true);
    if (!is_array($userdate) || empty($userdate['name_panel']) || $categorynames === '') {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user);
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if (empty($marzban_list_get)) {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_user);
        return;
    }
    $statuscustomvolume = json_decode((string) ($marzban_list_get['customvolume'] ?? '[]'), true)[$user['agent']] ?? null;
    $datakeyboard = in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)
        ? "prodcutservices_"
        : "prodcutservice_";
    $statuscustom = ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale");
    $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND category = :category AND CAST(Service_time AS UNSIGNED) = :stime ORDER BY display_order, id";
    $queryParams = [':loc' => $userdate['name_panel'], ':agent' => $user['agent'], ':category' => $categorynames, ':stime' => $selDays];
    Editmessagetext(
        $from_id,
        $message_id,
        $textbotlang['users']['sell']['serviceSelectFirst'],
        KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, "categorynames_" . $catId, null, "customsellvolume", $queryParams)
    );
} elseif (preg_match('/^productmonth_(\w+)/', $datain, $dataget)) {
    $monthenumber = $dataget[1];
    $userdate = json_decode($user['Processing_value'], true);
    if (!is_array($userdate) || empty($userdate['name_panel'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if (empty($marzban_list_get)) {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if ($setting['statuscategorygenral'] == "oncategorys") {
        savedata("save", "monthproduct", $monthenumber);
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        $stmt = $pdo->prepare("SELECT * FROM marzban_panel  WHERE status = 'active' AND (agent = :mp3 OR agent = 'all') ORDER BY display_order, id");
        $stmt->execute([':mp3' => $user['agent']]);
        $count_panel = $stmt->rowCount();
        if ($count_panel == 1) {
            $back = "buybacktow";
        } else {
            $back = "location_{$marzban_list_get['code_panel']}";
        }
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['selectCategory'], KeyboardCategory($marzban_list_get['name_panel'], $user['agent'], $back));
    } else {
        $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND Service_time = :stime ORDER BY display_order, id";
        $queryParams = [':loc' => $userdate['name_panel'], ':agent' => $user['agent'], ':stime' => $monthenumber];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        $statuscustomvolume = json_decode($marzban_list_get['customvolume'] ?? '[]', true)[$user['agent']] ?? null;
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
            $datakeyboard = "prodcutservices_";
        } else {
            $datakeyboard = "prodcutservice_";
        }
        if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale") {
            $statuscustom = true;
        } else {
            $statuscustom = false;
        }
        Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['serviceSelectFirst'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, "backproduct", null, "customsellvolume", $queryParams));
    }
} elseif ($datain == "customsellvolume") {
    $userdate = json_decode($user['Processing_value'], true);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
    $mainvolume = $mainvolume[$user['agent']];
    $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
    $maxvolume = $maxvolume[$user['agent']];
    $textcustom = sprintf($textbotlang['users']['sell']['customVolumePrompt5'], $custompricevalue, $mainvolume, $maxvolume);
    sendmessage($from_id, $textcustom, $backuser, 'html');
    deletemessage($from_id, $message_id);
    step('gettimecustomvol', $from_id);
} elseif ($user['step'] == "gettimecustomvol" && empty($datain) && $text !== '') {
    $userdate = json_decode($user['Processing_value'], true);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
    $mainvolume = $mainvolume[$user['agent']];
    $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
    $maxvolume = $maxvolume[$user['agent']];
    $maintime = json_decode($marzban_list_get['maintime'], true);
    $maintime = $maintime[$user['agent']];
    $maxtime = json_decode($marzban_list_get['maxtime'], true);
    $maxtime = $maxtime[$user['agent']];
    if ($text > intval($maxvolume) || $text < intval($mainvolume)) {
        $texttime = strtr($textbotlang['users']['customSellVolume']['invalidVolume'], ['{mainvolume}' => $mainvolume, '{maxvolume}' => $maxvolume]);
        sendmessage($from_id, $texttime, $backuser, 'HTML');
        return;
    }
    if (!ctype_digit($text)) {
        sendmessage($from_id, $textbotlang['common']['invalidVolume'], $backuser, 'HTML');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    update("user", "Processing_value_one", $text, "id", $from_id);
    $textcustom = sprintf($textbotlang['users']['sell']['customTimePrompt2'], $customtimevalueprice, $maintime, $maxtime);
    sendmessage($from_id, $textcustom, $backuser, 'html');
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        step('getvolumecustomusername', $from_id);
    } else {
        step('getvolumecustomuser', $from_id);
    }
} elseif ($datain == "productsoldout" || (preg_match('/^prodcutservices?(?:om)?_([^-]+)/', $datain, $soldOutMatch) && (select("product", "status_product", "code_product", $soldOutMatch[1], "select")['status_product'] ?? '') == "disable")) {
    telegram('answerCallbackQuery', [
        'callback_query_id' => $callback_query_id,
        'text' => $textbotlang['users']['sell']['productSoldOut'],
        'show_alert' => true,
    ]);
} elseif ($user['step'] == "getvolumecustomusername" || preg_match('/^prodcutservices_(.*)/', $datain, $dataget)) {
    $prodcut = $dataget[1];
    $userdate = json_decode($user['Processing_value'], true);
    if ($user['step'] == "getvolumecustomusername") {
        if (!ctype_digit($text)) {
            sendmessage($from_id, $textbotlang['common']['invalidTime'], $backuser, 'HTML');
            return;
        }
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        $maintime = json_decode($marzban_list_get['maintime'], true);
        $maintime = $maintime[$user['agent']];
        $maxtime = json_decode($marzban_list_get['maxtime'], true);
        $maxtime = $maxtime[$user['agent']];
        if (intval($text) > intval($maxtime) || intval($text) < intval($maintime)) {
            $texttime = strtr($textbotlang['users']['customSellVolume']['invalidTimeRange'], ['{maintime}' => $maintime, '{maxtime}' => $maxtime]);
            sendmessage($from_id, $texttime, $backuser, 'HTML');
            return;
        }
        $customvalue = "customvolume_" . $text . "_" . $user['Processing_value_one'];
        update("user", "Processing_value_one", $customvalue, "id", $from_id);
        step('endstepusers', $from_id);
    } else {
        $cpPanel = $userdate['name_panel'] ?? '';
        $cpStmt = $pdo->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') AND status_product != 'disable' LIMIT 1");
        $cpStmt->execute([$prodcut, $cpPanel]);
        $cpProd = $cpStmt->fetch(PDO::FETCH_ASSOC);
        if ($cpProd && !empty($cpProd['is_custom_volume'])) {
            update("user", "Processing_value_one", $cpProd['code_product'], "id", $from_id);
            deletemessage($from_id, $message_id);
            step('get_product_custom_vol', $from_id);
            $minV = formatVolumeNumber((float) ($cpProd['min_volume'] ?? 0));
            $maxV = formatVolumeNumber((float) ($cpProd['max_volume'] ?? 0));
            $unitPrice = (float) $cpProd['price_product'];
            if (intval($user['pricediscount']) != 0) {
                $unitPrice = $unitPrice - (($unitPrice * $user['pricediscount']) / 100);
            }
            $daysText = intval($cpProd['Service_time']) == 0 ? $textbotlang['users']['status']['unlimited'] : ($cpProd['Service_time'] . ' ' . $textbotlang['common']['units']['dayShort']);
            $prompt = bot_t('custom_vol_prompt', $user['lang'] ?? 'fa', [
                'name' => htmlspecialchars($cpProd['name_product'], ENT_QUOTES, 'UTF-8'),
                'min' => $minV,
                'max' => $maxV,
                'days' => $daysText,
                'price' => number_format((int) round($unitPrice)) . ' ' . ($textbotlang['common']['labels']['toman'] ?? ''),
            ]);
            sendmessage($from_id, $prompt, $backuser, 'HTML');
            return;
        }
        update("user", "Processing_value_one", $prodcut, "id", $from_id);
        step('endstepuser', $from_id);
        deletemessage($from_id, $message_id);
    }
    sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
} elseif ($user['step'] == "endstepuser" || $user['step'] == "endstepusers" || $user['step'] == "get_product_custom_vol" || preg_match('/prodcutservice_(.*)/', $datain, $dataget) || $user['step'] == "getvolumecustomuser") {
    $userdate = json_decode($user['Processing_value'], true);
    if (!is_array($userdate) || empty($userdate['name_panel'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if ($user['step'] == "get_product_custom_vol") {
        $cpStmt = $pdo->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') AND status_product != 'disable' LIMIT 1");
        $cpStmt->execute([$user['Processing_value_one'], $userdate['name_panel']]);
        $cpProd = $cpStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cpProd || empty($cpProd['is_custom_volume'])) {
            sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $backuser, 'HTML');
            step('home', $from_id);
            return;
        }
        $chosenVol = parseVolumeGb($text);
        $minVol = (float) ($cpProd['min_volume'] ?? 0);
        $maxVol = (float) ($cpProd['max_volume'] ?? 0);
        if ($chosenVol <= 0 || ($minVol > 0 && $chosenVol < $minVol) || ($maxVol > 0 && $chosenVol > $maxVol)) {
            $errText = bot_t('custom_vol_range_err', $user['lang'] ?? 'fa', [
                'min' => formatVolumeNumber($minVol),
                'max' => formatVolumeNumber($maxVol),
            ]);
            sendmessage($from_id, $errText, $backuser, 'HTML');
            return;
        }
        $prodcut = "customprod_" . $cpProd['code_product'] . "_" . formatVolumeNumber($chosenVol);
        $cpPanelCfg = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        if ($cpPanelCfg && in_array(usernameMethodKey($cpPanelCfg['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
            update("user", "Processing_value_one", $prodcut, "id", $from_id);
            step('endstepuser', $from_id);
            sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
            return;
        }
    } elseif ($user['step'] == "getvolumecustomuser") {
        if (!ctype_digit($text)) {
            sendmessage($from_id, $textbotlang['users']['customSellVolume']['invalidTime'], $backuser, 'HTML');
            return;
        }
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        $maintime = json_decode($marzban_list_get['maintime'], true);
        $maintime = $maintime[$user['agent']];
        $maxtime = json_decode($marzban_list_get['maxtime'], true);
        $maxtime = $maxtime[$user['agent']];
        if (intval($text) > intval($maxtime) || intval($text) < intval($maintime)) {
            $texttime = strtr($textbotlang['users']['customSellVolume']['invalidTimeRange'], ['{maintime}' => $maintime, '{maxtime}' => $maxtime]);
            sendmessage($from_id, $texttime, $backuser, 'HTML');
            return;
        }
        $prodcut = "customvolume_" . $text . "_" . $user['Processing_value_one'];
    } elseif ($user['step'] == "endstepusers" || $user['step'] == "endstepuser") {
        $prodcut = $user['Processing_value_one'];
    } else {
        $prodcut = $dataget[1];
        $cpStmt = $pdo->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') AND status_product != 'disable' LIMIT 1");
        $cpStmt->execute([$prodcut, $userdate['name_panel']]);
        $cpProd = $cpStmt->fetch(PDO::FETCH_ASSOC);
        if ($cpProd && !empty($cpProd['is_custom_volume'])) {
            update("user", "Processing_value_one", $cpProd['code_product'], "id", $from_id);
            deletemessage($from_id, $message_id);
            step('get_product_custom_vol', $from_id);
            $minV = formatVolumeNumber((float) ($cpProd['min_volume'] ?? 0));
            $maxV = formatVolumeNumber((float) ($cpProd['max_volume'] ?? 0));
            $unitPrice = (float) $cpProd['price_product'];
            if (intval($user['pricediscount']) != 0) {
                $unitPrice = $unitPrice - (($unitPrice * $user['pricediscount']) / 100);
            }
            $daysText = intval($cpProd['Service_time']) == 0 ? $textbotlang['users']['status']['unlimited'] : ($cpProd['Service_time'] . ' ' . $textbotlang['common']['units']['dayShort']);
            $prompt = bot_t('custom_vol_prompt', $user['lang'] ?? 'fa', [
                'name' => htmlspecialchars($cpProd['name_product'], ENT_QUOTES, 'UTF-8'),
                'min' => $minV,
                'max' => $maxV,
                'days' => $daysText,
                'price' => number_format((int) round($unitPrice)) . ' ' . ($textbotlang['common']['labels']['toman'] ?? ''),
            ]);
            sendmessage($from_id, $prompt, $backuser, 'HTML');
            return;
        }
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if ($marzban_list_get['status'] == "disable") {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $backuser, 'html');
        step("home", $from_id);
        return;
    }
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        if (!preg_match('~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i', $text)) {
            sendmessage($from_id, $textbotlang['users']['invalidusername'], $backuser, 'HTML');
            return;
        }
        $loc = $user['Processing_value_one'];
    } else {
        $loc = $prodcut;
    }
    update("user", "Processing_value_one", $loc, "id", $from_id);
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    $parts = explode("_", $loc);
    if ($parts[0] == "customvolume") {
        $info_product['Volume_constraint'] = $parts[2];
        $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['code_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['Service_time'] = $parts[1];
        $info_product['price_product'] = ($parts[2] * $custompricevalue) + ($parts[1] * $customtimevalueprice);
    } elseif ($parts[0] == "customprod") {
        $info_product = resolveCustomVolumeProduct($pdo, $loc, $userdate['name_panel'], $user['agent']) ?? [];
    } else {
        $info_product = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :location OR Location = '/all') LIMIT 1");
        $info_product->bindValue(':code_product', $loc, PDO::PARAM_STR);
        $info_product->bindValue(':location', $userdate['name_panel'], PDO::PARAM_STR);
        $info_product->execute();
        $info_product = $info_product->fetch(PDO::FETCH_ASSOC);
    }
    if (!isset($info_product['price_product'])) {
        sendmessage($from_id, $textbotlang['users']['Balance']['confirmError'], $keyboard, 'HTML');
        return;
    }
    if (intval($user['pricediscount']) != 0) {
        $resultper = ($info_product['price_product'] * $user['pricediscount']) / 100;
        $info_product['price_product'] = $info_product['price_product'] - $resultper;
    }
    $randomString = bin2hex(random_bytes(2));
    $text = strtolower($text);
    $username_ac = generateUsername($from_id, $marzban_list_get['MethodUsername'], $username, $randomString, $text, $marzban_list_get['namecustom'], $user['namecustom']);
    $username_ac = strtolower($username_ac);
    cancelPendingGatewayOrders($from_id);
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_ac);
    $random_number = random_int(1000000, 9999999);
    if (isset($DataUserOut['username']) || rowExists("invoice", "username", $username_ac)) {
        $username_ac = $random_number . "_" . $username_ac;
    }
    if (isset($username_ac))
        update("user", "Processing_value_tow", $username_ac, "id", $from_id);
    $volFmt = formatVolumeGb($info_product['Volume_constraint']);
    $info_product['Volume_constraint'] = $volFmt['text'];
    if (intval($info_product['Service_time']) == 0)
        $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    $info_product_price_product = number_format($info_product['price_product']);
    $userBalance = number_format($user['Balance']);
    $replacements = [
        '{username}' => $username_ac,
        '{name_product}' => $info_product['name_product'],
        '{Service_time}' => $info_product['Service_time'],
        '{note}' => $info_product['note'] ?? '',
        '{price}' => $info_product_price_product,
        '{Volume}' => $info_product['Volume_constraint'],
        '{userBalance}' => $userBalance
    ];
    $textin = stripVolumeTrailingUnit(strtr($textbotlang['textbot']['preInvoice'], $replacements), $volFmt['has_unit']);
    if (bot_feature_enabled('feature_isp_pulse', true) && is_file(__DIR__ . '/core/CustomerDelightService.php')) {
        require_once __DIR__ . '/core/CustomerDelightService.php';
        $textin .= delight_isp_pulse_block($pdo, (string) ($user['lang'] ?? 'fa'));
    }
    if (bot_feature_enabled('feature_group_buy', true) && !empty($info_product['code_product']) && is_string($payment)) {
        $payDec = json_decode($payment, true);
        if (is_array($payDec) && isset($payDec['inline_keyboard'])) {
            require_once __DIR__ . '/core/DelightI18n.php';
            $gbPctBtn = max(1, min(50, (int) config_get('setting', 'group_buy_cashback_pct', '10')));
            $gbTtlBtn = max(1, min(72, (int) config_get('setting', 'group_buy_ttl_hours', '24')));
            $gbLbl = delight_t('btn_group_buy', (string) ($user['lang'] ?? 'fa'), ['pct' => $gbPctBtn, 'ttl' => $gbTtlBtn]);
            $payDec['inline_keyboard'][] = [['text' => $gbLbl, 'callback_data' => 'gb_create_' . (string) $info_product['code_product'], 'style' => 'success']];
            $payment = json_encode($payDec, JSON_UNESCAPED_UNICODE);
        }
    }
    if ($user['step'] != "getvolumecustomuser" && $user['step'] != "get_product_custom_vol" && !in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        Editmessagetext($from_id, $message_id, $textin, $payment);
    } else {
        sendmessage($from_id, $textin, $payment, 'HTML');
    }
    step('payment', $from_id);
} elseif ($user['step'] == "payment" && ($datain == "confirmandgetservice" || $datain == "confirmandgetserviceDiscount")) {
    $userdate = json_decode($user['Processing_value'], true);
    Editmessagetext($from_id, $message_id, $text_inline, json_encode(['inline_keyboard' => []]));
    // $pats for customm service
    $parts = explode("_", $user['Processing_value_one']);
    // $partsdic for discount value
    $partsdic = explode("_", $user['Processing_value_four']);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if ($marzban_list_get['status'] == "disable") {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $backuser, 'html');
        step("home", $from_id);
        return;
    }
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    if ($parts[0] == "customvolume") {
        $mainvolume = intval(json_decode($marzban_list_get['mainvolume'], true)[$user['agent']] ?? 0);
        $maxvolume = intval(json_decode($marzban_list_get['maxvolume'], true)[$user['agent']] ?? 0);
        $maintime = intval(json_decode($marzban_list_get['maintime'], true)[$user['agent']] ?? 0);
        $maxtime = intval(json_decode($marzban_list_get['maxtime'], true)[$user['agent']] ?? 0);
        if (((json_decode($marzban_list_get['customvolume'] ?? '[]', true)[$user['agent']] ?? null) != "1" && select("product", "*", null, null, "count") != 0) || $marzban_list_get['type'] == "Manualsale"
            || !ctype_digit((string) $parts[1]) || !ctype_digit((string) $parts[2])
            || $parts[2] < $mainvolume || $parts[2] > $maxvolume || $parts[1] < $maintime || $parts[1] > $maxtime) {
            sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $backuser, 'html');
            step("home", $from_id);
            return;
        }
        $info_product['Volume_constraint'] = $parts[2];
        $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['code_product'] = "customvolume";
        $info_product['Service_time'] = $parts[1];
        $info_product['price_product'] = ($parts[2] * $custompricevalue) + ($parts[1] * $customtimevalueprice);
        $info_product['data_limit_reset'] = "no_reset";
    } elseif ($parts[0] == "customprod") {
        $info_product = resolveCustomVolumeProduct($pdo, $user['Processing_value_one'], $userdate['name_panel'], $user['agent'], true);
        if (!$info_product) {
            sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $backuser, 'html');
            step("home", $from_id);
            return;
        }
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :location OR Location = '/all') AND agent = :agent AND status_product != 'disable' LIMIT 1");
        $stmt->execute([
            ':code_product' => $user['Processing_value_one'],
            ':location' => $userdate['name_panel'],
            ':agent' => $user['agent']
        ]);
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (($info_product['one_buy_status'] ?? '0') == "1") {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND (Status != 'unpaid' OR id_payment IS NOT NULL)");
            $stmt->execute([$from_id]);
            if ((int) $stmt->fetchColumn() != 0) {
                $info_product = false;
            }
        }
    }
    if (!isset($info_product['price_product'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['productNotFound'], null, 'HTML');
        return;
    }
    cancelPendingGatewayOrders($from_id);
    if ($datain == "confirmandgetserviceDiscount") {
        $stmt = $pdo->prepare("SELECT * FROM discountsell WHERE (code_product = :code_product OR code_product = 'all') AND (code_panel = :code_panel OR code_panel = '/all') AND codeDiscount = :codeDiscount AND (agent = :agent OR agent = 'allusers') AND (type = 'all' OR type = 'buy')");
        $stmt->execute([
            ':code_product' => $info_product['code_product'],
            ':code_panel' => $marzban_list_get['code_panel'],
            ':codeDiscount' => $partsdic[0],
            ':agent' => $user['agent']
        ]);
        $discountcode = $stmt->fetch(PDO::FETCH_ASSOC);
        $usedByUser = $pdo->prepare("SELECT COUNT(*) FROM giftcodeconsumed WHERE id_user = ? AND code = ?");
        $usedByUser->execute([$from_id, $partsdic[0]]);
        $previousPurchases = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND name_product != ? AND Status NOT IN ('unpaid', 'Unsuccessful')");
        $previousPurchases->execute([$from_id, $textbotlang['common']['labels']['testServiceName']]);
        if ($discountcode == false || (intval($discountcode['time']) != 0 && time() >= intval($discountcode['time'])) || $discountcode['limitDiscount'] <= $discountcode['usedDiscount'] || intval($usedByUser->fetchColumn()) >= intval($discountcode['useuser']) || ($discountcode['usefirst'] == "1" && intval($previousPurchases->fetchColumn()) != 0)) {
            sendmessage($from_id, $textbotlang['users']['Discount']['notAllowed'], null, 'HTML');
            return;
        }
        $priceproduct = max(0, round($info_product['price_product'] - ($discountcode['price'] / 100) * $info_product['price_product']));
    } else {
        $priceproduct = $info_product['price_product'];
        if (function_exists('bot_first_purchase_discount')) {
            $fpDisc = bot_first_purchase_discount($pdo, (string) $from_id, (int) $priceproduct, $setting);
            if ($fpDisc['applied']) {
                $priceproduct = $fpDisc['final_price'];
            }
        }
    }
    $username_ac = strtolower($user['Processing_value_tow']);
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_ac);
    if (isset($DataUserOut['username']) || rowExists("invoice", "username", $username_ac)) {
        sendmessage($from_id, $textbotlang['users']['sell']['restartProcess'], null, 'HTML');
        return;
    }
    $date = time();
    $randomString = bin2hex(random_bytes(4));
    $random_number = random_int(1000000, 9999999);
    if (rowExists("invoice", "id_invoice", $randomString)) {
        $randomString = $random_number . $randomString;
    }
    if ($marzban_list_get['type'] == "Manualsale") {
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
        $stmt = $pdo->prepare("SELECT * FROM manualsell WHERE codepanel = :codepanel AND codeproduct = :codeproduct AND status = 'active'");
        $stmt->bindParam(':codepanel', $marzban_list_get['code_panel']);
        $stmt->bindParam(':codeproduct', $info_product['code_product']);
        $stmt->execute();
        $configexits = $stmt->rowCount();
        if (intval($configexits) == 0) {
            sendmessage($from_id, $textbotlang['users']['sell']['stockFinishedBuyAnother'], null, 'HTML');
            return;
        }
    }
    if (intval($user['pricediscount']) != 0) {
        $result = ($priceproduct * $user['pricediscount']) / 100;
        $priceproduct = $priceproduct - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    $discountApplied = $datain == "confirmandgetserviceDiscount" ? $partsdic[0] : null;
    if ($discountApplied !== null && !consumeDiscountCode($discountApplied, $from_id)) {
        sendmessage($from_id, $textbotlang['users']['Discount']['notAllowed'], null, 'HTML');
        return;
    }
    $notifctions = json_encode(array(
        'volume' => false,
        'time' => false,
    ));
    $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username,time_sell, Service_location, name_product, price_product, Volume, Service_time,Status,note,refral,notifctions,discount_code) VALUES (?,  ?, ?, ?, ?, ?, ?,?,?,?,?,?,?,?)");
    $Status = "unpaid";
    $stmt->execute([$from_id, $randomString, $username_ac, $date, $marzban_list_get['name_panel'], $info_product['name_product'], $priceproduct, $info_product['Volume_constraint'], $info_product['Service_time'], $Status, $userdate['nameconfig'] ?? null, $user['affiliates'], $notifctions, $discountApplied]);
    if ($priceproduct > $user['Balance'] && $user['agent'] != "n2" && intval($priceproduct) != 0) {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        $Balance_prim = $priceproduct - $user['Balance'];
        if ($Balance_prim <= 1)
            $Balance_prim = 0;
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
        } else {
            update("invoice", "payable_amount", $Balance_prim, "id_invoice", $randomString);
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            update("user", "Processing_value_one", $randomString, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['sell']['noCredit'], $step_payment, 'HTML');
            step('get_step_payment_buy', $from_id);
        }
        return;
    }
    if (!deductBalance($user, $priceproduct)) {
        if ($discountApplied !== null) {
            releaseDiscountCode($discountApplied, $from_id);
            $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$randomString]);
        }
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['creating'], null);
    if ($discountApplied !== null && strlen($setting['Channel_Report']) > 0) {
        $text_report = strtr($textbotlang['Admin']['reportgroup']['discountUsed'], ['{username}' => $username, '{from_id}' => $from_id, '{discount_code}' => $discountApplied]);
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
    $datetimestep = strtotime("+" . $info_product['Service_time'] . "days");
    if ($info_product['Service_time'] == 0) {
        $datetimestep = 0;
    } else {
        $datetimestep = strtotime(date("Y-m-d H:i:s", $datetimestep));
    }
    $datac = array(
        'expire' => $datetimestep,
        'data_limit' => (int) round((float) $info_product['Volume_constraint'] * 1073741824),
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'buy'
    );
    $Shoppinginfo = [
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => "helpbtn"],
            ]
        ]
    ];
    $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_ac, $datac);
    if (!isset($dataoutput['username']) || $dataoutput['username'] === null || $dataoutput['username'] === '') {
        $errorMessage = $dataoutput['msg'] ?? 'unknown error';
        if (is_array($errorMessage) || is_object($errorMessage)) {
            $errorMessage = json_encode($errorMessage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $errorMessage = (string) $errorMessage;
        }
        $dataoutput['msg'] = $errorMessage;
        addBalance($from_id, $priceproduct);
        if ($discountApplied !== null) {
            releaseDiscountCode($discountApplied, $from_id);
            $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$randomString]);
        }
        sendmessage($from_id, $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
        $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorSubscriptionCreate'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $texterros,
                'parse_mode' => "HTML"
            ]);
        }
        step('home', $from_id);
        return;
    }
    update("invoice", "Status", "active", "username", $username_ac);
    $output_config_link = "";
    $config = "";
    $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
    if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
        foreach ($dataoutput['configs'] as $link) {
            $config .= "\n" . $link;
        }
    }
    $Shoppinginfo = json_encode($Shoppinginfo);
    $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
    $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
    $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
    if (intval($info_product['Service_time']) == 0)
        $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    $volFmt = formatVolumeGb($info_product['Volume_constraint']);
    $info_product['Volume_constraint'] = $volFmt['text'];
    $textcreatuser = str_replace('{username}', "<code>{$dataoutput['username']}</code>", $textbotlang['textbot']['afterPay']);
    $textcreatuser = str_replace('{name_service}', $info_product['name_product'], $textcreatuser);
    $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
    $textcreatuser = str_replace('{day}', $info_product['Service_time'], $textcreatuser);
    $volFmtBuy = formatVolumeGb($info_product['Volume_constraint']);
    $textcreatuser = stripVolumeTrailingUnit(str_replace('{volume}', $volFmtBuy['text'], $textcreatuser), $volFmtBuy['has_unit']);
    $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
    $textcreatuser = str_replace('{links}', $config, $textcreatuser);
    $textcreatuser = str_replace('{links2}', $output_config_link, $textcreatuser);
    $textcreatuser = stripVolumeTrailingUnit($textcreatuser, $volFmt['has_unit']);
    if ($marzban_list_get['type'] == "Manualsale" || $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
        $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
        update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $randomString);
    }
    sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $randomString, wireguard: $dataoutput['wireguard'] ?? []);
    sendmessage($from_id, $textbotlang['users']['selectoption'], $keyboard, 'HTML');
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
        $value = intval($user['number_username']) + 1;
        update("user", "number_username", $value, "id", $from_id);
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($setting['numbercount']) + 1;
            config_set('setting', "numbercount", $value);
        }
    }
    $affiliatescommission = select("affiliates", "*", null, null, "select");
    $marzbanporsant_one_buy = $affiliatescommission;
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND Status != 'Unpaid'");
    $stmt->bindParam(':id_user', $from_id);
    $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
    $stmt->execute();
    $countinvoice = $stmt->rowCount();
    if ($affiliatescommission['status_commission'] == "oncommission" && ($user['affiliates'] != null && intval($user['affiliates']) != 0)) {
        if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
            if ($countinvoice == 1) {
                $result = affiliateCommissionAmount($priceproduct, $setting);
                if ($result > 0) {
                    $user_Balance = select("user", "*", "id", $user['affiliates'], "select");
                    if (intval($setting['scorestatus']) == 1 and !in_array($user['affiliates'], $admin_ids)) {
                        sendmessage($user['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                        $scorenew = $user_Balance['score'] + 2;
                        update("user", "score", $scorenew, "id", $user['affiliates']);
                    }
                    addBalance($user['affiliates'], $result);
                    $resultFmt = number_format($result);
                    $dateacc = date('Y/m/d H:i:s');
                    $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaid'], $resultFmt);
                    $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaid'], $resultFmt, $user['affiliates'], $from_id, $dateacc);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $porsantreport,
                            'text' => $textreportport,
                            'parse_mode' => "HTML"
                        ]);
                    }
                    sendmessage($user['affiliates'], $textadd, null, 'HTML');
                }
            }
        } else {

            $result = affiliateCommissionAmount($priceproduct, $setting);
            if ($result > 0) {
                $user_Balance = select("user", "*", "id", $user['affiliates'], "select");
                if (intval($setting['scorestatus']) == 1 and !in_array($user['affiliates'], $admin_ids)) {
                    sendmessage($user['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $user['affiliates']);
                }
                addBalance($user['affiliates'], $result);
                $resultFmt = number_format($result);
                $dateacc = date('Y/m/d H:i:s');
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaid2'], $resultFmt);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaid2'], $resultFmt, $user['affiliates'], $from_id, $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($user['affiliates'], $textadd, null, 'HTML');
            }
        }
    }
    if (intval($setting['scorestatus']) == 1 and !in_array($from_id, $admin_ids)) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
        $scorenew = $user['score'] + 1;
        update("user", "score", $scorenew, "id", $from_id);
    }
    $balanceformatsell = number_format(select("user", "Balance", "id", $from_id, "select")['Balance'], 0);
    $textonebuy = "";
    if ($countinvoice == 1) {
        $textonebuy = $textbotlang['common']['labels']['firstPurchaseAlt'];
    }
    $balanceformatsellbefore = number_format($user['Balance'], 0);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $from_id],
            ],
        ]
    ]);
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreated'], $textonebuy, $from_id, $username, $username_ac, $first_name, $userdate['name_panel'], $info_product['name_product'], $info_product['Service_time'], $info_product['Volume_constraint'], $balanceformatsellbefore, $balanceformatsell, $randomString, $user['agent'], $user['number'], $info_product['category'] ?? '', $info_product['price_product'], $priceproduct, $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $buyreport,
            'text' => $text_report,
            'parse_mode' => "HTML",
            'reply_markup' => $Response
        ]);
    }
    update("user", "Processing_value_four", "none", "id", $from_id);
    step('home', $from_id);
} elseif ($datain == "aptdc") {
    sendmessage($from_id, $textbotlang['users']['Discount']['getcodesell'], $backuser, 'HTML');
    step('getcodesellDiscount', $from_id);
    deletemessage($from_id, $message_id);
} elseif ($user['step'] == "getcodesellDiscount") {
    cancelPendingGatewayOrders($from_id);
    $userdate = json_decode($user['Processing_value'], true);
    if (!isset($userdate['name_panel'])) {
        sendmessage($from_id, $textbotlang['users']['sell']['restartFromStart'], $keyboard, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :Location or Location = '/all') LIMIT 1");
    $stmt->bindParam(':code_product', $user['Processing_value_one'], PDO::PARAM_STR);
    $stmt->bindParam(':Location', $userdate['name_panel'], PDO::PARAM_STR);
    $stmt->execute();
    $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $userdate['name_panel'], "select");
    if (!empty($info_product['category'])) {
        $buyCatChk = select("category", "allow_discount", "remark", $info_product['category'], "select");
        if (is_array($buyCatChk) && isset($buyCatChk['allow_discount']) && (int) $buyCatChk['allow_discount'] === 0) {
            sendmessage($from_id, bot_t('cat_no_discount', $user['lang'] ?? 'fa'), $backuser, 'HTML');
            return;
        }
    }
    if (!rowExists("discountsell", "codeDiscount", $text)) {
        sendmessage($from_id, $textbotlang['users']['Discount']['notcode'], $backuser, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM discountsell WHERE (code_product = :code_product OR code_product = 'all') AND (code_panel = :code_panel OR code_panel = '/all') AND codeDiscount = :codeDiscount AND (agent = :agent OR agent = 'allusers') AND (type = 'all' OR type = 'buy')");
    $stmt->bindParam(':code_product', $info_product['code_product'], PDO::PARAM_STR);
    $stmt->bindParam(':code_panel', $marzban_list_get['code_panel'], PDO::PARAM_STR);
    $stmt->bindParam(':agent', $user['agent'], PDO::PARAM_STR);
    $stmt->bindParam(':codeDiscount', $text, PDO::PARAM_STR);
    $stmt->execute();
    $SellDiscountlimit = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT * FROM giftcodeconsumed WHERE id_user = :from_id AND code = :code");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':code', $text, PDO::PARAM_STR);
    $stmt->execute();
    $Checkcodesql = $stmt->rowCount();
    if ($SellDiscountlimit == 0) {
        sendmessage($from_id, $textbotlang['users']['Discount']['invalidCode'], null, 'HTML');
        return;
    }
    if (intval($SellDiscountlimit['time']) != 0 and time() >= intval($SellDiscountlimit['time'])) {
        sendmessage($from_id, $textbotlang['users']['Discount']['expired'], null, 'HTML');
        return;
    }
    if (($SellDiscountlimit['limitDiscount'] <= $SellDiscountlimit['usedDiscount'])) {
        sendmessage($from_id, $textbotlang['users']['Discount']['errorLimit'], null, 'HTML');
        return;
    }
    if ($Checkcodesql >= $SellDiscountlimit['useuser']) {
        $textoncode = strtr($textbotlang['users']['Discount']['useLimit'], ['{useuser}' => $SellDiscountlimit['useuser']]);
        sendmessage($from_id, $textoncode, $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    if ($SellDiscountlimit['usefirst'] == "1") {
        $countinvoice = $pdo->prepare("SELECT * FROM invoice WHERE id_user = ? AND name_product != ? AND Status NOT IN ('unpaid', 'Unsuccessful')");
        $countinvoice->execute([$from_id, $textbotlang['common']['labels']['testServiceName']]);
        if (($countinvoice)->rowCount() != 0) {
            sendmessage($from_id, $textbotlang['users']['Discount']['firstdiscount'], null, 'HTML');
            return;
        }
    }
    sendmessage($from_id, strtr($textbotlang['users']['Discount']['applied'], ['{discount_price}' => $SellDiscountlimit['price']]), null, 'HTML');
    step('payment', $from_id);
    $parts = explode("_", $user['Processing_value_one']);
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    if ($parts[0] == "customvolume") {
        $info_product['Volume_constraint'] = $parts[2];
        $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['code_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['Service_time'] = $parts[1];
        $info_product['price_product'] = ($parts[2] * $custompricevalue) + ($parts[1] * $customtimevalueprice);
    } elseif ($parts[0] == "customprod") {
        $info_product = resolveCustomVolumeProduct($pdo, $user['Processing_value_one'], $userdate['name_panel'], $user['agent']) ?? [];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :location OR Location = '/all') LIMIT 1");
        $stmt->bindValue(':code_product', $user['Processing_value_one'], PDO::PARAM_STR);
        $stmt->bindValue(':location', $userdate['name_panel'], PDO::PARAM_STR);
        $stmt->execute();
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $result = ($SellDiscountlimit['price'] / 100) * $info_product['price_product'];

    $info_productmain = $info_product['price_product'];
    $info_product['price_product'] = $info_product['price_product'] - $result;
    $info_product['price_product'] = round($info_product['price_product']);
    if ($info_product['Service_time'] == 0)
        $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    $volFmt = formatVolumeGb($info_product['Volume_constraint']);
    $info_product['Volume_constraint'] = $volFmt['text'];
    if ($info_product['price_product'] < 0)
        $info_product['price_product'] = 0;
    $textin = stripVolumeTrailingUnit(sprintf($textbotlang['users']['sell']['preInvoice'], $user['Processing_value_tow'], $info_product['name_product'], $info_product['Service_time'], $info_productmain, $info_product['price_product'], $info_product['Volume_constraint'], $user['Balance']), $volFmt['has_unit']);
    $paymentDiscount = json_encode([
        'inline_keyboard' => [
            [['text' => $textbotlang['keyboard']['payAndGetService'], 'callback_data' => "confirmandgetserviceDiscount"]],
            [['text' => $textbotlang['users']['backbtn'], 'callback_data' => "backuser"]]
        ]
    ]);
    $parametrsendvalue = $text . "_" . $info_product['price_product'];
    update("user", "Processing_value_four", $parametrsendvalue, "id", $from_id);
    sendmessage($from_id, $textin, $paymentDiscount, 'HTML');
} elseif ($text == $textbotlang['keyboard']['bulkPurchase'] || $datain == "kharidanbuh") {
    if ($setting['bulkbuy'] == "offbulk") {
        sendmessage($from_id, $textbotlang['users']['Major']['disabled'], null, 'HTML');
        return;
    }
    $PaySetting = config_get('pay', "minbalancebuybulk");
    if ($user['Balance'] < $PaySetting) {
        sendmessage($from_id, strtr($textbotlang['users']['Major']['minBalance'], ['{PaySetting}' => $PaySetting]), null, 'HTML');
        return;
    }
    $locationproduct = $pdo->prepare("SELECT * FROM marzban_panel WHERE status = 'active' ORDER BY display_order, id");
    $locationproduct->execute();
    if (($locationproduct)->rowCount() == 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullPanel'], null, 'HTML');
        return;
    }
    if ($setting['get_number'] == "onAuthenticationphone" && $user['step'] != "get_number" && $user['number'] == "none") {
        sendmessage($from_id, $textbotlang['users']['number']['confirming'], $request_contact, 'HTML');
        step('get_number', $from_id);
    }
    if ($user['number'] == "none" && $setting['get_number'] == "onAuthenticationphone")
        return;
    #-----------------------#
    if ($datain == "kharidanbuh") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['Major']['title'], $backuser, 'HTML');
    } else {
        sendmessage($from_id, $textbotlang['users']['Major']['title'], $backuser, 'HTML');
    }
    step('getcountconfig', $from_id);
} elseif ($user['step'] == "getcountconfig") {
    if (!ctype_digit($text))
        return sendmessage($from_id, $textbotlang['users']['Balance']['errorprice'], null, 'HTML');
    if (intval($text) > 15 || intval($text) < 1)
        return sendmessage($from_id, $textbotlang['common']['invalidInput'], $backuser, 'HTML');
    sendmessage($from_id, $textbotlang['textbot']['selectLocation'], $list_marzban_panel_userom, 'HTML');
    update("user", "Processing_value_four", $text, "id", $from_id);
    step('home', $from_id);
} elseif (preg_match('/^locationom_(.*)/', $datain, $dataget)) {
    $location = select("marzban_panel", "*", "code_panel", $dataget[1], "select")['name_panel'];
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $dataget[1], "select");
    $nullproduct = select("product", "*", null, null, "count");
    if ($nullproduct == 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['nullProduct'], null, 'HTML');
        return;
    }
    update("user", "Processing_value", $location, "id", $from_id);
    $statuscustomvolume = json_decode($marzban_list_get['customvolume'], true)[$user['agent']];
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        $datakeyboard = "prodcutservicesom_";
    } else {
        $datakeyboard = "prodcutserviceom_";
    }
    if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale") {
        $statuscustom = true;
    } else {
        $statuscustom = false;
    }
    $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent ORDER BY display_order, id";
    $queryParams = [':loc' => $location, ':agent' => $user['agent']];
    Editmessagetext($from_id, $message_id, $textbotlang['users']['sell']['serviceSelect'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], $datakeyboard, $statuscustom, "backuser", null, "customsellvolumeom", $queryParams));
} elseif ($datain == "customsellvolumeom") {
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $textcustom = sprintf($textbotlang['users']['sell']['volumePrompt'], $custompricevalue);
    sendmessage($from_id, $textcustom, $backuser, 'html');
    deletemessage($from_id, $message_id);
    step('gettimecustomvolom', $from_id);
} elseif ($user['step'] == "gettimecustomvolom") {
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    $mainvolume = json_decode($marzban_list_get['mainvolume'], true);
    $mainvolume = $mainvolume[$user['agent']];
    $maxvolume = json_decode($marzban_list_get['maxvolume'], true);
    $maxvolume = $maxvolume[$user['agent']];
    $maintime = json_decode($marzban_list_get['maintime'], true);
    $maintime = $maintime[$user['agent']];
    $maxtime = json_decode($marzban_list_get['maxtime'], true);
    $maxtime = $maxtime[$user['agent']];
    if ($text > intval($maxvolume) || $text < intval($mainvolume)) {
        $texttime = strtr($textbotlang['users']['customSellVolume']['invalidVolume'], ['{mainvolume}' => $mainvolume, '{maxvolume}' => $maxvolume]);
        sendmessage($from_id, $texttime, $backuser, 'HTML');
        return;
    }
    if (!ctype_digit($text)) {
        sendmessage($from_id, $textbotlang['common']['invalidVolume'], $backuser, 'HTML');
        return;
    }
    update("user", "Processing_value_one", $text, "id", $from_id);
    $textcustom = sprintf($textbotlang['users']['sell']['timePrompt'], $customtimevalueprice, $maintime, $maxtime);
    sendmessage($from_id, $textcustom, $backuser, 'html');
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        step('getvolumecustomusernameom', $from_id);
    } else {
        step('getvolumecustomuserom', $from_id);
    }
} elseif ($user['step'] == "getvolumecustomusernameom" || preg_match('/^prodcutservicesom_(.*)/', $datain, $dataget)) {
    $prodcut = $dataget[1];
    if ($user['step'] == "getvolumecustomusernameom") {
        if (!ctype_digit($text)) {
            sendmessage($from_id, $textbotlang['users']['customSellVolume']['invalidTime'], $backuser, 'HTML');
            return;
        }
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
        $maintime = json_decode($marzban_list_get['maintime'], true);
        $maintime = $maintime[$user['agent']];
        $maxtime = json_decode($marzban_list_get['maxtime'], true);
        $maxtime = $maxtime[$user['agent']];
        if (intval($text) > intval($maxtime) || intval($text) < intval($maintime)) {
            $texttime = strtr($textbotlang['users']['customSellVolume']['invalidTimeRange'], ['{maintime}' => $maintime, '{maxtime}' => $maxtime]);
            sendmessage($from_id, $texttime, $backuser, 'HTML');
            return;
        }
        $customvalue = "customvolume_" . $text . "_" . $user['Processing_value_one'];
        update("user", "Processing_value_one", $customvalue, "id", $from_id);
        step('endstepusersom', $from_id);
    } else {
        update("user", "Processing_value_one", $prodcut, "id", $from_id);
        step('endstepuserom', $from_id);
    }
    sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
} elseif ($user['step'] == "endstepuserom" || $user['step'] == "endstepusersom" || preg_match('/prodcutserviceom_(.*)/', $datain, $dataget) || $user['step'] == "getvolumecustomuserom") {
    if ($user['step'] == "getvolumecustomuserom") {
        if (!ctype_digit($text)) {
            sendmessage($from_id, $textbotlang['users']['customSellVolume']['invalidTime'], $backuser, 'HTML');
            return;
        }
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
        $maintime = json_decode($marzban_list_get['maintime'], true);
        $maintime = $maintime[$user['agent']];
        $maxtime = json_decode($marzban_list_get['maxtime'], true);
        $maxtime = $maxtime[$user['agent']];
        if (intval($text) > $maxtime || intval($text) < $maintime) {
            $texttime = strtr($textbotlang['users']['customSellVolume']['invalidTimeRange'], ['{maintime}' => $maintime, '{maxtime}' => $maxtime]);
            sendmessage($from_id, $texttime, $backuser, 'HTML');
            return;
        }
        $prodcut = "customvolume_" . $text . "_" . $user['Processing_value_one'];
    } elseif ($user['step'] == "endstepusersom" || $user['step'] == "endstepuserom") {
        $prodcut = $user['Processing_value_one'];
    } else {
        $prodcut = $dataget[1];
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        if (!preg_match('~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i', $text)) {
            sendmessage($from_id, $textbotlang['users']['invalidusername'], $backuser, 'HTML');
            return;
        }
        $loc = $user['Processing_value_one'];
    } else {
        $loc = $prodcut;
    }
    update("user", "Processing_value_one", $loc, "id", $from_id);
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    $parts = explode("_", $loc);
    if ($parts[0] == "customvolume") {
        $info_product['Volume_constraint'] = $parts[2];
        $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['code_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['Service_time'] = $parts[1];
        $info_product['price_product'] = ($parts[2] * $custompricevalue) + ($parts[1] * $customtimevalueprice);
    } else {
        $__q8 = $pdo->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? or Location = '/all') LIMIT 1");
        $__q8->bindValue(1, $loc, PDO::PARAM_STR);
        $__q8->bindValue(2, $user['Processing_value'], PDO::PARAM_STR);
        $__q8->execute();
        $info_product = $__q8->fetch(PDO::FETCH_ASSOC);
    }
    $randomString = bin2hex(random_bytes(2));
    $username_ac = generateUsername($from_id, $marzban_list_get['MethodUsername'], $username, $randomString, $text, $marzban_list_get['namecustom'], $user['namecustom']);
    $username_ac = strtolower($username_ac);
    update("user", "Processing_value_tow", $username_ac, "id", $from_id);
    $volFmt = formatVolumeGb($info_product['Volume_constraint']);
    $info_product['Volume_constraint'] = $volFmt['text'];
    if ($info_product['Service_time'] == 0)
        $info_product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    $info_product['price_product'] = intval($info_product['price_product']) * intval($user['Processing_value_four']);
    $price_product_format = number_format($info_product['price_product']);
    $userbalancepish = number_format($user['Balance']);
    $textin = stripVolumeTrailingUnit(sprintf($textbotlang['users']['sell']['preInvoice2'], $username_ac, $info_product['name_product'], $info_product['Service_time'], $price_product_format, $info_product['Volume_constraint'], $userbalancepish, $user['Processing_value_four']), $volFmt['has_unit']);
    sendmessage($from_id, $textin, $paymentom, 'HTML');
    step('payments', $from_id);
} elseif ($user['step'] == "payments" && $datain == "confirmandgetservice") {
    if (!ctype_digit((string) $user['Processing_value_four']) || intval($user['Processing_value_four']) < 1 || intval($user['Processing_value_four']) > 15) {
        sendmessage($from_id, $textbotlang['common']['invalidInput'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $user['Processing_value_four'] = intval($user['Processing_value_four']);
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    if ($marzban_list_get == false || $marzban_list_get['status'] == "disable") {
        sendmessage($from_id, $textbotlang['users']['sell']['panelUnavailable'], $keyboard, 'html');
        step('home', $from_id);
        return;
    }
    $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
    $custompricevalue = $eextraprice[$user['agent']];
    $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
    $customtimevalueprice = $eextraprice[$user['agent']];
    $parts = explode("_", $user['Processing_value_one']);
    if ($parts[0] == "customvolume") {
        $mainvolume = intval(json_decode($marzban_list_get['mainvolume'], true)[$user['agent']] ?? 0);
        $maxvolume = intval(json_decode($marzban_list_get['maxvolume'], true)[$user['agent']] ?? 0);
        $maintime = intval(json_decode($marzban_list_get['maintime'], true)[$user['agent']] ?? 0);
        $maxtime = intval(json_decode($marzban_list_get['maxtime'], true)[$user['agent']] ?? 0);
        if ((json_decode($marzban_list_get['customvolume'] ?? '[]', true)[$user['agent']] ?? null) != "1" || $marzban_list_get['type'] == "Manualsale"
            || !ctype_digit((string) $parts[1]) || !ctype_digit((string) $parts[2])
            || $parts[2] < $mainvolume || $parts[2] > $maxvolume || $parts[1] < $maintime || $parts[1] > $maxtime) {
            sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], $backuser, 'html');
            step("home", $from_id);
            return;
        }
        $info_product['Volume_constraint'] = $parts[2];
        $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
        $info_product['code_product'] = "customvolume";
        $info_product['Service_time'] = $parts[1];
        $info_product['price_product'] = ($parts[2] * $custompricevalue) + ($parts[1] * $customtimevalueprice);
        $info_product['data_limit_reset'] = "no_reset";
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :location OR Location = '/all') AND agent = :agent AND status_product != 'disable' AND one_buy_status = '0' LIMIT 1");
        $stmt->bindValue(':code_product', $user['Processing_value_one'], PDO::PARAM_STR);
        $stmt->bindValue(':location', $user['Processing_value'], PDO::PARAM_STR);
        $stmt->bindValue(':agent', $user['agent'], PDO::PARAM_STR);
        $stmt->execute();
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (empty($info_product['price_product']) || empty($info_product['price_product']))
        return;
    $priceproduct = $info_product['price_product'] * $user['Processing_value_four'];
    Editmessagetext($from_id, $message_id, $text_inline, null);
    $username_ac = $user['Processing_value_tow'];
    $date = time();
    if (intval($user['pricediscount']) != 0) {
        $result = ($priceproduct * $user['pricediscount']) / 100;
        $priceproduct = $priceproduct - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    $single_price = intval($user['Processing_value_four']) != 0 ? $priceproduct / intval($user['Processing_value_four']) : $priceproduct;
    if ($priceproduct > $user['Balance'] && $user['agent'] != "n2") {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            $Balance_prim = $priceproduct - $user['Balance'];
            $Balance_prims = $user['Balance'] - $priceproduct;
            if ($Balance_prims <= 1)
                $Balance_prims = 0;
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['sell']['noCredit'], $step_payment, 'HTML');
            step('get_step_payment', $from_id);
            return;
        }
    }
    if (!deductBalance($user, $priceproduct)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    $datep = strtotime("+" . $info_product['Service_time'] . "days");
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
        $value = intval($user['number_username']) + $user['Processing_value_four'];
        update("user", "number_username", $value, "id", $from_id);
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($setting['numbercount']) + $user['Processing_value_four'];
            config_set('setting', "numbercount", $value);
        }
    }
    if ($info_product['Service_time'] == 0) {
        $datep = 0;
    } else {
        $datep = strtotime(date("Y-m-d H:i:s", $datep));
    }
    $datac = array(
        'expire' => strtotime(date("Y-m-d H:i:s", $datep)),
        'data_limit' => (int) round((float) $info_product['Volume_constraint'] * 1073741824),
        'from_id' => $from_id,
        'username' => $username,
        'type' => 'buyomdh'
    );
    if ($info_product['inbounds'] != null) {
        $marzban_list_get['inboundid'] = $info_product['inbounds'];
    }
    $notifctions = json_encode(array(
        'volume' => false,
        'time' => false,
    ));
    $Shoppinginfo = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => "helpbtn"],
            ]
        ]
    ]);
    for ($i = 0; $i < $user['Processing_value_four']; $i++) {
        $random_number = random_int(1000000, 9999999);
        $username_acc = $username_ac . "_" . $i;
        $get_username_Check = $ManagePanel->DataUser($marzban_list_get['name_panel'], $username_acc);
        if (isset($get_username_Check['username']) || rowExists("invoice", "username", $username_acc)) {
            $username_acc = $random_number . "_" . $username_acc;
        }
        $randomString = bin2hex(random_bytes(4));
        if (rowExists("invoice", "id_invoice", $randomString)) {
            $randomString = $random_number . $randomString;
        }
        $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_acc, $datac);
        if ($dataoutput['username'] == null) {
            addBalance($from_id, $single_price * (intval($user['Processing_value_four']) - $i));
            $dataoutput['msg'] = json_encode($dataoutput['msg']);
            sendmessage($from_id, $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorBulkAccountCreate'], $dataoutput['msg'], $from_id, $username, $marzban_list_get['name_panel']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            step('home', $from_id);
            return;
        }
        $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username,time_sell, Service_location, name_product, price_product, Volume, Service_time,Status,notifctions) VALUES (?, ?, ?, ?, ?, ?, ?,?,?,?,?)");
        $Status = "active";
        $stmt->execute([$from_id, $randomString, $username_acc, $date, $user['Processing_value'], $info_product['name_product'], $single_price, $info_product['Volume_constraint'], $info_product['Service_time'], $Status, $notifctions]);
        $config = "";
        $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
        if ($marzban_list_get['config'] == "onconfig") {
            if (is_array($dataoutput['configs'])) {
                foreach ($dataoutput['configs'] as $configs) {
                    $config .= $configs;
                }
            }
        }
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
        if ($marzban_list_get['type'] == "WGDashboard") {
            $textbotlang['textbot']['afterPay'] = $textbotlang['users']['sell']['created2'];
        }
        $volFmtBulk = formatVolumeGb($info_product['Volume_constraint']);
        $textcreatuser = str_replace('{username}', "<code>{$dataoutput['username']}</code>", $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $info_product['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $info_product['Service_time'], $textcreatuser);
        $textcreatuser = str_replace('{volume}', $volFmtBulk['text'], $textcreatuser);
        $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links}', "<code>{$config}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links2}', "{$output_config_link}", $textcreatuser);
        $textcreatuser = stripVolumeTrailingUnit($textcreatuser, $volFmtBulk['has_unit']);
        sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $randomString, wireguard: $dataoutput['wireguard'] ?? []);
    }
    sendmessage($from_id, $textbotlang['users']['selectoption'], $keyboard, 'HTML');
    $balanceformatsell = number_format(select("user", "Balance", "id", $from_id, "select")['Balance'], 0);
    $balanceformatsellbefore = number_format($user['Balance'], 0);
    $count_service = $user['Processing_value_four'];
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['bulkAccountCreated'], $from_id, $username, $username_ac, $count_service, $first_name, $user['Processing_value'], $info_product['name_product'], $info_product['Service_time'], $info_product['Volume_constraint'], $balanceformatsellbefore, $balanceformatsell, $randomString, $user['agent'], $user['number'], $info_product['price_product'], $info_product['price_product'], $user['Processing_value_four'], $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $buyreport,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
    step('home', $from_id);
} elseif ($datain == "Add_Balance") {
    update("user", "Processing_value", "0", "id", $from_id);
    update("user", "Processing_value_one", "0", "id", $from_id);
    update("user", "Processing_value_tow", "0", "id", $from_id);
    update("user", "Processing_value_four", "0", "id", $from_id);
    step('home', $from_id);
    if ($setting['get_number'] == "onAuthenticationphone" && $user['step'] != "get_number" && $user['number'] == "none") {
        sendmessage($from_id, $textbotlang['users']['number']['confirming'], $request_contact, 'HTML');
        step('get_number', $from_id);
    }
    if ($user['number'] == "none" && $setting['get_number'] == "onAuthenticationphone")
        return;
    $minbalanceNum = (int) (json_decode(config_get('pay', "minbalance"), true)[$user['agent']] ?? 0);
    $maxbalanceNum = (int) (json_decode(config_get('pay', "maxbalance"), true)[$user['agent']] ?? 0);
    $minbalance = number_format($minbalanceNum);
    $maxbalance = number_format($maxbalanceNum);
    $topupRows = [];
    $presetRaw = trim((string) ($setting['wallet_preset_amounts'] ?? '50000,100000,200000,500000'));
    if ($presetRaw !== '' && $presetRaw !== '0') {
        $presets = array_values(array_filter(array_map(static fn($v) => (int) preg_replace('/\D/', '', (string) $v), explode(',', $presetRaw)), static fn($v) => $v >= $minbalanceNum && ($maxbalanceNum <= 0 || $v <= $maxbalanceNum)));
        $tomanUnit = $textbotlang['common']['labels']['toman'] ?? '';
        foreach (array_chunk(array_slice($presets, 0, 8), 2) as $pair) {
            $row = [];
            foreach ($pair as $amt) {
                $row[] = ['text' => '💳 ' . number_format($amt) . ' ' . $tomanUnit, 'callback_data' => 'topup_preset_' . $amt, 'style' => 'success'];
            }
            $topupRows[] = $row;
        }
    }
    $topupRows[] = [
        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
    ];
    $bakinfos = json_encode(['inline_keyboard' => $topupRows], JSON_UNESCAPED_UNICODE);
    Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['enterAmount'], $minbalance, $maxbalance), $bakinfos, 'HTML');
    step('getprice', $from_id);
    update("user", 'Processing_value', $message_id, "id", $from_id);
} elseif (preg_match('/^topup_preset_(\d+)$/', (string) $datain, $tpm)) {
    $presetAmt = (int) $tpm[1];
    $minbalance = (int) (json_decode(config_get('pay', "minbalance"), true)[$user['agent']] ?? 0);
    $maxbalance = (int) (json_decode(config_get('pay', "maxbalance"), true)[$user['agent']] ?? 0);
    if ($presetAmt < $minbalance || ($maxbalance > 0 && $presetAmt > $maxbalance)) {
        sendmessage($from_id, sprintf($textbotlang['users']['Balance']['amountRangeError'], number_format($minbalance), number_format($maxbalance)), null, 'HTML');
        return;
    }
    update("user", "Processing_value", (string) $presetAmt, "id", $from_id);
    step('get_step_payment', $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['Balance']['selectGateway'], $step_payment);
} elseif ($user['step'] == "getprice") {
    deletemessage($from_id, $user['Processing_value']);
    if (!ctype_digit((string) $text))
        return sendmessage($from_id, $textbotlang['users']['Balance']['errorprice'], null, 'HTML');
    $minbalance = json_decode(config_get('pay', "minbalance"), true)[$user['agent']];
    $maxbalance = json_decode(config_get('pay', "maxbalance"), true)[$user['agent']];
    $balancelast = $text;
    if ($text > $maxbalance or $text < $minbalance) {
        $minbalance = number_format($minbalance);
        $maxbalance = number_format($maxbalance);
        sendmessage($from_id, sprintf($textbotlang['users']['Balance']['amountRangeError'], $minbalance, $maxbalance), null, 'HTML');
        return;
    }
    if ($user['Balance'] < 0 and intval($setting['Debtsettlement']) == 1) {
        $balancruser = abs($user['Balance']);
        if ($text < $balancruser) {
            sendmessage($from_id, sprintf($textbotlang['users']['Balance']['debtRequired'], $balancruser), null, 'HTML');
            return;
        }
    }
    update("user", "Processing_value", $balancelast, "id", $from_id);
    sendmessage($from_id, $textbotlang['users']['Balance']['selectPayment'], $step_payment, 'HTML');
    step('get_step_payment', $from_id);
} elseif (in_array($user['step'], ["get_step_payment", "get_step_payment_buy", "get_step_payment_service"]) && in_array($datain, ["cart_to_offline", "aqayepardakht", "zarinpal", "variza", "tetrapay", "nowpayment", "iranpay1", "iranpay2", "iranpay4", "iranpay3", "digitaltron", "startelegrams"])) {
    if (in_array($user['step'], ["get_step_payment_buy", "get_step_payment_service"], true) && bot_wallet_only_purchase($setting)) {
        sendmessage($from_id, bot_t('wallet_only', $user['lang'] ?? 'fa'), json_encode(['inline_keyboard' => [[['text' => $textbotlang['textbot']['addBalance'], 'callback_data' => 'Add_Balance', 'style' => 'success']]]], JSON_UNESCAPED_UNICODE), 'HTML');
        return;
    }
    if ($user['step'] == "get_step_payment_buy") {
        $pending_order = select("invoice", "*", "id_invoice", $user['Processing_value_one'], "select");
        if ($pending_order == false || $pending_order['Status'] != "unpaid") {
            sendmessage($from_id, $textbotlang['users']['sell']['restartFromStart'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $user['Processing_value'] = $pending_order['payable_amount'];
    } elseif ($user['step'] == "get_step_payment_service") {
        $pending_order = select("service_other", "*", "id", $user['Processing_value_one'], "select");
        if ($pending_order == false || $pending_order['status'] != "unpaid") {
            sendmessage($from_id, $textbotlang['users']['sell']['restartFromStart'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $user['Processing_value'] = $pending_order['payable_amount'];
    }
    if ($datain == "cart_to_offline") {
        $mainbalance = config_get('pay', "minbalancecart");
        $maxbalance = config_get('pay', "maxbalancecart");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        $cardQuery = $pdo->prepare("SELECT * FROM card_number  ORDER BY RAND() LIMIT 1");
        $cardQuery->execute();
        if ($cardQuery === false) {
            error_log('Failed to fetch card_number data: ' . implode(' ', $pdo->errorInfo()));
            sendmessage($from_id, $textbotlang['users']['Balance']['cardRetrieveError'], null, 'HTML');
            return;
        }

        $card_info = ($cardQuery)->fetch(PDO::FETCH_ASSOC);
        if (!$card_info || empty($card_info['cardnumber']) || empty($card_info['namecard'])) {
            sendmessage($from_id, $textbotlang['users']['Balance']['noActiveCard'], null, 'HTML');
            /* freed */
            $cardQuery = null;
            return;
        }

        $card_number = $card_info['cardnumber'];
        $PaySettingname = $card_info['namecard'];
        /* freed */
        $cardQuery = null;
        // Idempotent per-attempt card micro-toman offset (never mutates user.Processing_value so retries cannot stack)
        $cardPrice = bot_apply_card_micro_offset((int) $user['Processing_value'], $setting, $pdo);
        $price_copy = $cardPrice;
        $valueprice = number_format($cardPrice);
        $replacements = [
            '{price}' => $valueprice,
            '{card_number}' => $card_number,
            '{name_card}' => $PaySettingname,
        ];
        $price_copy = intval(round(floatval($cardPrice) * 10));
        $price_toman_str = (string) intval($cardPrice);
        $price_rial_fmt = number_format($price_copy);
        $uLangCard = (string) ($user['lang'] ?? 'fa');
        $exactWarn = match ($uLangCard) {
            'en' => "\n\n⚠️ <b>IMPORTANT:</b> Transfer the <b>EXACT amount</b> (<code>{$valueprice} Toman</code> = <code>{$price_rial_fmt} Rial</code>) with no difference so your payment is <b>auto-approved instantly</b>.",
            'ar' => "\n\n⚠️ <b>تنبيه مهم:</b> يرجى تحويل <b>المبلغ الدقيق</b> (<code>{$valueprice} تومان</code> = <code>{$price_rial_fmt} ريال</code>) دون زيادة أو نقصان ليتم التأكيد <b>تلقائياً وفوراً</b>.",
            'ru' => "\n\n⚠️ <b>ВАЖНО:</b> Переведите <b>ТОЧНУЮ сумму</b> (<code>{$valueprice} Toman</code> = <code>{$price_rial_fmt} Rial</code>) без отклонений для <b>мгновенного автоподтверждения</b>.",
            'zh' => "\n\n⚠️ <b>重要提示：</b>请严格按<b>精确金额</b>（<code>{$valueprice} Toman</code> = <code>{$price_rial_fmt} Rial</code>）转账，以便系统<b>自动秒级确认</b>。",
            default => "\n\n⚠️ <b>تاکید مهم:</b> لطفاً <b>دقیقاً مبلغ فاکتور</b> (<code>{$valueprice} تومان</code> معادل <code>{$price_rial_fmt} ریال</code>) را بدون کم و زیاد واریز کنید تا پرداخت شما <b>به‌صورت خودکار و آنی</b> تایید شود.",
        };
        $textcart = strtr($textbotlang['textbot']['cart'], $replacements) . $exactWarn;
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "cart to cart";
        $stmt->execute([$from_id, $randomString, $dateacc, $cardPrice, $payment_Status, $Payment_Method]);
        linkPaymentToOrder($randomString, $user);
        deletemessage($from_id, $message_id);
        $paidBtnLbl = match ($uLangCard) {
            'en' => '✅ I Paid',
            'ar' => '✅ لقد دفعت',
            'ru' => '✅ Я оплатил',
            'zh' => '✅ 我已付款',
            default => '✅ پرداخت کردم',
        };
        $copyTomanLbl = match ($uLangCard) {
            'en' => '💰 Copy Amount (Toman)',
            'ar' => '💰 نسخ المبلغ (تومان)',
            'ru' => '💰 Сумма (Томан)',
            'zh' => '💰 复制金额(Toman)',
            default => '💰 کپی مبلغ (تومان)',
        };
        $copyRialLbl = match ($uLangCard) {
            'en' => '💵 Copy Amount (Rial)',
            'ar' => '💵 نسخ المبلغ (ريال)',
            'ru' => '💵 Сумма (Риал)',
            'zh' => '💵 复制金额(Rial)',
            default => '💵 کپی مبلغ (ریال)',
        };
        $copyCardLbl = match ($uLangCard) {
            'en' => '💳 Copy Card Number',
            'ar' => '💳 نسخ رقم البطاقة',
            'ru' => '💳 Копировать карту',
            'zh' => '💳 复制卡号',
            default => '💳 کپی شماره کارت',
        };
        $sendresidcart = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $copyCardLbl, 'copy_text' => ["text" => $card_number], 'style' => 'primary'],
                ],
                [
                    ['text' => $copyTomanLbl, 'copy_text' => ["text" => $price_toman_str], 'style' => 'primary'],
                    ['text' => $copyRialLbl, 'copy_text' => ["text" => (string) $price_copy], 'style' => 'primary'],
                ],
                [
                    ['text' => $paidBtnLbl, 'callback_data' => "sendresidcart-" . $randomString, 'style' => 'success'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $gethelp = config_get('pay', "helpcart");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], $data['text']);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], $data['text']);
            }
        }
        $cardPayload = [
            'chat_id' => $from_id,
            'text' => $textcart,
            'reply_markup' => $sendresidcart,
            'parse_mode' => "html",
        ];
        if ((string) ($setting['card_protect_content'] ?? '0') === '1') {
            $cardPayload['protect_content'] = true;
        }
        $message_id = telegram('sendmessage', $cardPayload);
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "aqayepardakht") {
        if ($user['Processing_value'] < 5000) {
            sendmessage($from_id, $textbotlang['users']['Balance']['zarinpal'], null, 'HTML');
            return;
        }
        $mainbalance = config_get('pay', "minbalanceaqayepardakht");
        $maxbalance = config_get('pay', "maxbalanceaqayepardakht");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $pay = createPayaqayepardakht($user['Processing_value'], $randomString);
        if ($pay['status'] != "success") {
            $text_error = json_encode($pay);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorAqayePardakhtLink'], $text_error, $from_id, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed) VALUES (?,?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "aqayepardakht";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method, $pay['transid']]);
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => "https://panel.aqayepardakht.ir/startpay/" . $pay['transid']],
                ]
            ]
        ]);
        $price_format = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['invoiceCreated'], $randomString, $price_format);
        $gethelp = config_get('pay', "helpaqayepardakht");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "zarinpal") {
        if ($user['Processing_value'] < 5000) {
            sendmessage($from_id, $textbotlang['users']['Balance']['zarinpal'], null, 'HTML');
            return;
        }
        $mainbalance = config_get('pay', "minbalancezarinpal");
        $maxbalance = config_get('pay', "maxbalancezarinpal");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $randomString = bin2hex(random_bytes(5));
        $pay = createPayZarinpal($user['Processing_value'], $randomString);
        if ($pay['data']['code'] != 100) {
            $text_error = json_encode($pay['errors']);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorZarinpalLink'], $text_error, $from_id, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $dateacc = date('Y/m/d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed) VALUES (?,?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "zarinpal";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method, $pay['data']['authority']]);
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => "https://www.zarinpal.com/pg/StartPay/" . $pay['data']['authority']],
                ]
            ]
        ]);
        $price_format = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['invoiceCreated2'], $randomString, $price_format);
        $gethelp = config_get('pay', "helpzarinpal");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "tetrapay") {
        $mainbalance = (int) (config_get('pay', "minbalancetetrapay") ?: 30000);
        $maxbalance = (int) (config_get('pay', "maxbalancetetrapay") ?: 3000000);
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => number_format($mainbalance), '{maxbalance}' => number_format($maxbalance)]), $step_payment, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $randomString = 'TP-' . bin2hex(random_bytes(5));
        $pay = createPayTetraPay($user['Processing_value'], $randomString, 'Charge / Order ' . $randomString, $user['number'] ?? null);
        if (!isset($pay['pay_url']) || empty($pay['pay_url'])) {
            if (($pay['error_code'] ?? '') === 'AMOUNT_OUT_OF_RANGE') {
                $tpMin = !empty($pay['min_toman']) ? (int) $pay['min_toman'] : $mainbalance;
                $tpMax = !empty($pay['max_toman']) ? (int) $pay['max_toman'] : $maxbalance;
                if (!empty($pay['min_toman'])) {
                    config_set('pay', 'minbalancetetrapay', (string) $tpMin);
                }
                if (!empty($pay['max_toman'])) {
                    config_set('pay', 'maxbalancetetrapay', (string) $tpMax);
                }
                sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => number_format($tpMin), '{maxbalance}' => number_format($tpMax)]), $step_payment, 'HTML');
                return;
            }
            $text_error = isset($pay['error']) ? $pay['error'] : json_encode($pay);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf('TetraPay link error: %s (user: %s)', $text_error, $from_id);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $dateacc = date('Y/m/d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed) VALUES (?,?,?,?,?,?,?)");
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], 'Unpaid', 'tetrapay', $pay['token']]);
        linkPaymentToOrder($randomString, $user);
        $payButtons = [
            [['text' => $textbotlang['users']['Balance']['payments'], 'url' => $pay['pay_url']]]
        ];
        if (!empty($pay['bot_pay_url'])) {
            $payButtons[] = [['text' => bot_t('tetrapay_bot_btn', $user['lang'] ?? 'fa'), 'url' => $pay['bot_pay_url']]];
        }
        $paymentkeyboard = json_encode(['inline_keyboard' => $payButtons]);
        $price_format = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['invoiceCreated2'], $randomString, $price_format);
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "variza") {
        if ($user['Processing_value'] < 5000) {
            sendmessage($from_id, $textbotlang['users']['Balance']['variza'], null, 'HTML');
            return;
        }
        $mainbalance = config_get('pay', "minbalancevariza");
        $maxbalance = config_get('pay', "maxbalancevariza");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $randomString = bin2hex(random_bytes(5));
        $pay = createPayVariza($user['Processing_value'], $randomString);
        if (!isset($pay['pay_url']) || empty($pay['pay_url'])) {
            $text_error = isset($pay['error']) ? $pay['error'] : json_encode($pay);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorZarinpalLink'] ?? 'Variza link error: %s user %s', $text_error, $from_id);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $dateacc = date('Y/m/d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed) VALUES (?,?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "variza";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method, $pay['slug'] ?? $randomString]);
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => $pay['pay_url']],
                ]
            ]
        ]);
        $price_format = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['invoiceCreated2'], $randomString, $price_format);
        $gethelp = config_get('pay', "helpvariza");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "nowpayment") {
        $rates = rate_arze();
        if ($rates === null) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $trx = $rates['TRX'];
        $usd = $rates['USD'];
        $trxprice = $user['Processing_value'] / $trx;
        $usdprice = $user['Processing_value'] / $usd;
        $mainbalance = config_get('pay', "minbalancenowpayment");
        $maxbalance = config_get('pay', "maxbalancenowpayment");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $pay = nowPayments('invoice', $usdprice, $randomString, 'TopUp - ' . $from_id);
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed) VALUES (?,?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "nowpayment";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method, $pay['id']]);
        if (!isset($pay['id'])) {
            $text_error = json_encode($pay);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorCryptoLink2'], $text_error, $from_id, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => $pay['invoice_url']],
                ]
            ]
        ]);
        $price_format = number_format($user['Processing_value'], 0);
        $USD = number_format($usd);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['cryptoInstruction2'], $randomString, $price_format, $USD);
        $gethelp = config_get('pay', "helpnowpayment");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "iranpay1") {
        $rates = rate_arze();
        if ($rates === null || empty($rates['TRX']) || empty($rates['USD'])) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $trx = $rates['TRX'];
        $usd = $rates['USD'];
        $trxprice = round($user['Processing_value'] / $trx, 2);
        $usdprice = $user['Processing_value'] / $usd;
        $mainbalance = config_get('pay', "minbalanceiranpay1");
        $maxbalance = config_get('pay', "maxbalanceiranpay1");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "Currency Rial 1";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method]);
        $pay = createInvoiceiranpay1($user['Processing_value'], $randomString);
        if ($pay['status'] != "100") {
            $text_error = $pay['message'];
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorPaymentLink'], $text_error, $from_id, $Payment_Method, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);
        update("payment_report", "dec_not_confirmed", $pay['Authority'], "id_order", $randomString);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['payment'], 'url' => $pay['payment_url_bot']]
                ]
            ]
        ]);
        $pricetoman = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['transactionCreated'], $randomString, $pricetoman);
        $gethelp = config_get('pay', "helpiranpay1");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "iranpay2") {
        $mainbalance = config_get('pay', "minbalanceiranpay2");
        $maxbalance = config_get('pay', "maxbalanceiranpay2");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "Currency Rial 2";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method]);
        $payment = cubepay($randomString, $user['Processing_value'], $from_id);
        if (empty($payment['success'])) {
            $text_error = json_encode($payment);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorPaymentLink2'], $text_error, $from_id, $Payment_Method, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => $payment['payment_link']]
                ]
            ]
        ]);
        $pricetoman = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['transactionCreated2'], $randomString, $pricetoman);
        $gethelp = config_get('pay', "helpiranpay2");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
        $cubepayCardText = cubepayCardDetailsText($payment);
        if ($cubepayCardText !== null) {
            sendmessage($from_id, $cubepayCardText, null, 'HTML');
        }
    } elseif ($datain == "iranpay4") {
        $mainbalance = getPaySettingValue('minbalanceiranpay4', '0');
        $maxbalance = getPaySettingValue('maxbalanceiranpay4', '0');
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }

        $dailylimit = intval(getPaySettingValue('dailylimitiranpay4', '0'));
        if ($dailylimit > 0) {
            $dateacc = date('Y/m/d');
            $stmt = $pdo->prepare("SELECT SUM(price) as price FROM payment_report WHERE Payment_Method = 'AbanGateway' AND payment_Status = 'paid' AND time LIKE :today");
            $stmt->execute([':today' => '%' . $dateacc . '%']);
            $sumpayment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (intval($sumpayment['price']) >= $dailylimit) {
                sendmessage($from_id, $textbotlang['users']['Balance']['queueBusy'], null, 'HTML');
                return;
            }
        }

        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));

        // The row is written before the link is asked for. A confirmation that
        // arrives while the gateway is still answering finds an order to attach
        // itself to instead of being told it does not exist.
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $Payment_Method = "AbanGateway";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], "Unpaid", $Payment_Method]);

        $pay = createPayiranpay4($user['Processing_value'], $randomString, $from_id);
        if (empty($pay['success']) || empty($pay['payment_link'])) {
            $text_error = json_encode($pay);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorPaymentLink3'], $text_error, $from_id, $Payment_Method, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);

        $pricetoman = number_format($user['Processing_value'], 0);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => $pay['payment_link']]
                ]
            ]
        ]);
        $textiranpay4 = sprintf($textbotlang['users']['Balance']['transactionCreated3'], $randomString, $pricetoman);
        $cardInvoice = abangatewayCardInvoice($pay, $randomString);
        $message_id = $cardInvoice === null ? null : sendmessage($from_id, $cardInvoice['text'], $cardInvoice['keyboard'], 'HTML');
        if (empty($message_id['ok'])) {
            $message_id = sendmessage($from_id, $textiranpay4, $paymentkeyboard, 'HTML');
        }
        updatePaymentMessageId($message_id, $randomString);
        step('home', $from_id);
    } elseif ($datain == "iranpay3") {
        $dateacc = date('Y/m/d');
        $query = "SELECT SUM(price) as price FROM payment_report WHERE  Payment_Method = 'Currency Rial 3' AND  time LIKE :dateacc";
        $stmt = $pdo->prepare($query);
        $stmt->execute([':dateacc' => "%$dateacc%"]);
        $sumpayment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (intval($sumpayment['price']) > 1000000) {
            sendmessage($from_id, $textbotlang['users']['Balance']['queueBusy'], null, 'HTML');
            return;
        }
        $rates = rate_arze();
        if ($rates === null) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $trx = $rates['TRX'];
        $usd = $rates['USD'];
        $trxprice = $user['Processing_value'] / $trx;
        $usdprice = $user['Processing_value'] / $usd;
        $mainbalance = config_get('pay', "minbalanceiranpay");
        $maxbalance = config_get('pay', "maxbalanceiranpay");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], null, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "Currency Rial 3";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method]);
        $paylink = createInvoice($trxprice);
        if (!$paylink['success']) {
            $text_error = $paylink['message'];
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorPaymentLink3'], $text_error, $from_id, $Payment_Method, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);
        update("payment_report", "dec_not_confirmed", $paylink['data']['id'], "id_order", $randomString);
        $pricetoman = number_format($user['Processing_value'], 0);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['diamondPayment'], 'url' => "t.me/AvidTrx_Bot?start=" . $paylink['data']['id']]
                ],
            ]
        ]);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['transactionCreated3'], $randomString, $pricetoman);
        $gethelp = config_get('pay', "helpiranpay3");
        if ($gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        step("getvoocherx", $from_id);
        savedata("clear", "id_payment", $randomString);
    } elseif ($datain == "digitaltron") {
        $rates = rate_arze();
        if ($rates === null) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $trx = $rates['TRX'];
        $usd = $rates['USD'];
        $trxprice = round($user['Processing_value'] / $trx, 2);
        $usdprice = round($user['Processing_value'] / $usd, 2);
        if ($trxprice <= 1) {
            sendmessage($from_id, $textbotlang['users']['Balance']['changeto'], null, 'HTML');
            return;
        }
        $mainbalancedigitaltron = config_get('pay', "minbalancedigitaltron");
        $maxbalancedigitaltron = config_get('pay', "maxbalancedigitaltron");
        if ($user['Processing_value'] < $mainbalancedigitaltron || $user['Processing_value'] > $maxbalancedigitaltron) {
            $mainbalance = number_format($mainbalancedigitaltron);
            $maxbalance = number_format($maxbalancedigitaltron);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "arze digital offline";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method]);
        linkPaymentToOrder($randomString, $user);
        $affilnecurrency = config_get('pay', "walletaddress");
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['sendDepositLink'], 'callback_data' => "sendresidarze-{$randomString}"]
                ]
            ]
        ]);
        $formatprice = number_format($user['Processing_value'], 0);
        $textnowpayments = sprintf($textbotlang['users']['Balance']['transactionCreatedTron'], $randomString, $affilnecurrency, $trxprice, $formatprice);
        $gethelp = getPaySettingValue('helpofflinearze');
        if ($gethelp !== null && $gethelp != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textnowpayments, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    } elseif ($datain == "startelegrams") {
        $rates = rate_arze(['USD', 'Ton']);
        if ($rates === null) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            return;
        }
        $usd = $rates['USD'];
        $usdprice = round($user['Processing_value'] / $usd, 2);
        $starAmount = $usd * 0.016;
        $starAmount = intval($user['Processing_value'] / $starAmount);
        $mainbalance = config_get('pay', "minbalancestar");
        $maxbalance = config_get('pay', "maxbalancestar");
        if ($user['Processing_value'] < $mainbalance || $user['Processing_value'] > $maxbalance) {
            $mainbalance = number_format($mainbalance);
            $maxbalance = number_format($maxbalance);
            sendmessage($from_id, strtr($textbotlang['users']['Balance']['depositRange'], ['{mainbalance}' => $mainbalance, '{maxbalance}' => $maxbalance]), null, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        sendmessage($from_id, $textbotlang['users']['Balance']['linkpayments'], $keyboard, 'HTML');
        $dateacc = date('Y/m/d H:i:s');
        $randomString = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method) VALUES (?,?,?,?,?,?)");
        $payment_Status = "Unpaid";
        $Payment_Method = "Star Telegram";
        $stmt->execute([$from_id, $randomString, $dateacc, $user['Processing_value'], $payment_Status, $Payment_Method]);
        $affilnecurrency = config_get('pay', "walletaddress");
        $straCreateLink = telegram('createInvoiceLink', [
            'title' => "Buy for Price {$user['Processing_value']}",
            'description' => "Buy price",
            'payload' => $randomString,
            'currency' => "XTR",
            'prices' => json_encode(array(
                array(
                    'label' => "Price",
                    'amount' => $starAmount
                )
            ))
        ]);
        if ($straCreateLink['ok'] == false) {
            $text_error = json_encode($straCreateLink);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            step('home', $from_id);
            $ErrorsLinkPayment = sprintf($textbotlang['Admin']['reportgroup']['errorStarInvoice'], $text_error, $from_id, $Payment_Method, $username);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $ErrorsLinkPayment,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        linkPaymentToOrder($randomString, $user);
        $paymentkeyboard = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['payments'], 'url' => $straCreateLink['result']]
                ]
            ]
        ]);
        $formatprice = number_format($user['Processing_value'], 0);
        $textstar = sprintf($textbotlang['users']['Balance']['transactionCreatedStar'], $randomString, $starAmount, $formatprice, $formatprice);
        $gethelp = config_get('pay', "helpstar");
        if (intval($gethelp) != 2) {
            $data = json_decode($gethelp, true);
            if ($data['type'] == "text") {
                sendmessage($from_id, $data['text'], null, 'HTML');
            } elseif ($data['type'] == "photo") {
                sendphoto($from_id, $data['photoid'], null);
            } elseif ($data['type'] == "video") {
                sendvideo($from_id, $data['videoid'], null);
            }
        }
        $message_id = sendmessage($from_id, $textstar, $paymentkeyboard, 'HTML');
        updatePaymentMessageId($message_id, $randomString);
    }
} elseif (preg_match('/^sendresidcart-(.*)/', $datain, $dataget)) {
    $timefivemin = time() - 120;
    $timefivemin = date('Y/m/d H:i:s', intval($timefivemin));
    $sql = "SELECT * FROM payment_report WHERE id_user = :from_id AND Payment_Method = 'cart to cart' AND at_updated > :timefivemin";
    $stmt = $pdo->prepare($sql);
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':timefivemin', $timefivemin, PDO::PARAM_STR);
    $stmt->execute();
    $paymentcount = $stmt->rowCount();
    if ($paymentcount != 0 and !in_array($from_id, $admin_ids)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['receiptCooldown'], null, 'HTML');
        return;
    }
    $payemntcheck = select("payment_report", "*", "id_order", $dataget[1], "select");
    if (!is_array($payemntcheck) || (string) $payemntcheck['id_user'] !== (string) $from_id) {
        return;
    }
    if ($payemntcheck['payment_Status'] == "paid") {
        sendmessage($from_id, $textbotlang['users']['Balance']['alreadyConfirmed'], null, 'HTML');
        return;
    }
    if ($payemntcheck['payment_Status'] == "expire") {
        sendmessage($from_id, $textbotlang['users']['Balance']['transactionExpired'], null, 'HTML');
        return;
    }
    deletemessage($from_id, $message_id);
    $hasAutoSms = trim((string) config_get('setting', 'sms_webhook_secret', '')) !== '';
    if ($hasAutoSms) {
        $uLangPay = (string) ($user['lang'] ?? 'fa');
        $ordSafe = htmlspecialchars((string) $dataget[1], ENT_QUOTES, 'UTF-8');
        $amtFmt = number_format((int) ($payemntcheck['price'] ?? 0));
        $waitMsg = match ($uLangPay) {
            'en' => "⏳ <b>Auto-verifying your payment...</b>\n\n🧾 Order: <code>#{$ordSafe}</code>\n💰 Exact Invoice Amount: <b>{$amtFmt} Toman</b>\n\n✅ If you transferred the exact amount above, please wait a few seconds — your service will activate <b>automatically</b>.\n⚠️ If you transferred a different amount or it isn't confirmed within 1 minute, tap the button below to upload your receipt.",
            'ar' => "⏳ <b>جاري التحقق التلقائي من دفعتك...</b>\n\n🧾 الطلب: <code>#{$ordSafe}</code>\n💰 المبلغ الدقيق: <b>{$amtFmt} تومان</b>\n\n✅ إذا حوّلت المبلغ الدقيق أعلاه، انتظر بضع ثوانٍ ليتم تفعيل خدمتك <b>تلقائياً</b>.\n⚠️ إذا حوّلت مبلغاً مختلفاً أو لم يتم التأكيد خلال دقيقة، اضغط الزر أدناه لإرسال الإيصال.",
            'ru' => "⏳ <b>Автоматическая проверка оплаты...</b>\n\n🧾 Заказ: <code>#{$ordSafe}</code>\n💰 Точная сумма: <b>{$amtFmt} Toman</b>\n\n✅ Если вы перевели точную сумму, подождите несколько секунд — сервис активируется <b>автоматически</b>.\n⚠️ Если сумма отличается или подтверждение не пришло за 1 минуту, нажмите кнопку ниже для отправки чека.",
            'zh' => "⏳ <b>正在自动核验您的付款...</b>\n\n🧾 订单号：<code>#{$ordSafe}</code>\n💰 应付金额：<b>{$amtFmt} Toman</b>\n\n✅ 若您已按精确金额转账，请稍候几秒，系统将<b>自动激活</b>服务。\n⚠️ 若转账金额不同或超过1分钟未确认，请点击下方按钮上传回执。",
            default => "⏳ <b>در حال تایید خودکار پرداخت شما هستیم...</b>\n\n🧾 کد سفارش: <code>#{$ordSafe}</code>\n💰 مبلغ دقیق فاکتور: <b>{$amtFmt} تومان</b>\n\n✅ اگر دقیقاً همین مبلغ را واریز کرده‌اید، چند ثانیه صبر کنید؛ سرویس شما <b>به‌صورت خودکار</b> پس از دریافت پیامک بانکی فعال می‌شود.\n⚠️ اگر مبلغ دقیق فاکتور را واریز نکرده‌اید یا پس از ۱ دقیقه تایید نشد، دکمه زیر را برای ارسال تصویر رسید بزنید:",
        };
        $manualBtnLabel = match ($uLangPay) {
            'en' => '📤 Upload Receipt (Manual Verify)',
            'ar' => '📤 إرسال صورة الإيصال (تحقق يدوي)',
            'ru' => '📤 Отправить чек (ручная проверка)',
            'zh' => '📤 上传付款回执（人工审核）',
            default => '📤 ارسال تصویر رسید (تایید دستی)',
        };
        $waitKb = json_encode([
            'inline_keyboard' => [
                [['text' => $manualBtnLabel, 'callback_data' => 'manualresidcart-' . $dataget[1], 'style' => 'primary']],
                [['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'backuser', 'style' => 'danger']],
            ],
        ], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, $waitMsg, $waitKb, 'HTML');
    } else {
        sendmessage($from_id, $textbotlang['users']['Balance']['askReceiptImage'], $backuser, 'HTML');
        step('cart_to_cart_user', $from_id);
        update("user", "Processing_value", $dataget[1], "id", $from_id);
    }
} elseif (preg_match('/^manualresidcart-(.*)/', $datain, $dataget)) {
    $payemntcheck = select("payment_report", "*", "id_order", $dataget[1], "select");
    if (!is_array($payemntcheck) || (string) $payemntcheck['id_user'] !== (string) $from_id) {
        return;
    }
    if ($payemntcheck['payment_Status'] == "paid") {
        sendmessage($from_id, $textbotlang['users']['Balance']['alreadyConfirmed'], null, 'HTML');
        return;
    }
    if ($payemntcheck['payment_Status'] == "expire") {
        sendmessage($from_id, $textbotlang['users']['Balance']['transactionExpired'], null, 'HTML');
        return;
    }
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['Balance']['askReceiptImage'], $backuser, 'HTML');
    step('cart_to_cart_user', $from_id);
    update("user", "Processing_value", $dataget[1], "id", $from_id);
} elseif (preg_match('/^sendresidarze-(.*)/', $datain, $dataget) and $text_inline != null) {
    $payemntcheck = select("payment_report", "*", "id_order", $dataget[1], "select");
    if (!is_array($payemntcheck) || (string) $payemntcheck['id_user'] !== (string) $from_id) {
        return;
    }
    if ($payemntcheck['payment_Status'] == "paid") {
        sendmessage($from_id, $textbotlang['users']['Balance']['alreadyConfirmed'], null, 'HTML');
        return;
    }
    if ($payemntcheck['payment_Status'] == "expire") {
        sendmessage($from_id, $textbotlang['users']['Balance']['transactionExpired'], null, 'HTML');
        return;
    }
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['Balance']['askReceiptOrTron'], $backuser, 'HTML');
    step('getresidcurrency', $from_id);
    update("user", "Processing_value", $dataget[1], "id", $from_id);
} elseif ($user['step'] == "getresidcurrency") {
    $format_balance = number_format($user['Balance'], 0);
    step('home', $from_id);
    $PaymentReport = select("payment_report", "*", "id_order", $user['Processing_value'], "select");
    $Paymentusercount = select("payment_report", "*", "id_user", $PaymentReport['id_user'], "count");
    if ($PaymentReport == false) {
        sendmessage($from_id, $textbotlang['users']['Balance']['restartPurchaseOrPay'], $keyboard, 'HTML');
        return;
    }
    $Confirm_pay = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['Balance']['confirmPaying'], 'callback_data' => "Confirm_pay_{$PaymentReport['id_order']}", 'style' => 'success'],
                ['text' => $textbotlang['users']['Balance']['rejectPay'], 'callback_data' => "reject_pay_{$PaymentReport['id_order']}", 'style' => 'danger'],
            ],
            [
                ['text' => $textbotlang['users']['Balance']['addBalanceUser'], 'callback_data' => "addbalamceuser_{$PaymentReport['id_order']}", 'style' => 'primary'],
                ['text' => $textbotlang['users']['Balance']['blockedfake'], 'callback_data' => "blockuserfake_{$PaymentReport['id_user']}", 'style' => 'danger'],
            ]
        ]
    ]);
    $textdiscount = "";
    $format_price_cart = number_format($PaymentReport['price'], 0);
    $payment_order = paymentOrder($PaymentReport['id_order']);
    $get_invoice = $payment_order['invoice'];
    $service_order = $payment_order['service'];
    $service_value = $service_order ? json_decode($service_order['value'], true) : [];
    if ($get_invoice) {
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentService'], $get_invoice['username'], $get_invoice['name_product'], $get_invoice['Volume'], $get_invoice['Service_time'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $Paymentusercount, $format_price_cart, $caption, $text);
    } elseif ($service_order && $service_order['type'] == "extend_user") {
        $usernamepanel = $service_order['username'];
        $service_other = $service_value;
        $nameloc = select("invoice", "*", "username", $usernamepanel, "select");
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
        $custompricevalue = $eextraprice[$user['agent']];
        $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
        $customtimevalueprice = $eextraprice[$user['agent']];
        $codeproduct = $service_other['code_product'];
        if ($codeproduct == "custom_volume") {
            $prodcut['code_product'] = "custom_volume";
            $prodcut['name_product'] = $nameloc['name_product'];
            $prodcut['price_product'] = ($service_other['volumebuy'] * $custompricevalue) + ($nameloc['Service_time'] * $customtimevalueprice);
            $prodcut['Service_time'] = $service_other['Service_time'];
            $prodcut['Volume_constraint'] = $service_other['volumebuy'];
        } else {
            $nameloc = select("invoice", "*", "username", $usernamepanel, "select");
            $__q11 = $pdo->prepare("SELECT * FROM product WHERE (Location = ? OR Location = '/all') AND agent= ? AND code_product = ?");
            $__q11->bindValue(1, $nameloc['Service_location'], PDO::PARAM_STR);
            $__q11->bindValue(2, $user['agent'], PDO::PARAM_STR);
            $__q11->bindValue(3, $codeproduct, PDO::PARAM_STR);
            $__q11->execute();
            $prodcut = $__q11->fetch(PDO::FETCH_ASSOC);
        }
        $Confirm_pay = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['confirmPaying'], 'callback_data' => "Confirm_pay_{$PaymentReport['id_order']}"],
                    ['text' => $textbotlang['users']['Balance']['rejectPay'], 'callback_data' => "reject_pay_{$PaymentReport['id_order']}"],
                ],
                [
                    ['text' => $textbotlang['users']['Balance']['addBalanceUser'], 'callback_data' => "addbalamceuser_{$PaymentReport['id_order']}"],
                    ['text' => $textbotlang['users']['Balance']['blockedfake'], 'callback_data' => "blockuserfake_{$PaymentReport['id_user']}"],
                ],
                [
                    ['text' => $textbotlang['keyboard']['configInfo'], 'callback_data' => "manageinvoice_{$nameloc['id_invoice']}"],
                ]
            ]
        ]);
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentRenew'], $usernamepanel, $prodcut['name_product'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $Paymentusercount, $format_price_cart, $caption, $text);
    } elseif ($service_order && $service_order['type'] == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volumes = $service_value['volume_value'];
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentExtraVolume'], $usernamepanel, $volumes, $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $Paymentusercount, $format_price_cart, $caption, $text);
    } elseif ($service_order && $service_order['type'] == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $time = $service_value['day'];
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentExtraTime'], $usernamepanel, $time, $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $Paymentusercount, $format_price_cart, $caption, $text);
    } else {

        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalance'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $Paymentusercount, $format_price_cart, $caption, $text);
    }
    $sentToGroup = false;
    $noteUser = trim((string) $caption) !== '' ? (string) $caption : trim((string) $text);
    $receiptCaption = formatAdminReceiptCard($PaymentReport, $user, $payment_order, (string) $first_name, $noteUser);
    $textsendrasid = $receiptCaption;
    if (!empty($setting['Channel_Report'])) {
        $verifyTopic = config_get('topic', 'verify_payment') ?: config_get('topic', 'paymentreport');
        if ($photo) {
            $gRes = telegram('sendphoto', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $verifyTopic,
                'photo' => $photoid,
                'caption' => $receiptCaption,
                'reply_markup' => $Confirm_pay,
                'parse_mode' => "HTML",
            ]);
        } else {
            $gRes = telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $verifyTopic,
                'text' => $textsendrasid,
                'reply_markup' => $Confirm_pay,
                'parse_mode' => "HTML",
            ]);
        }
        $sentToGroup = is_array($gRes) && !empty($gRes['ok']);
    }
    if (!$sentToGroup) {
        foreach ($admin_ids as $id_admin) {
            $adminrulecheck = select("admin", "*", "id_admin", $id_admin, "select");
            if ($adminrulecheck['rule'] == "support")
                continue;
            if ($photo) {
                telegram('sendphoto', [
                    'chat_id' => $id_admin,
                    'photo' => $photoid,
                    'caption' => $receiptCaption,
                    'reply_markup' => $Confirm_pay,
                    'parse_mode' => "HTML",
                ]);
            } else {
                sendmessage($id_admin, $textsendrasid, $Confirm_pay, 'HTML');
            }
        }
    }
    if ($get_invoice) {
        sendmessage($from_id, $textbotlang['users']['Balance']['sendReceiptAndConfig'] . bot_t('order_tracking_line', $user['lang'] ?? 'fa', ['code' => htmlspecialchars((string) $PaymentReport['id_order'], ENT_QUOTES, 'UTF-8')]), $keyboard, 'HTML');
    } else {
        sendmessage($from_id, $textbotlang['users']['Balance']['sendReceipt'], $keyboard, 'HTML');
    }
    update("payment_report", "payment_Status", "waiting", "id_order", $PaymentReport['id_order']);
    update("payment_report", "dec_not_confirmed", "$text $caption", "id_order", $PaymentReport['id_order']);
    $dateacc = date('Y/m/d H:i:s');
    update("payment_report", "at_updated", $dateacc, "id_order", $PaymentReport['id_order']);
} elseif ($user['step'] == "cart_to_cart_user") {
    $format_balance = number_format($user['Balance'], 0);
    if (!$photo or isset($update['message']['media_group_id'])) {
        sendmessage($from_id, $textbotlang['users']['Balance']['onlyOneImage'], null, 'HTML');
        return;
    }
    step('home', $from_id);
    $PaymentReport = select("payment_report", "*", "id_order", $user['Processing_value']);
    if ($PaymentReport == false) {
        sendmessage($from_id, $textbotlang['users']['infoFetchErrorRestart'], $keyboard, 'HTML');
        return;
    }
    // Optional Vision OCR + Real Bank SMS Cross-Verification (anti-fraud: never approves without matching bank SMS)
    $ocrAdminNote = '';
    if (($PaymentReport['payment_Status'] ?? '') !== 'paid' && trim((string) config_get('setting', 'receipt_ocr_api_key', '')) !== '' && is_file(__DIR__ . '/core/ReceiptAutoMatcher.php')) {
        require_once __DIR__ . '/core/ReceiptAutoMatcher.php';
        $tgImg = receipt_ocr_download_tg_photo((string) ($APIKEY ?? ''), (string) $photoid);
        if (is_array($tgImg)) {
            $ocrRes = receipt_ocr_extract($tgImg['base64'], $tgImg['mime']);
            $ocrCheck = receipt_ocr_cross_verify_sms($pdo, $PaymentReport, $ocrRes, static function (array $paidRow, array $smsRow, array $ocrData) use ($setting, $user, $first_name, $caption, $photoid): void {
                clearSelectCache('payment_report');
                $ordId = (string) $paidRow['id_order'];
                DirectPayment($ordId, __DIR__ . '/images.jpg');
                if (!empty($setting['Channel_Report'])) {
                    $chatRep = $setting['Channel_Report'];
                    $vTopic = config_get('topic', 'verify_payment') ?: config_get('topic', 'paymentreport');
                    $pOrder = paymentOrder($ordId);
                    $cardCap = formatAdminReceiptCard($paidRow, $user, $pOrder, (string) $first_name, trim((string) $caption . ' | تایید خودکار OCR + پیامک بانکی'));
                    $infoKb = json_encode(['inline_keyboard' => [[['text' => 'ℹ️ اطلاعات بیشتر', 'callback_data' => 'auto_info_' . $ordId, 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);
                    $sentP = telegram('sendphoto', [
                        'chat_id' => $chatRep,
                        'message_thread_id' => $vTopic,
                        'photo' => $photoid,
                        'caption' => $cardCap,
                        'reply_markup' => $infoKb,
                        'parse_mode' => 'HTML',
                    ]);
                    $mId = (int) ($sentP['result']['message_id'] ?? 0);
                    if ($mId > 0) {
                        telegram('setMessageReaction', [
                            'chat_id' => $chatRep,
                            'message_id' => $mId,
                            'reaction' => json_encode([['type' => 'emoji', 'emoji' => '👍']]),
                        ]);
                        telegram('sendmessage', [
                            'chat_id' => $chatRep,
                            'message_thread_id' => $vTopic,
                            'reply_to_message_id' => $mId,
                            'text' => "👆🏻 پرداخت با کد پیگیری <code>#{$ordId}</code> با تطبیق خودکار <b>OCR + پیامک بانکی</b> تایید گردید.",
                            'parse_mode' => 'HTML',
                            'reply_markup' => $infoKb,
                        ]);
                    }
                    $payTopic = config_get('topic', 'paymentreport');
                    $amtFmt = number_format((int) ($paidRow['price'] ?? 0));
                    telegram('sendmessage', [
                        'chat_id' => $chatRep,
                        'message_thread_id' => $payTopic ?: null,
                        'text' => "🤖 <b>تایید خودکار OCR + پیامک بانکی</b>\n\n🧾 کد سفارش: <code>#{$ordId}</code>\n👤 کاربر: <code>{$paidRow['id_user']}</code>\n💰 مبلغ واقعی: <b>{$amtFmt} تومان</b>",
                        'parse_mode' => 'HTML',
                        'reply_markup' => $infoKb,
                    ]);
                }
            });
            if (!empty($ocrCheck['matched'])) {
                return;
            }
            if (!empty($ocrCheck['admin_note'])) {
                $ocrAdminNote = "\n\n" . $ocrCheck['admin_note'];
            }
        }
    }
    $Confirm_pay = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['Balance']['confirmPaying'], 'callback_data' => "Confirm_pay_{$PaymentReport['id_order']}", 'style' => 'success'],
                ['text' => $textbotlang['users']['Balance']['rejectPay'], 'callback_data' => "reject_pay_{$PaymentReport['id_order']}", 'style' => 'danger'],
            ],
            [
                ['text' => $textbotlang['users']['Balance']['addBalanceUser'], 'callback_data' => "addbalamceuser_{$PaymentReport['id_order']}", 'style' => 'primary'],
                ['text' => $textbotlang['users']['Balance']['blockedfake'], 'callback_data' => "blockuserfake_{$PaymentReport['id_user']}", 'style' => 'danger'],
            ]
        ]
    ]);
    $format_price_cart = number_format($PaymentReport['price'], 0);
    $payment_order = paymentOrder($PaymentReport['id_order']);
    $get_invoice = $payment_order['invoice'];
    $service_order = $payment_order['service'];
    $service_value = $service_order ? json_decode($service_order['value'], true) : [];
    if ($get_invoice) {
        $textdiscount = "";
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentService2'], $get_invoice['username'], $get_invoice['name_product'], $get_invoice['Volume'], $get_invoice['Service_time'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $format_price_cart);
        sendmessage($from_id, $textbotlang['users']['Balance']['sendReceiptAndConfig'] . bot_t('order_tracking_line', $user['lang'] ?? 'fa', ['code' => htmlspecialchars((string) $PaymentReport['id_order'], ENT_QUOTES, 'UTF-8')]), $keyboard, 'HTML');
    } elseif ($service_order && $service_order['type'] == "extend_user") {
        $usernamepanel = $service_order['username'];
        $service_other = $service_value;
        $nameloc = select("invoice", "*", "username", $usernamepanel, "select");
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $eextraprice = json_decode($marzban_list_get['pricecustomvolume'], true);
        $custompricevalue = $eextraprice[$user['agent']];
        $eextraprice = json_decode($marzban_list_get['pricecustomtime'], true);
        $customtimevalueprice = $eextraprice[$user['agent']];
        $codeproduct = $service_other['code_product'];
        if ($codeproduct == "custom_volume") {
            $prodcut['code_product'] = "custom_volume";
            $prodcut['name_product'] = $nameloc['name_product'];
            $prodcut['price_product'] = ($service_other['volumebuy'] * $custompricevalue) + ($service_other['Service_time'] * $customtimevalueprice);
            $prodcut['Service_time'] = $service_other['Service_time'];
            $prodcut['Volume_constraint'] = $service_other['volumebuy'];
        } else {
            $nameloc = select("invoice", "*", "username", $usernamepanel, "select");
            $__q12 = $pdo->prepare("SELECT * FROM product WHERE (Location = ? OR Location = '/all') AND agent= ? AND code_product = ?");
            $__q12->bindValue(1, $nameloc['Service_location'], PDO::PARAM_STR);
            $__q12->bindValue(2, $user['agent'], PDO::PARAM_STR);
            $__q12->bindValue(3, $codeproduct, PDO::PARAM_STR);
            $__q12->execute();
            $prodcut = $__q12->fetch(PDO::FETCH_ASSOC);
        }
        $Confirm_pay = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['Balance']['confirmPaying'], 'callback_data' => "Confirm_pay_{$PaymentReport['id_order']}"],
                    ['text' => $textbotlang['users']['Balance']['rejectPay'], 'callback_data' => "reject_pay_{$PaymentReport['id_order']}"],
                ],
                [
                    ['text' => $textbotlang['users']['Balance']['addBalanceUser'], 'callback_data' => "addbalamceuser_{$PaymentReport['id_order']}"],
                    ['text' => $textbotlang['users']['Balance']['blockedfake'], 'callback_data' => "blockuserfake_{$PaymentReport['id_user']}"],
                ],
                [
                    ['text' => $textbotlang['keyboard']['configInfo'], 'callback_data' => "manageinvoice_{$nameloc['id_invoice']}"],
                ]
            ]
        ]);
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentRenew2'], $usernamepanel, $prodcut['name_product'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $format_price_cart);
        sendmessage($from_id, $textbotlang['users']['Balance']['receiptSentRenew'], $keyboard, 'HTML');
    } elseif ($service_order && $service_order['type'] == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volumes = $service_value['volume_value'];
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentExtraVolume2'], $usernamepanel, $volumes, $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $format_price_cart);
        sendmessage($from_id, $textbotlang['users']['Balance']['receiptSentExtraVolume'], $keyboard, 'HTML');
    } elseif ($service_order && $service_order['type'] == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $time = $service_value['day'];
        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentExtraTime2'], $usernamepanel, $time, $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $format_price_cart);
        sendmessage($from_id, $textbotlang['users']['Balance']['receiptSentExtraTime'], $keyboard, 'HTML');
    } else {

        $textsendrasid = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalance2'], $first_name, $from_id, $from_id, $format_balance, $PaymentReport['id_order'], $username, $format_price_cart);
        sendmessage($from_id, $textbotlang['users']['Balance']['sendReceipt'] . bot_t('order_tracking_line', $user['lang'] ?? 'fa', ['code' => htmlspecialchars((string) $PaymentReport['id_order'], ENT_QUOTES, 'UTF-8')]), $keyboard, 'HTML');
    }
    $sentToGroup = false;
    $receiptCaption = formatAdminReceiptCard($PaymentReport, $user, $payment_order, (string) $first_name, (string) $caption) . $ocrAdminNote;
    $textsendrasid = $receiptCaption;
    if (!empty($setting['Channel_Report'])) {
        $verifyTopic = config_get('topic', 'verify_payment') ?: config_get('topic', 'paymentreport');
        $gPhoto = telegram('sendphoto', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $verifyTopic,
            'photo' => $photoid,
            'caption' => $receiptCaption,
            'reply_markup' => $Confirm_pay,
            'parse_mode' => "HTML",
        ]);
        $sentToGroup = is_array($gPhoto) && !empty($gPhoto['ok']);
        $gMsgId = (int) ($gPhoto['result']['message_id'] ?? 0);
        if ($sentToGroup && $gMsgId > 0) {
            try {
                $pdo->prepare("UPDATE payment_report SET group_message_id = ? WHERE id_order = ?")
                    ->execute([$gMsgId, $PaymentReport['id_order']]);
            } catch (Throwable $e) {
            }
        }
    }
    if (!$sentToGroup) {
        foreach ($admin_ids as $id_admin) {
            $adminrulecheck = select("admin", "*", "id_admin", $id_admin, "select");
            if ($adminrulecheck['rule'] == "support")
                continue;
            telegram('sendphoto', [
                'chat_id' => $id_admin,
                'photo' => $photoid,
                'caption' => $receiptCaption,
                'reply_markup' => $Confirm_pay,
                'parse_mode' => "HTML",
            ]);
        }
    }
    update("payment_report", "payment_Status", "waiting", "id_order", $PaymentReport['id_order']);
    $dateacc = date('Y/m/d H:i:s');
    update("payment_report", "at_updated", $dateacc, "id_order", $PaymentReport['id_order']);
} elseif ($datain == "Discount") {
    $bakinfos = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['Discount']['getcode'], $bakinfos);
    step('get_code_user', $from_id);
} elseif ($user['step'] == "get_code_user") {
    if (!rowExists("discount", "code", $text)) {
        sendmessage($from_id, $textbotlang['users']['Discount']['notcode'], null, 'HTML');
        return;
    }
    $checklimit = select("discount", "*", "code", $text, "select");
    if ($checklimit['limitused'] >= $checklimit['limituse']) {
        sendmessage($from_id, $textbotlang['users']['Discount']['errorLimitDiscount'], $backuser, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM giftcodeconsumed WHERE id_user = :from_id AND code = :code");
    $stmt->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $stmt->bindParam(':code', $text, PDO::PARAM_STR);
    $stmt->execute();
    $Checkcodesql = $stmt->rowCount();
    if ($Checkcodesql != 0) {
        sendmessage($from_id, $textbotlang['users']['Discount']['giftcodeonce'], $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM discount WHERE code = :code LIMIT 1");
    $stmt->bindParam(':code', $text);
    $stmt->execute();
    $get_codesql = $stmt->fetch(PDO::FETCH_ASSOC);
    $claim = $pdo->prepare("UPDATE discount SET limitused = COALESCE(CAST(limitused AS UNSIGNED), 0) + 1 WHERE code = ? AND COALESCE(CAST(limitused AS UNSIGNED), 0) < CAST(limituse AS UNSIGNED)");
    $claim->execute([$text]);
    clearSelectCache('discount');
    if ($claim->rowCount() == 0) {
        sendmessage($from_id, $textbotlang['users']['Discount']['errorLimitDiscount'], $backuser, 'HTML');
        return;
    }
    addBalance($from_id, $get_codesql['price']);
    step('home', $from_id);
    $text_balance_code = sprintf($textbotlang['users']['Discount']['giftcodesuccess'], $get_codesql['price']);
    sendmessage($from_id, $text_balance_code, $keyboard, 'HTML');
    $stmt = $pdo->prepare("INSERT INTO giftcodeconsumed (id_user, code) VALUES (:id_user, :code)");
    $stmt->execute([
        ':id_user' => $from_id,
        ':code' => $text,
    ]);
    $text_report = sprintf($textbotlang['users']['Discount']['giftcodeused'], $username, $from_id, $text);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
} elseif ($text == $textbotlang['textbot']['tariffList'] || $datain == "Tariff_list") {
    sendmessage($from_id, $textbotlang['textbot']['tariffListDesc'], null, 'HTML');
} elseif ($datain == "colselist") {
    deletemessage($from_id, $message_id);
    sendmessage($from_id, $textbotlang['users']['back'], $keyboard, 'HTML');
} elseif ($text == $textbotlang['textbot']['affiliates'] || $datain == "affiliatesbtn") {
    if (!check_active_btn($setting['keyboardmain'], "text_affiliates")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    $affiliates = select("affiliates", "*", null, null, "select");
    $textaffiliates = "{$affiliates['description']}\n\n🔗 https://t.me/$usernamebot?start=$from_id";
    if (strlen($affiliates['id_media']) >= 5) {
        telegram('sendphoto', [
            'chat_id' => $from_id,
            'photo' => $affiliates['id_media'],
            'caption' => $textaffiliates,
            'parse_mode' => "HTML",
        ]);
    }
    $affiliatescommission = select("affiliates", "*", null, null, "select");
    $sqlPanel = sprintf("SELECT COUNT(*) AS orders, SUM(price_product) AS total_price\n                 FROM invoice \n                 WHERE Status IN ('active', 'end_of_time', 'sendedwarn', 'send_on_hold') \n                 AND refral = '%s'\n                 AND name_product != '{$textbotlang['common']['labels']['testServiceName']}'", $from_id);
    $stmt = $pdo->prepare($sqlPanel);
    $stmt->execute();
    $inforefral = $stmt->fetch(PDO::FETCH_ASSOC);
    $fixedComm = max(0, (int) ($setting['affiliate_commission_fixed'] ?? 0));
    if ($fixedComm > 0) {
        $inforefral['total_price'] = ((int) ($inforefral['orders'] ?? 0)) * $fixedComm;
    } else {
        $inforefral['total_price'] = ($inforefral['total_price'] * $setting['affiliatespercentage']) / 100;
    }
    $keyboard_share = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['receiveMembershipGift'], 'callback_data' => "get_gift_start"],
                ['text' => $textbotlang['keyboard']['shareLink'], 'url' => "https://t.me/share/url?url=https://t.me/$usernamebot?start=$from_id"],
            ],
            [
                ['text' => $textbotlang['users']['backbtn'], 'callback_data' => "backuser"],
            ],
        ]
    ]);
    $text_start = "";
    $text_porsant = "";
    $Percent_porsant = $setting['affiliatespercentage'];
    $sum_order = number_format($inforefral['total_price'], 0);
    if ($affiliatescommission['Discount'] == "onDiscountaffiliates" && intval($affiliatescommission['price_Discount']) > 0) {
        $text_start = sprintf($textbotlang['users']['affiliates']['membershipGiftInfo'], number_format(intval($affiliatescommission['price_Discount'])));
    }
    if ($affiliatescommission['status_commission'] == "oncommission") {
        if ($fixedComm > 0) {
            $text_porsant = "<b>💸 پورسانت دعوت:</b>\nبا اولین خرید هر دوستی که با لینک شما عضو شود، مبلغ <b>" . number_format($fixedComm) . " تومان</b> به‌صورت خودکار به کیف پول شما واریز می‌شود.\n";
        } else {
            $text_porsant = sprintf($textbotlang['users']['affiliates']['purchaseCommissionInfo'], $Percent_porsant);
        }
    }
    $textaffiliates = sprintf($textbotlang['users']['affiliates']['welcomeGiftInfo'], $text_start, $text_porsant, $user['affiliatescount'], $inforefral['orders'], $sum_order);

    sendmessage($from_id, $textaffiliates, $keyboard_share, 'HTML');
} elseif ($datain == "get_gift_start") {
    $gift_status = select("affiliates", "*", null, null, "select");
    if ($gift_status['Discount'] == "offDiscountaffiliates") {
        sendmessage($from_id, $textbotlang['users']['sectionDisabled'], $keyboard, 'HTML');
        return;
    }
    if (!rowExists("user", "id", $user['affiliates'])) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['notReferral'], $keyboard, 'HTML');
        return;
    }
    $reagent = select("reagent_report", "*", "user_id", $from_id, "select");
    if (!$reagent) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['notReferral'], $keyboard, 'HTML');
        return;
    }
    $claimGift = $pdo->prepare("UPDATE reagent_report SET get_gift = 1 WHERE user_id = ? AND get_gift = 0");
    $claimGift->execute([$from_id]);
    if ($claimGift->rowCount() !== 1) {
        sendmessage($from_id, $textbotlang['users']['affiliates']['membershipGiftClaimed'], $keyboard, 'HTML');
        return;
    }
    $reagent['get_gift'] = true;
    $price_gift_Start = select("affiliates", "*", null, null, "select");
    $price_gift_Start = intval($price_gift_Start['price_Discount']) / 2;
    $useraffiliates = select("user", "*", 'id', $reagent['reagent'], "select");
    $Balance_add_regent = $useraffiliates['Balance'] + $price_gift_Start;
    addBalance($reagent['reagent'], $price_gift_Start);
    $Balance_add_user = $user['Balance'] + $price_gift_Start;
    addBalance($from_id, $price_gift_Start);
    $addbalancediscount = number_format($price_gift_Start, 0);
    sendmessage($reagent['reagent'], $textbotlang['users']['affiliates']['joinedGift'], null, 'html');
    sendmessage($from_id, $textbotlang['users']['affiliates']['joinGiftActivated'], null, 'html');
    $report_join_gift = sprintf($textbotlang['Admin']['reportgroup']['membershipGiftPaid'], $from_id, $username, $reagent['reagent'], $user['Balance'], $Balance_add_user, $useraffiliates['Balance'], $Balance_add_regent);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $porsantreport,
            'text' => $report_join_gift,
            'parse_mode' => "HTML"
        ]);
    }
} elseif ($datain == "Extra_volumes") {
    $userdata = json_decode((string) $user['Processing_value'], true);
    if (empty($userdata['username']) || empty($userdata['code_panel'])) {
        return;
    }
    $locations = select("marzban_panel", "*", "code_panel", $userdata['code_panel'], "select");
    if ($locations == false) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $eextraprice = json_decode($locations['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    $textextra = sprintf($textbotlang['users']['extraVolume']['enterextravolume'], $extrapricevalue);
    sendmessage($from_id, $textextra, $backuser, 'HTML');
    step('getvolumeextras', $from_id);
} elseif ($user['step'] == "getvolumeextras" && empty($datain) && $text !== '') {
    if (!ctype_digit($text)) {
        sendmessage($from_id, $textbotlang['common']['invalidVolume'], $backuser, 'HTML');
        return;
    }
    if ($text < 1) {
        sendmessage($from_id, $textbotlang['users']['extraVolume']['invalidprice'], $backuser, 'HTML');
        return;
    }
    $userdata = json_decode((string) $user['Processing_value'], true);
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $userdata['code_panel'] ?? '', "select");
    if ($marzban_list_get == false) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    $priceextra = $extrapricevalue * $text;
    savedata("save", "volume", $text);
    $keyboardsetting = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extraVolume']['extracheck'], 'callback_data' => 'confirmaextras'],
            ]
        ]
    ]);
    $priceextra = number_format($priceextra, 0);
    $extrapricevalues = number_format($extrapricevalue, 0);
    $textextra = sprintf($textbotlang['users']['extraVolume']['extravolumeinvoice'], $extrapricevalues, $priceextra, $text);
    sendmessage($from_id, $textextra, $keyboardsetting, 'HTML');
    step('home', $from_id);
} elseif ($datain == "confirmaextras") {
    $userdata = json_decode((string) $user['Processing_value'], true);
    if (empty($userdata['username']) || empty($userdata['volume'])) {
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "code_panel", $userdata['code_panel'] ?? '', "select");
    if ($marzban_list_get == false) {
        sendmessage($from_id, $textbotlang['users']['status']['error'], null, 'html');
        return;
    }
    $eextraprice = json_decode($marzban_list_get['priceextravolume'], true);
    $extrapricevalue = $eextraprice[$user['agent']];
    if (intval($extrapricevalue) <= 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['purchaseError'], null, 'HTML');
        return;
    }
    $volume = $extrapricevalue * $userdata['volume'];
    $usernamepanel = $userdata['username'];
    $location = $marzban_list_get['name_panel'];
    if ($user['Balance'] < $volume && $user['agent'] != "n2") {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            if (intval($user['pricediscount']) != 0) {
                $result = ($volume * $user['pricediscount']) / 100;
                $volume = $volume - $result;
                sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
            }
            $Balance_prim = $volume - $user['Balance'];
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['sell']['noCredit'], $step_payment, 'HTML');
            step('get_step_payment', $from_id);
            return;
        }
    }
    deletemessage($from_id, $message_id);
    $volumepricelast = $volume;
    if (intval($user['pricediscount']) != 0) {
        $result = ($volume * $user['pricediscount']) / 100;
        $volumepricelast = $volume - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    savedata("save", "volume", 0);
    if (!deductBalance($user, $volumepricelast)) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    $DataUserOut = $ManagePanel->DataUser($location, $usernamepanel);
    $data_limit = $DataUserOut['data_limit'] + (intval($volume) / intval($extrapricevalue) * pow(1024, 3));
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price) VALUES (:id_user, :username, :value, :type, :time, :price)");
    $value = $data_limit;
    $dateacc = date('Y/m/d H:i:s');
    $type = "extra_not_user";
    $stmt->execute([
        ':id_user' => $from_id,
        ':username' => $usernamepanel,
        ':value' => $value,
        ':type' => $type,
        ':time' => $dateacc,
        ':price' => $volumepricelast,
    ]);
    $data_limit_new = (intval($volume) / intval($extrapricevalue));
    $extra_volume = $ManagePanel->extra_volume($usernamepanel, $marzban_list_get['code_panel'], $data_limit_new);
    if ($extra_volume['status'] == false) {
        addBalance($from_id, $volumepricelast);
        $extra_volume['msg'] = json_encode($extra_volume['msg']);
        $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraVolume2'], $location, $usernamepanel, $extra_volume['msg']);
        sendmessage($from_id, $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $textreports,
                'parse_mode' => "HTML"
            ]);
        }
        return;
    }
    $back = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'backuser'],
            ]
        ]
    ]);
    sendmessage($from_id, $textbotlang['users']['extend']['thanks'], $back, 'HTML');
    $volumes = $volume / $extrapricevalue;
    $volumes = number_format($volumes, 0);
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['volumePurchase'], $from_id, $volumes, $volumepricelast, $user['Balance'], $usernamepanel);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
} elseif ($datain == "searchservice") {
    sendmessage($from_id, $textbotlang['users']['search']['usernamgeget'], $backuser, 'HTML');
    step('getuseragnetservice', $from_id);
} elseif ($datain == "Responseuser") {
    step('getmessageAsuser', $from_id);
    sendmessage($from_id, $textbotlang['Admin']['manageUser']['getTextResponse'], $backuser, 'HTML');
} elseif ($user['step'] == "getmessageAsuser") {
    sendmessage($from_id, $textbotlang['users']['support']['sendmessageadmin'], $keyboard, 'HTML');
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Response_' . $from_id, 'style' => 'success'],
                ['text' => '👤 اطلاعات کاربر', 'callback_data' => 'manageuser_' . $from_id, 'style' => 'primary'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    foreach ($admin_ids as $id_admin) {
        $adminrulecheck = select("admin", "*", "id_admin", $id_admin, "select");
        if ($adminrulecheck['rule'] == "Seller")
            continue;
        if ($text) {
            $textsendadmin = sprintf($textbotlang['Admin']['messageBulk']['userMessage'], $from_id, $username, $caption . $text);
            sendmessage($id_admin, $textsendadmin, $Response, 'HTML');
        }
        if ($photo) {
            $textsendadmin = sprintf($textbotlang['Admin']['messageBulk']['userResponse'], $from_id, $username, $caption);
            telegram('sendphoto', [
                'chat_id' => $id_admin,
                'photo' => $photoid,
                'reply_markup' => $Response,
                'caption' => $textsendadmin,
                'parse_mode' => "HTML",
            ]);
        }
    }
    step('home', $from_id);
} elseif (($text == $textbotlang['textbot']['agentPanel'] || $datain == "agentpanel") && $user['agent'] != "f") {
    if ($setting['inlinebtnmain'] == "oninline") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['agent']['welcome'], $keyboardagent, 'HTML');
    } else {
        sendmessage($from_id, $textbotlang['users']['agent']['welcome'], $keyboardagent, 'HTML');
    }
} elseif ($text == $textbotlang['users']['agent']['customnameusername'] || $datain == "selectname") {
    sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
    step('selectusernamecustom', $from_id);
} elseif ($user['step'] == "selectusernamecustom") {
    if (!preg_match('~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i', $text)) {
        sendmessage($from_id, $textbotlang['users']['invalidusername'], $backuser, 'HTML');
        return;
    }
    sendmessage($from_id, $textbotlang['users']['agent']['usernameSaved'], $keyboardagent, 'html');
    update("user", "namecustom", $text, "id", $from_id);
    step("home", $from_id);
} elseif ($text == $textbotlang['textbot']['requestAgent'] || $datain == "requestagent") {
    if (!check_active_btn($setting['keyboardmain'], "text_requestagent")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    if ($user['Balance'] < $setting['agentreqprice']) {
        $priceagent = number_format($setting['agentreqprice']);
        sendmessage($from_id, sprintf($textbotlang['users']['agent']['insufficientbalanceagent'], $priceagent), $backuser, 'HTML');
        return;
    }
    $countagentrequest = select("requestagent", "*", "id", $from_id, "count");
    if ($countagentrequest != 0) {
        sendmessage($from_id, $textbotlang['users']['agent']['requestreport'], null, 'html');
        return;
    }
    if ($user['agent'] != "f") {
        sendmessage($from_id, $textbotlang['users']['agent']['isagent'], null, 'html');
        return;
    }
    if ($datain == "requestagent") {
        Editmessagetext($from_id, $message_id, $textbotlang['textbot']['agentRequestDesc'], $backuser);
    } else {
        sendmessage($from_id, $textbotlang['textbot']['agentRequestDesc'], $backuser, 'html');
    }
    step("getagentrequest", $from_id);
} elseif ($user['step'] == "getagentrequest" && $text) {
    if (!deductBalance($user, intval($setting['agentreqprice']))) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], $keyboard, 'HTML');
        step("home", $from_id);
        return;
    }
    sendmessage($from_id, $textbotlang['users']['agent']['endrequest'], $keyboard, 'html');
    step("home", $from_id);
    $stmt = $pdo->prepare("INSERT INTO requestagent (id, username, time, Description, status, type, price) VALUES (:id, :username, :time, :description, :status, :type, :price)");
    $status = "waiting";
    $type = "None";
    $current_time = time();
    $description = $text;
    $requestAgentInserted = false;
    try {
        $stmt->execute([
            ':id' => $from_id,
            ':username' => $username,
            ':time' => $current_time,
            ':description' => $description,
            ':status' => $status,
            ':type' => $type,
            ':price' => intval($setting['agentreqprice']),
        ]);
        $requestAgentInserted = true;
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Incorrect string value') !== false) {
            $tableConverted = ensureTableUtf8mb4('requestagent');
            if ($tableConverted) {
                try {
                    $stmt->execute([
                        ':id' => $from_id,
                        ':username' => $username,
                        ':time' => $current_time,
                        ':description' => $description,
                        ':status' => $status,
                        ':type' => $type,
                        ':price' => intval($setting['agentreqprice']),
                    ]);
                    $requestAgentInserted = true;
                } catch (PDOException $retryException) {
                    error_log('Retry after charset conversion failed: ' . $retryException->getMessage());
                }
            }

            if (!$requestAgentInserted) {
                $sanitisedDescription = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $description);
                if ($sanitisedDescription !== $description) {
                    $stmt->execute([
                        ':id' => $from_id,
                        ':username' => $username,
                        ':time' => $current_time,
                        ':description' => $sanitisedDescription,
                        ':status' => $status,
                        ':type' => $type,
                    ]);
                    $requestAgentInserted = true;
                } else {
                    throw $e;
                }
            }
        } else {
            throw $e;
        }
    }

    if (!$requestAgentInserted) {
        throw new RuntimeException('Failed to persist agent request description.');
    }
    $textrequestagent = sprintf($textbotlang['users']['agent']['agentRequest'], $from_id, $username, $first_name, $text);
    $keyboardmanage = json_encode([
        'inline_keyboard' => [
            [['text' => $textbotlang['users']['agent']['acceptrequest'], 'callback_data' => "addagentrequest_" . $from_id, 'style' => 'success'], ['text' => $textbotlang['users']['agent']['rejectrequest'], 'callback_data' => "rejectrequesta_" . $from_id, 'style' => 'danger']],
            [
                ['text' => $textbotlang['users']['SendMessage'], 'callback_data' => 'Response_' . $from_id, 'style' => 'success'],
                ['text' => '👤 اطلاعات کاربر', 'callback_data' => 'manageuser_' . $from_id, 'style' => 'primary'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    foreach ($admin_ids as $admin) {
        sendmessage($admin, $textrequestagent, $keyboardmanage, 'HTML');
    }
} elseif ($text == "/privacy") {
    sendmessage($from_id, $textbotlang['textbot']['rules'], null, 'HTML');
} elseif ($text == $textbotlang['textbot']['wheelLuck'] || $datain == "wheel_luck" || $text == "/gift") {
    if (!check_active_btn($setting['keyboardmain'], "text_wheel_luck")) {
        sendmessage($from_id, $textbotlang['users']['buttonDisabled'], null, 'HTML');
        return;
    }
    if ($setting['wheelagent'] == "0" and $user['agent'] != "f") {
        sendmessage($from_id, $textbotlang['users']['buttonDisabledForYou'], null, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND status != 'Unpaid'");
    $stmt->bindParam(':id_user', $from_id);
    $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
    $stmt->execute();
    $countinvoice = $stmt->rowCount();
    if (intval($setting['statusfirstwheel']) == 1 and $countinvoice != 0) {
        sendmessage($from_id, $textbotlang['users']['sell']['noPurchaseUsersOnly'], null, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM wheel_list  WHERE id_user = :from_id ORDER BY time DESC LIMIT 1");
    $stmt->bindParam(':from_id', $from_id);
    $stmt->execute();
    $USER = $stmt->fetch(PDO::FETCH_ASSOC);
    $timelast = isset($USER['time']) ? strtotime($USER['time']) : false;
    if ($USER && $timelast !== false && (time() - $timelast) <= 86400) {
        sendmessage($from_id, $textbotlang['users']['wheelLuck']['alreadyParticipated'], null, 'HTML');
        return;
    }
    if (intval($setting['Dice']) == 1) {
        $diceResponse = telegram('sendDice', [
            'chat_id' => $from_id,
            'emoji' => "🎲",
        ]);
        sleep((int) 4.5);
    } else {
        $diceResponse = telegram('sendDice', [
            'chat_id' => $from_id,
            'emoji' => "🎰",
        ]);
        sleep(2);
    }
    if (!is_array($diceResponse) || empty($diceResponse['ok']) || !isset($diceResponse['result']['dice']['value'])) {
        $errorContext = is_array($diceResponse) ? json_encode($diceResponse) : (is_string($diceResponse) ? $diceResponse : 'empty response');
        error_log('Failed to receive dice value for wheel_luck: ' . $errorContext);
        sendmessage($from_id, $textbotlang['users']['wheelLuck']['error'] ?? $textbotlang['users']['wheelLuck']['resultError'], null, 'HTML');
        return;
    }
    $diceValue = (int) $diceResponse['result']['dice']['value'];
    $dateacc = date('Y/m/d H:i:s');
    $stmt = $pdo->prepare("SELECT * FROM wheel_list  WHERE id_user = :from_id ORDER BY time DESC LIMIT 1");
    $stmt->bindParam(':from_id', $from_id);
    $stmt->execute();
    $USER = $stmt->fetch(PDO::FETCH_ASSOC);
    $timelast = isset($USER['time']) ? strtotime($USER['time']) : false;
    if ($USER && $timelast !== false && (time() - $timelast) <= 86400) {
        sendmessage($from_id, $textbotlang['users']['wheelLuck']['alreadyParticipated'], null, 'HTML');
        return;
    }
    $status = false;
    if (intval($setting['Dice']) == 1) {
        if ($diceValue === 6) {
            $status = true;
        }
    } else {
        if (in_array($diceValue, [1, 43, 64, 22], true)) {
            $status = true;
        }
    }
    if ($status) {
        addBalance($from_id, intval($setting['wheelـluck_price']));
        $price = number_format($setting['wheelـluck_price']);
        sendmessage($from_id, sprintf($textbotlang['users']['wheelLuck']['winnerCongratulations'], $price), null, 'HTML');
        $pricelast = $setting['wheelـluck_price'];
        if (strlen($setting['Channel_Report']) > 0) {
            $rwTopicWheel = config_get('topic', 'rewardreport') ?: $otherreport;
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $rwTopicWheel,
                'text' => sprintf($textbotlang['users']['wheelLuck']['wheelWinner'], $username, $from_id),
                'parse_mode' => "HTML"
            ]);
        }
    } else {
        sendmessage($from_id, $textbotlang['users']['wheelLuck']['notWinner'], null, 'HTML');
        $pricelast = 0;
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO wheel_list (id_user,first_name,wheel_code,time,price) VALUES (:id_user,:first_name,:wheel_code,:time,:price)");
    $stmt->bindParam(':id_user', $from_id);
    $stmt->bindParam(':first_name', $first_name);
    $stmt->bindParam(':wheel_code', $diceValue);
    $stmt->bindParam(':time', $dateacc);
    $stmt->bindParam(':price', $pricelast);
    $stmt->execute();
} elseif ($text == "/tron") {
    $rates = rate_arze(['TRX']);
    if ($rates === null) {
        sendmessage($from_id, $textbotlang['users']['priceArze']['fetchError'], null, 'HTML');
        return;
    }
    $price = $rates['TRX'];
    sendmessage($from_id, sprintf($textbotlang['users']['priceArze']['tronPrice'], $price), null, 'HTML');
} elseif ($text == "/usd") {
    $rates = rate_arze(['USD']);
    if ($rates === null) {
        sendmessage($from_id, $textbotlang['users']['priceArze']['fetchError'], null, 'HTML');
        return;
    }
    $price = $rates['USD'];
    sendmessage($from_id, sprintf($textbotlang['users']['priceArze']['tetherPrice'], $price), null, 'HTML');
} elseif ($text == $textbotlang['textbot']['extend'] or $datain == "extendbtn") {
    if (!in_array($from_id, $admin_ids) && !bot_renew_enabled($setting)) {
        sendmessage($from_id, bot_t('renew_paused', $user['lang'] ?? 'fa'), $keyboard, 'HTML');
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :id_user AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold')");
    $stmt->bindParam(':id_user', $from_id);
    $stmt->execute();
    $invoices = $stmt->rowCount();
    if ($invoices == 0) {
        sendmessage($from_id, $textbotlang['users']['extend']['emptyServiceforExtend'], null, 'html');
        return;
    }
    $pages = 1;
    update("user", "pagenumber", $pages, "id", $from_id);
    $page = 1;
    $items_per_page = 20;
    $start_index = ($page - 1) * $items_per_page;
    $result = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold') ORDER BY time_sell DESC LIMIT :start_index, :items_per_page");
    $result->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $result->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $result->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $result->execute();
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    if ($statusnote) {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $data = "";
            if ($row != null)
                $data = " | {$row['note']}";
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . $data . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    } else {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page_extends'
        ]
    ];
    $backuser = [
        [
            'text' => $textbotlang['users']['backbtn'],
            'callback_data' => 'backuser'
        ]
    ];
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    if ($datain == "backorder") {
        Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectOrderDirect'], $keyboard_json);
    } else {
        sendmessage($from_id, $textbotlang['users']['extend']['selectOrderDirect'], $keyboard_json, 'html');
    }
} elseif ($datain == 'next_page_extends') {
    $numpage = select("invoice", "id_user", "id_user", $from_id, "count");
    $page = $user['pagenumber'];
    $items_per_page = 20;
    $sum = $user['pagenumber'] * $items_per_page;
    if ($sum > $numpage) {
        $next_page = 1;
    } else {
        $next_page = $page + 1;
    }
    $start_index = ($next_page - 1) * $items_per_page;
    $result = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') ORDER BY time_sell DESC LIMIT :start_index, :items_per_page");
    $result->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $result->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $result->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $result->execute();
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    if ($statusnote) {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $data = "";
            if ($row != null)
                $data = " | {$row['note']}";
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . $data . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    } else {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page_extends'
        ],
        [
            'text' => $textbotlang['users']['page']['previous'],
            'callback_data' => 'previous_page_extends'
        ]
    ];
    $backuser = [
        [
            'text' => $textbotlang['users']['backbtn'],
            'callback_data' => 'backuser'
        ]
    ];
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    update("user", "pagenumber", $next_page, "id", $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectOrderDirect'], $keyboard_json);
} elseif ($datain == 'previous_page_extends') {
    $numpage = select("invoice", "id_user", "id_user", $from_id, "count");
    $page = $user['pagenumber'];
    $items_per_page = 20;
    $sum = $user['pagenumber'] * $items_per_page;
    if ($sum > $numpage) {
        $previous_page = 1;
    } else {
        $previous_page = $page - 1;
    }
    if ($previous_page < 1) {
        $previous_page = 1;
    }
    $start_index = ($previous_page - 1) * $items_per_page;
    $result = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :from_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') ORDER BY time_sell DESC LIMIT :start_index, :items_per_page");
    $result->bindParam(':from_id', $from_id, PDO::PARAM_STR);
    $result->bindParam(':start_index', $start_index, PDO::PARAM_INT);
    $result->bindParam(':items_per_page', $items_per_page, PDO::PARAM_INT);
    $result->execute();
    $keyboardlists = [
        'inline_keyboard' => [],
    ];
    if ($statusnote) {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $data = "";
            if ($row != null)
                $data = " | {$row['note']}";
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . $data . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    } else {
        while ($row = ($result)->fetch(PDO::FETCH_ASSOC)) {
            $keyboardlists['inline_keyboard'][] = [
                [
                    'text' => "✨" . $row['username'] . "✨",
                    'callback_data' => "extend_" . $row['id_invoice']
                ],
            ];
        }
    }
    $pagination_buttons = [
        [
            'text' => $textbotlang['users']['page']['next'],
            'callback_data' => 'next_page_extends'
        ],
        [
            'text' => $textbotlang['users']['page']['previous'],
            'callback_data' => 'previous_page_extends'
        ]
    ];
    $backuser = [
        [
            'text' => $textbotlang['users']['backbtn'],
            'callback_data' => 'backuser'
        ]
    ];
    $keyboardlists['inline_keyboard'][] = $pagination_buttons;
    $keyboardlists['inline_keyboard'][] = $backuser;
    $keyboard_json = json_encode($keyboardlists);
    update("user", "pagenumber", $previous_page, "id", $from_id);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectOrderDirect'], $keyboard_json);
} elseif ($datain == "linkappdownlod") {
    $countapp = select("app", "*", null, null, "count");
    if ($countapp == 0) {
        sendmessage($from_id, $textbotlang['users']['app']['appempty'], $json_list_helpـlink, "html");
        return;
    }
    sendmessage($from_id, $textbotlang['users']['app']['selectapp'], $json_list_helpـlink, "html");
} elseif (preg_match('/changenote_(\w+)/', $datain, $dataget)) {
    $id_invoice = $dataget[1];
    $nameloc = select("invoice", "*", "id_invoice", $id_invoice, "select");
    if (!invoiceBelongsToUser($nameloc, $from_id)) {
        return;
    }
    update("user", "Processing_value", $id_invoice, "id", $from_id);
    $backinfoss = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $id_invoice],
            ]
        ]
    ]);
    Editmessagetext($from_id, $message_id, $textbotlang['users']['note']['sendNote'], $backinfoss);
    step("getnotedit", $from_id);
} elseif ($user['step'] == "getnotedit") {
    $invoice = select("invoice", "*", "id_invoice", $user['Processing_value'], "select");
    if (!invoiceBelongsToUser($invoice, $from_id)) {
        return;
    }
    if (strlen($text) > 150) {
        sendmessage($from_id, $textbotlang['users']['note']['errorLongNote'], $keyboard, "html");
        return;
    }
    $text = sanitizeUserName($text);
    $id_invoice = $user['Processing_value'];
    $backinfoss = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "product_" . $id_invoice],
            ]
        ]
    ]);
    update("invoice", "note", $text, "id_invoice", $id_invoice);
    sendmessage($from_id, $textbotlang['users']['note']['changednote'], $backinfoss, "html");
    step("home", $from_id);
    $timejalali = jdate('Y/m/d H:i:s');
    $textreport = sprintf($textbotlang['Admin']['reportgroup']['noteChanged'], $invoice['username'], $invoice['note'], $text, $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => $textreport,
            'parse_mode' => "HTML"
        ]);
    }
} elseif (preg_match('/extends_(\w+)_(.*)/', $datain, $dataget)) {
    $username = $dataget[1];
    $location = select("marzban_panel", "*", "code_panel", $user['Processing_value_four'], "select");
    if ($location == false) {
        sendmessage($from_id, $textbotlang['users']['genericRestart2'], null, 'html');
        return;
    }
    $location = $location['name_panel'];
    update("user", "Processing_value", $location, "id", $from_id);
    $query = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent ORDER BY display_order, id";
    $queryParams = [':loc' => $location, ':agent' => $user['agent']];
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    if (empty($marzban_list_get)) {
        sendmessage($from_id, $textbotlang['users']['status']['infoUnavailable'], null, 'HTML');
        step('home', $from_id);
        return;
    }
    $statuscustomvolume = json_decode($marzban_list_get['customvolume'] ?? '[]', true)[$user['agent']] ?? null;
    if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
        $datakeyboard = "prodcutservicesom_";
    } else {
        $datakeyboard = "prodcutserviceom_";
    }
    if ($statuscustomvolume == "1" && $marzban_list_get['type'] != "Manualsale") {
        $statuscustom = true;
    } else {
        $statuscustom = false;
    }
    Editmessagetext($from_id, $message_id, $textbotlang['users']['extend']['selectservice'], KeyboardProduct($marzban_list_get['name_panel'], $query, $user['pricediscount'], "serviceextendselects-", false, "backuser", $username, "customsellvolume", $queryParams));
} elseif (preg_match('/^serviceextendselects-(.*)-(.*)/', $datain, $dataget)) {
    deletemessage($from_id, $message_id);
    $codeproduct = $dataget[1];
    $username = $dataget[2];
    $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :processing_value OR Location = '/all') AND agent = :agent AND code_product = :code_product AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'");
    $stmt->execute([
        ':processing_value' => $user['Processing_value'],
        ':agent' => $user['agent'],
        ':code_product' => $codeproduct,
    ]);
    $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prodcut == false) {
        sendmessage($from_id, $textbotlang['users']['erroroccurred'], $keyboard, 'html');
        return;
    }
    $keyboardextend = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['users']['extend']['confirm'], 'callback_data' => "confirmserivces-" . $codeproduct . "-" . $username],
            ]
        ]
    ]);
    sendmessage($from_id, sprintf($textbotlang['users']['extend']['renewalinvoice'], $username, $prodcut['name_product'], $prodcut['price_product'], $prodcut['Service_time'], $prodcut['Volume_constraint'], $prodcut['note'], $user['Balance']), $keyboardextend, 'html');
} elseif (preg_match('/^confirmserivces-(.*)-(.*)/', $datain, $dataget)) {
    $codeproduct = $dataget[1];
    $usernamePanelExtends = $dataget[2];
    deletemessage($from_id, $message_id);
    $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :processing_value OR Location = '/all') AND agent = :agent AND code_product = :code_product AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'");
    $stmt->execute([
        ':processing_value' => $user['Processing_value'],
        ':agent' => $user['agent'],
        ':code_product' => $codeproduct,
    ]);
    $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prodcut == false) {
        sendmessage($from_id, $textbotlang['users']['extend']['renewalerror'], $keyboard, 'HTML');
        return;
    }
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $user['Processing_value'], "select");
    $DataUserOut = $ManagePanel->DataUser($marzban_list_get['name_panel'], $usernamePanelExtends);
    if ($DataUserOut['status'] == "Unsuccessful") {
        sendmessage($from_id, $textbotlang['users']['extend']['renewalerror'], $keyboard, 'HTML');
        return;
    }
    if ($marzban_list_get == false) {
        sendmessage($from_id, $textbotlang['users']['extend']['renewalerror'], $keyboard, 'HTML');
        return;
    }
    if ($user['Balance'] < $prodcut['price_product'] && $user['agent'] != "n2") {
        $marzbandirectpay = config_get('shop', "statusdirectpabuy");
        if ($marzbandirectpay == "offdirectbuy") {
            $minbalance = number_format(json_decode(config_get('pay', "minbalance"), true)[$user['agent']]);
            $maxbalance = number_format(json_decode(config_get('pay', "maxbalance"), true)[$user['agent']]);
            $bakinfos = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['status']['backinfo'], 'callback_data' => "account"],
                    ]
                ]
            ]);
            Editmessagetext($from_id, $message_id, sprintf($textbotlang['users']['Balance']['insufficientbalance'], $minbalance, $maxbalance), $bakinfos, 'HTML');
            step('getprice', $from_id);
            return;
        } else {
            if (intval($user['pricediscount']) != 0) {
                $result = ($prodcut['price_product'] * $user['pricediscount']) / 100;
                $prodcut['price_product'] = $prodcut['price_product'] - $result;
                sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
            }
            $Balance_prim = $prodcut['price_product'] - $user['Balance'];
            update("user", "Processing_value", $Balance_prim, "id", $from_id);
            sendmessage($from_id, $textbotlang['users']['sell']['noCredit'], $step_payment, 'HTML');
            step('get_step_payment', $from_id);
            return;
        }
    }
    if (intval($user['pricediscount']) != 0) {
        $result = ($prodcut['price_product'] * $user['pricediscount']) / 100;
        $prodcut['price_product'] = $prodcut['price_product'] - $result;
        sendmessage($from_id, sprintf($textbotlang['users']['Discount']['discountapplied'], $user['pricediscount']), null, 'HTML');
    }
    if (!deductBalance($user, $prodcut['price_product'])) {
        sendmessage($from_id, $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        return;
    }
    $extend = $ManagePanel->extend($marzban_list_get['Methodextend'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $usernamePanelExtends, $prodcut['code_product'], $marzban_list_get['code_panel']);
    if ($extend['status'] == false) {
        addBalance($from_id, $prodcut['price_product']);
        $extend['msg'] = json_encode($extend['msg']);
        $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorRenewService2'], $marzban_list_get['name_panel'], $usernamePanelExtends, $extend['msg']);
        sendmessage($from_id, $textbotlang['users']['extend']['errorSupport'], null, 'HTML');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $errorreport,
                'text' => $textreports,
                'parse_mode' => "HTML"
            ]);
        }
        return;
    }
    $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price,output) VALUES (:id_user, :username, :value, :type, :time, :price,:output)");
    $value = json_encode(array(
        "volumebuy" => $prodcut['Volume_constraint'],
        "Service_time" => $prodcut['Service_time'],
        "oldvolume" => $DataUserOut['data_limit'],
        "oldtime" => $DataUserOut['expire'],
        'code_product' => $prodcut['code_product'],
    ));
    $dateacc = date('Y/m/d H:i:s');
    $type = "extends_not_user";
    $stmt->execute([
        ':id_user' => $from_id,
        ':username' => $usernamePanelExtends,
        ':value' => $value,
        ':type' => $type,
        ':time' => $dateacc,
        ':price' => $prodcut['price_product'],
        ':output' => json_encode($extend)
    ]);
    $prodcut['price_product'] = number_format($prodcut['price_product']);
    $balanceformatsell = number_format(select("user", "Balance", "id", $from_id, "select")['Balance'], 0);
    $textextend = sprintf($textbotlang['users']['extend']['success2'], $usernamePanelExtends, $prodcut['name_product'], $prodcut['price_product']);
    sendmessage($from_id, $textextend, $keyboard, 'HTML');
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewalDetails'], $from_id, $username, $usernamePanelExtends, $first_name, $marzban_list_get['name_panel'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $prodcut['price_product'], $balanceformatsell, $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherservice,
            'text' => $text_report,
            'parse_mode' => "HTML"
        ]);
    }
} elseif ($datain == "change_language" || $datain == "ّchange_language" || $text === "/lang" || $text === "/language") {
    $keyboard_language = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '🇮🇷 فارسی', 'callback_data' => "setlang:fa", 'style' => 'success'],
                ['text' => '🇬🇧 English', 'callback_data' => "setlang:en", 'style' => 'success'],
            ],
            [
                ['text' => '🇸🇦 العربية', 'callback_data' => "setlang:ar", 'style' => 'primary'],
                ['text' => '🇷🇺 Русский', 'callback_data' => "setlang:ru", 'style' => 'primary'],
            ],
            [
                ['text' => '🇨🇳 中文', 'callback_data' => "setlang:zh", 'style' => 'primary'],
            ],
            [
                ['text' => $textbotlang['users']['backbtn'], 'callback_data' => "backuser", 'style' => 'danger'],
            ],
        ]
    ], JSON_UNESCAPED_UNICODE);
    $text_change_lang = $textbotlang['language']['selectPrompt'] ?? bot_t('lang_pick_welcome', $user['lang'] ?? 'fa');
    if ($datain === "change_language" || $datain === "ّchange_language") {
        Editmessagetext($from_id, $message_id, $text_change_lang, $keyboard_language);
    } else {
        sendmessage($from_id, $text_change_lang, $keyboard_language, 'HTML');
    }
} elseif ($text != "" && $Chat_type == "private" && !in_array($from_id, $admin_ids)) {
    sendmessage($from_id, $textbotlang['users']['invalidCommand'], $keyboard, 'HTML');
}
if (in_array($from_id, $admin_ids))
    require_once 'admin.php';

$pdo = null;
