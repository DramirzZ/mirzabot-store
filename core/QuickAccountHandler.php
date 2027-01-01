<?php
declare(strict_types=1);

/**
 * Admin Quick Account (/quickaccount) for administrator & Seller roles.
 * 4-way user search -> Panel -> Plan (regular/hidden/custom) -> Billing Mode
 * (admin_quick_free | wallet_deduct | manual_paid) -> Panel API + Rollback + User Link/QR.
 */

function quick_account_allowed_role(string $role): bool
{
    return in_array(strtolower(trim($role)), ['administrator', 'seller'], true);
}

function quick_account_handle(
    PDO $pdo,
    array $adminRule,
    array $user,
    string $fromId,
    string $text,
    string $datain,
    $messageId,
    $keyboardadmin,
    $backadmin
): bool {
    $role = (string) ($adminRule['rule'] ?? '');
    if (!quick_account_allowed_role($role)) {
        return false;
    }

    global $setting, $textbotlang, $ManagePanel;
    $step = (string) ($user['step'] ?? 'home');
    $triggerLabels = ['/quickaccount', '⚡ ساخت اکانت فوری', '⚡ Quick Account'];

    // Entry trigger
    if (in_array(trim($text), $triggerLabels, true) || $datain === 'qa_start') {
        update('user', 'Processing_value', '{}', 'id', $fromId);
        step('qa_search_user', $fromId);
        $msg = "⚡ <b>ساخت اکانت فوری (Quick Account)</b>\n\n"
            . "کاربر مقصد را با یکی از ۴ روش زیر جستجو کنید:\n"
            . "• آیدی عددی تلگرام (مثلاً <code>123456789</code>)\n"
            . "• یوزرنیم تلگرام (مثلاً <code>@username</code>)\n"
            . "• نام کاربری یکی از سرویس‌های قبلی\n"
            . "• نام سفارشی (<code>namecustom</code>)";
        sendmessage($fromId, $msg, $backadmin, 'HTML');
        return true;
    }

    // Step 1: 4-way smart search
    if ($step === 'qa_search_user' && $datain === '' && $text !== '') {
        $q = trim($text);
        $qClean = ltrim($q, '@');
        $like = '%' . $qClean . '%';
        $matches = [];
        try {
            $st = $pdo->prepare("
                SELECT u.id, u.username, u.Balance, u.namecustom, u.lang
                FROM user u
                WHERE u.id = :exact
                   OR LOWER(u.username) = LOWER(:exactU)
                   OR u.username LIKE :like1
                   OR u.namecustom LIKE :like2
                   OR EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.username LIKE :like3)
                LIMIT 8
            ");
            $st->execute([
                ':exact'  => $qClean,
                ':exactU' => $qClean,
                ':like1'  => $like,
                ':like2'  => $like,
                ':like3'  => $like,
            ]);
            $matches = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('quick_account search error: ' . $e->getMessage());
        }

        if (empty($matches)) {
            sendmessage($fromId, "❌ کاربری با مشخصات «" . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . "» پیدا نشد. دوباره ارسال کنید یا بازگشت بزنید.", $backadmin, 'HTML');
            return true;
        }

        $kbRows = [];
        foreach ($matches as $m) {
            $uLbl = (string) $m['id'];
            if (!empty($m['username']) && $m['username'] !== 'none') {
                $uLbl .= ' (@' . $m['username'] . ')';
            }
            $uLbl .= ' · 💰 ' . number_format((int) ($m['Balance'] ?? 0));
            $kbRows[] = [['text' => $uLbl, 'callback_data' => 'qa_user_' . $m['id'], 'style' => 'primary']];
        }
        $kbRows[] = [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']];
        sendmessage($fromId, "👤 کاربر مقصد را انتخاب کنید (" . count($matches) . " نتیجه):", json_encode(['inline_keyboard' => $kbRows], JSON_UNESCAPED_UNICODE), 'HTML');
        return true;
    }

    if ($datain === 'qa_cancel') {
        step('home', $fromId);
        update('user', 'Processing_value', '0', 'id', $fromId);
        Editmessagetext($fromId, $messageId, '❌ عملیات ساخت اکانت فوری لغو شد.', null);
        return true;
    }

    // Step 2: Pick panel
    if (preg_match('/^qa_user_(\d+)$/', $datain, $m)) {
        $targetId = $m[1];
        $targetUser = select('user', '*', 'id', $targetId, 'select');
        if (!$targetUser) {
            Editmessagetext($fromId, $messageId, '❌ کاربر یافت نشد.', null);
            return true;
        }
        $state = ['target_id' => $targetId];
        update('user', 'Processing_value', json_encode($state), 'id', $fromId);
        step('qa_pick_panel', $fromId);

        $panels = $pdo->query("SELECT id, name_panel, type, status FROM marzban_panel WHERE type != 'Manualsale' ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($panels as $pl) {
            $badge = ($pl['status'] === 'active') ? '🟢' : '⚪';
            $rows[] = [['text' => "{$badge} {$pl['name_panel']} ({$pl['type']})", 'callback_data' => 'qa_panel_' . (int) $pl['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']];
        Editmessagetext(
            $fromId,
            $messageId,
            "👤 کاربر: <code>{$targetId}</code> (@" . htmlspecialchars((string) ($targetUser['username'] ?? '-'), ENT_QUOTES, 'UTF-8') . ")\n💰 موجودی کیف‌پول: <b>" . number_format((int) ($targetUser['Balance'] ?? 0)) . "</b> تومان\n\n🖥 پنل مقصد را انتخاب کنید:",
            json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)
        );
        return true;
    }

    // Step 3: Pick product (including hidden/disabled) OR custom
    if (preg_match('/^qa_panel_(\d+)$/', $datain, $m)) {
        $panelId = (int) $m[1];
        $panel = select('marzban_panel', '*', 'id', $panelId, 'select');
        if (!$panel) {
            Editmessagetext($fromId, $messageId, '❌ پنل یافت نشد.', null);
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id'])) {
            return true;
        }
        $state['panel_id'] = $panelId;
        $state['panel_name'] = (string) $panel['name_panel'];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_plan', $fromId);

        $st = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time, status_product FROM product WHERE Location = ? OR Location = '/all' ORDER BY display_order, id LIMIT 25");
        $st->execute([$panel['name_panel']]);
        $prods = $st->fetchAll(PDO::FETCH_ASSOC);

        $rows = [
            [['text' => '🎛 پلن دلخواه (حجم | روز | قیمت)', 'callback_data' => 'qa_custom_plan', 'style' => 'success']],
        ];
        foreach ($prods as $pr) {
            $dis = (($pr['status_product'] ?? '') === 'disable') ? '🔒 ' : '';
            $lbl = $dis . mb_substr((string) $pr['name_product'], 0, 28) . ' · ' . number_format((int) $pr['price_product']);
            $rows[] = [['text' => $lbl, 'callback_data' => 'qa_plan_' . (int) $pr['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']];
        Editmessagetext(
            $fromId,
            $messageId,
            "🖥 پنل: <b>" . htmlspecialchars((string) $panel['name_panel'], ENT_QUOTES, 'UTF-8') . "</b>\n📦 پلن مورد نظر (عادی، مخفی یا دلخواه) را انتخاب کنید:",
            json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)
        );
        return true;
    }

    // Step 3b: Custom plan prompt
    if ($datain === 'qa_custom_plan') {
        step('qa_custom_input', $fromId);
        Editmessagetext(
            $fromId,
            $messageId,
            "🎛 مشخصات پلن دلخواه را با فرمت زیر ارسال کنید:\n<code>حجم_گیگ | مدت_روز | قیمت_تومان</code>\n\nمثال: <code>50 | 30 | 120000</code>\n(برای حجم نامحدود عدد <code>0</code> بگذارید)",
            null
        );
        return true;
    }

    if ($step === 'qa_custom_input' && $datain === '' && $text !== '') {
        $norm = strtr(trim($text), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        $parts = array_map('trim', explode('|', $norm));
        if (count($parts) < 3 || !is_numeric($parts[0]) || !is_numeric($parts[1]) || !is_numeric($parts[2])) {
            sendmessage($fromId, '❌ فرمت نامعتبر است. مثال صحیح: <code>50 | 30 | 120000</code>', $backadmin, 'HTML');
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name'])) {
            step('home', $fromId);
            return true;
        }
        $vol = max(0, (float) $parts[0]);
        $days = max(0, (int) $parts[1]);
        $price = max(0, (int) $parts[2]);
        $state['plan'] = [
            'code'  => 'quickcustom',
            'name'  => "اکانت فوری ({$vol}GB / {$days}d)",
            'vol'   => (string) $vol,
            'days'  => $days,
            'price' => $price,
        ];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_billing', $fromId);
        quick_account_send_billing_step($fromId, null, $state, false);
        return true;
    }

    // Step 4: Existing plan selected -> choose billing mode
    if (preg_match('/^qa_plan_(\d+)$/', $datain, $m)) {
        $prod = select('product', '*', 'id', (int) $m[1], 'select');
        if (!$prod) {
            Editmessagetext($fromId, $messageId, '❌ پلن یافت نشد.', null);
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name'])) {
            return true;
        }
        $state['plan'] = [
            'code'  => (string) $prod['code_product'],
            'name'  => (string) $prod['name_product'],
            'vol'   => (string) ($prod['Volume_constraint'] ?? '0'),
            'days'  => (int) ($prod['Service_time'] ?? 30),
            'price' => max(0, (int) ($prod['price_product'] ?? 0)),
        ];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_billing', $fromId);
        quick_account_send_billing_step($fromId, $messageId, $state, true);
        return true;
    }

    // Step 5: Execute billing mode + create user on panel with rollback
    if (preg_match('/^qa_bill_(admin_quick_free|wallet_deduct|manual_paid)$/', $datain, $m)) {
        $billingMode = $m[1];
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name']) || empty($state['plan'])) {
            Editmessagetext($fromId, $messageId, '❌ اطلاعات نشست منقضی شده است. دوباره /quickaccount را بزنید.', null);
            step('home', $fromId);
            return true;
        }
        $targetUser = select('user', '*', 'id', $state['target_id'], 'select');
        $panel = select('marzban_panel', '*', 'name_panel', $state['panel_name'], 'select');
        if (!$targetUser || !$panel) {
            Editmessagetext($fromId, $messageId, '❌ کاربر یا پنل یافت نشد.', null);
            step('home', $fromId);
            return true;
        }

        $plan = $state['plan'];
        $price = ($billingMode === 'admin_quick_free') ? 0 : max(0, (int) $plan['price']);
        $volGb = (float) $plan['vol'];
        $days = max(0, (int) $plan['days']);
        $dataLimitBytes = $volGb > 0 ? (int) round($volGb * pow(1024, 3)) : 0;
        $expireTs = $days > 0 ? strtotime('+' . $days . ' day') : 0;
        $idInvoice = bin2hex(random_bytes(4));
        $svcUsername = strtolower(generateUsername(
            $targetUser['id'],
            $panel['MethodUsername'],
            $targetUser['username'] ?? '',
            $idInvoice,
            null,
            $panel['namecustom'] ?? '',
            $targetUser['namecustom'] ?? ''
        ));

        $deducted = false;
        if ($billingMode === 'wallet_deduct' && $price > 0) {
            $dec = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?");
            $dec->execute([$price, $targetUser['id'], $price]);
            if ($dec->rowCount() === 0) {
                Editmessagetext($fromId, $messageId, '❌ موجودی کیف‌پول کاربر برای کسر مبلغ <b>' . number_format($price) . '</b> تومان کافی نیست.', null);
                step('home', $fromId);
                return true;
            }
            $deducted = true;
            clearSelectCache('user');
        }

        $createCode = ($plan['code'] === 'quickcustom') ? 'usertest' : (string) $plan['code'];
        $apiRes = $ManagePanel->createUser($panel['name_panel'], $createCode, $svcUsername, [
            'expire'     => $expireTs,
            'data_limit' => $dataLimitBytes,
            'from_id'    => (string) $targetUser['id'],
            'username'   => (string) ($targetUser['username'] ?? ''),
            'type'       => 'buy',
            'note'       => "QuickAccount by {$fromId} ({$billingMode})",
        ]);

        if (!is_array($apiRes) || empty($apiRes['username'])) {
            if ($deducted) {
                $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$price, $targetUser['id']]);
                clearSelectCache('user');
            }
            $errMsg = htmlspecialchars(is_string($apiRes['msg'] ?? null) ? $apiRes['msg'] : json_encode($apiRes['msg'] ?? 'Panel API Error', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
            Editmessagetext($fromId, $messageId, "❌ خطا در ساخت سرویس روی پنل (تراکنش برگردانده شد):\n<code>{$errMsg}</code>", null);
            step('home', $fromId);
            return true;
        }
        $svcUsername = (string) $apiRes['username'];

        $notif = json_encode(['volume' => false, 'time' => false]);
        $ins = $pdo->prepare("
            INSERT INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, refral, notifctions, issued_by_admin_id, billing_mode)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $targetUser['id'],
            $idInvoice,
            $svcUsername,
            (string) time(),
            $panel['name_panel'],
            $plan['name'],
            (string) $price,
            (string) $plan['vol'],
            (string) $days,
            null,
            $targetUser['affiliates'] ?? '0',
            $notif,
            $fromId,
            $billingMode,
        ]);

        // Deliver link + QR to user in user's own language
        if (is_file(__DIR__ . '/MaintenanceGuard.php')) {
            require_once __DIR__ . '/MaintenanceGuard.php';
        }
        $uLang = (string) ($targetUser['lang'] ?? 'fa');
        $subUrl = (string) ($apiRes['subscription_url'] ?? '');
        $volLabel = $volGb > 0 ? ($plan['vol'] . ' GB') : '∞';
        $uText = quick_account_user_delivery_text($uLang, $svcUsername, $plan['name'], $volLabel, $days, $subUrl);
        $btnSvcLabel = function_exists('bot_t') ? bot_t('onboard_nudge_btn', $uLang) : '⚡ مدیریت سرویس من';
        $uKb = json_encode([
            'inline_keyboard' => [
                [['text' => $btnSvcLabel, 'callback_data' => 'product_' . $idInvoice, 'style' => 'primary']],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $sentPhoto = false;
        if ($subUrl !== '' && function_exists('generateQRCode')) {
            $qrPath = generateQRCode($subUrl, dirname(__DIR__) . '/images.jpg');
            if ($qrPath && is_file($qrPath)) {
                $pRes = telegram('sendPhoto', [
                    'chat_id'      => $targetUser['id'],
                    'photo'        => new CURLFile($qrPath),
                    'caption'      => $uText,
                    'reply_markup' => $uKb,
                    'parse_mode'   => 'HTML',
                ]);
                @unlink($qrPath);
                $sentPhoto = !empty($pRes['ok']);
            }
        }
        if (!$sentPhoto) {
            sendmessage($targetUser['id'], $uText, $uKb, 'HTML');
        }

        // Confirmation card for admin
        $modeLabel = match ($billingMode) {
            'admin_quick_free' => '🎁 رایگان ادمین',
            'wallet_deduct'    => '💳 کسر از کیف‌پول',
            default            => '💵 پرداخت دستی ثبت‌شده',
        };
        $admCard = "✅ <b>اکانت فوری با موفقیت ساخته و ارسال شد!</b>\n\n"
            . "👤 کاربر: <code>{$targetUser['id']}</code> (@" . htmlspecialchars((string) ($targetUser['username'] ?? '-'), ENT_QUOTES, 'UTF-8') . ")\n"
            . "🔑 سرویس: <code>{$svcUsername}</code>\n"
            . "🧾 فاکتور: <code>{$idInvoice}</code>\n"
            . "🖥 پنل: <b>" . htmlspecialchars((string) $panel['name_panel'], ENT_QUOTES, 'UTF-8') . "</b>\n"
            . "📦 پلن: <b>" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . "</b> ({$volLabel} · {$days}d)\n"
            . "💰 مالی: {$modeLabel} — <b>" . number_format($price) . " تومان</b>\n"
            . ($subUrl !== '' ? "🔗 <code>" . htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8') . "</code>" : '');
        Editmessagetext($fromId, $messageId, $admCard, json_encode([
            'inline_keyboard' => [
                [['text' => '⚙️ مدیریت این سرویس', 'callback_data' => 'manageinvoice_' . $idInvoice, 'style' => 'primary']],
            ],
        ], JSON_UNESCAPED_UNICODE));
        step('home', $fromId);
        update('user', 'Processing_value', '0', 'id', $fromId);
        return true;
    }

    return false;
}

function quick_account_send_billing_step(string $fromId, $messageId, array $state, bool $edit): void
{
    $plan = $state['plan'];
    $priceFmt = number_format((int) $plan['price']);
    $kb = json_encode([
        'inline_keyboard' => [
            [['text' => '🎁 رایگان ادمین (۰ تومان)', 'callback_data' => 'qa_bill_admin_quick_free', 'style' => 'success']],
            [['text' => "💳 کسر از کیف‌پول کاربر ({$priceFmt} ت)", 'callback_data' => 'qa_bill_wallet_deduct', 'style' => 'primary']],
            [['text' => "💵 ثبت دستی پرداخت‌شده ({$priceFmt} ت)", 'callback_data' => 'qa_bill_manual_paid', 'style' => 'primary']],
            [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $txt = "⚡ <b>تایید و انتخاب حالت مالی اکانت فوری</b>\n\n"
        . "👤 کاربر: <code>{$state['target_id']}</code>\n"
        . "🖥 پنل: <b>" . htmlspecialchars((string) $state['panel_name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "📦 پلن: <b>" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "📊 حجم: <b>" . ((float) $plan['vol'] > 0 ? $plan['vol'] . ' GB' : 'نامحدود') . "</b> · ⏳ <b>{$plan['days']} روز</b>\n"
        . "💰 قیمت: <b>{$priceFmt} تومان</b>\n\nحالت مالی را انتخاب کنید:";
    if ($edit && $messageId) {
        Editmessagetext($fromId, $messageId, $txt, $kb);
    } else {
        sendmessage($fromId, $txt, $kb, 'HTML');
    }
}

function quick_account_user_delivery_text(string $lang, string $svcUser, string $planName, string $volLabel, int $days, string $subUrl): string
{
    $l = in_array(strtolower($lang), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower($lang) : 'fa';
    $uEsc = htmlspecialchars($svcUser, ENT_QUOTES, 'UTF-8');
    $pEsc = htmlspecialchars($planName, ENT_QUOTES, 'UTF-8');
    $sEsc = htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8');
    return match ($l) {
        'en' => "✅ <b>Your service is ready!</b>\n\n🔑 Service: <code>{$uEsc}</code>\n📦 Plan: <b>{$pEsc}</b>\n📊 Volume: <b>{$volLabel}</b> · ⏳ <b>{$days}d</b>\n\n🔗 Subscription Link:\n<code>{$sEsc}</code>",
        'ar' => "✅ <b>خدمتك جاهزة الآن!</b>\n\n🔑 الخدمة: <code>{$uEsc}</code>\n📦 الباقة: <b>{$pEsc}</b>\n📊 الحجم: <b>{$volLabel}</b> · ⏳ <b>{$days} يوم</b>\n\n🔗 رابط الاشتراك:\n<code>{$sEsc}</code>",
        'ru' => "✅ <b>Ваш сервис готов!</b>\n\n🔑 Сервис: <code>{$uEsc}</code>\n📦 Тариф: <b>{$pEsc}</b>\n📊 Трафик: <b>{$volLabel}</b> · ⏳ <b>{$days} дн.</b>\n\n🔗 Ссылка подписки:\n<code>{$sEsc}</code>",
        'zh' => "✅ <b>您的服务已开通！</b>\n\n🔑 服务名：<code>{$uEsc}</code>\n📦 套餐：<b>{$pEsc}</b>\n📊 流量：<b>{$volLabel}</b> · ⏳ <b>{$days} 天</b>\n\n🔗 订阅链接：\n<code>{$sEsc}</code>",
        default => "✅ <b>سرویس شما با موفقیت فعال شد!</b>\n\n🔑 نام سرویس: <code>{$uEsc}</code>\n📦 پلن: <b>{$pEsc}</b>\n📊 حجم: <b>{$volLabel}</b> · ⏳ <b>{$days} روز</b>\n\n🔗 لینک اتصال:\n<code>{$sEsc}</code>",
    };
}
