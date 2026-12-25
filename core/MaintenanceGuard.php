<?php
declare(strict_types=1);

/**
 * Operational Maintenance Controls, Sales/Renew Guards, Daily Buy Limit,
 * Per-Panel Proxy Helper, Micro-Toman Offset, First-Purchase Discount & Gateway Limits.
 */

function bot_is_maintenance_blocked(array $setting, bool $isAdmin = false): bool
{
    if ($isAdmin) {
        return false;
    }
    $status = strtolower(trim((string) ($setting['Bot_Status'] ?? 'botstatuson')));
    if (!in_array($status, ['botstatusoff', 'maintenance'], true)) {
        return false;
    }
    $until = (int) ($setting['maintenance_until'] ?? 0);
    if ($until > 0 && time() >= $until) {
        return false;
    }
    return true;
}

function bot_maintenance_notice(array $setting, array $textbotlang = []): array
{
    $eta = trim((string) ($setting['maintenance_eta'] ?? ''));
    $until = (int) ($setting['maintenance_until'] ?? 0);
    if ($eta === '' && $until > 0) {
        $eta = date('Y-m-d H:i', $until);
    }
    $tpl = trim((string) ($setting['maintenance_message'] ?? ''));
    if ($tpl === '') {
        $tpl = (string) ($textbotlang['textbot']['botOff'] ?? '🛠 ربات موقتاً در حال بروزرسانی و نگهداری است. لطفاً کمی بعد مجدداً تلاش کنید.');
        if ($eta !== '') {
            $tpl .= "\n⏳ زمان تقریبی بازگشت: <b>{eta}</b>";
        }
    }
    $text = str_replace('{eta}', htmlspecialchars($eta !== '' ? $eta : 'به‌زودی', ENT_QUOTES, 'UTF-8'), $tpl);

    $kb = null;
    if (($setting['maintenance_support_btn'] ?? '1') === '1') {
        $row = [];
        $sup = ltrim(trim((string) ($setting['id_support'] ?? '')), '@');
        if ($sup !== '') {
            $row[] = ['text' => '💬 پشتیبانی', 'url' => 'https://t.me/' . $sup, 'style' => 'primary'];
        }
        $chan = ltrim(trim((string) ($setting['Channel_Report'] ?? '')), '@');
        if ($chan !== '' && !preg_match('/^-?\d+$/', $chan)) {
            $row[] = ['text' => '📢 کانال اطلاع‌رسانی', 'url' => 'https://t.me/' . $chan, 'style' => 'success'];
        }
        if (!empty($row)) {
            $kb = json_encode(['inline_keyboard' => [$row]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    return ['text' => $text, 'keyboard' => $kb, 'eta' => $eta];
}

function bot_maintenance_auto_reopen(PDO $pdo): bool
{
    if (!function_exists('config_get') || !function_exists('config_set')) {
        return false;
    }
    $status = strtolower(trim((string) config_get('setting', 'Bot_Status', 'botstatuson')));
    $until = (int) config_get('setting', 'maintenance_until', '0');
    if (in_array($status, ['botstatusoff', 'maintenance'], true) && $until > 0 && time() >= $until) {
        config_set('setting', 'Bot_Status', 'botstatuson');
        config_set('setting', 'maintenance_until', '0');
        return true;
    }
    return false;
}

function bot_newuser_closed_blocked(array $setting, bool $userExists, bool $isAdmin = false): bool
{
    if ($isAdmin || $userExists) {
        return false;
    }
    if (($setting['statusnewuser'] ?? '') !== 'onnewuser') {
        return false;
    }
    return trim((string) ($setting['newuser_closed_msg'] ?? '')) !== '';
}

function bot_newuser_closed_message(array $setting): string
{
    $msg = trim((string) ($setting['newuser_closed_msg'] ?? ''));
    return $msg !== '' ? $msg : '⛔ عضویت کاربران جدید موقتاً بسته است.';
}

function bot_sales_enabled(array $setting): bool
{
    return (string) ($setting['sales_enabled'] ?? '1') !== '0';
}

function bot_renew_enabled(array $setting): bool
{
    return (string) ($setting['renew_enabled'] ?? '1') !== '0';
}

function bot_check_daily_buy_limit(PDO $pdo, string $userId, array $setting): array
{
    $limit = max(0, (int) ($setting['daily_buy_limit'] ?? 0));
    if ($limit === 0) {
        return ['allowed' => true, 'used' => 0, 'limit' => 0];
    }
    $todayStart = strtotime('today');
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM invoice
        WHERE id_user = ? AND time_sell >= ? AND Status <> 'removebyuser'
    ");
    $stmt->execute([$userId, $todayStart]);
    $used = (int) $stmt->fetchColumn();
    return ['allowed' => $used < $limit, 'used' => $used, 'limit' => $limit];
}

/**
 * Validate proxy URL scheme (http|https|socks4|socks5|socks5h) and syntax.
 */
function panel_is_valid_proxy_url(string $proxyUrl): bool
{
    $proxyUrl = trim($proxyUrl);
    if ($proxyUrl === '') {
        return true;
    }
    $parts = @parse_url($proxyUrl);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = trim((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https', 'socks4', 'socks5', 'socks5h'], true) || $host === '') {
        return false;
    }
    if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
        return false;
    }
    return true;
}

/**
 * Apply per-panel HTTP or SOCKS5 proxy to a cURL handle when configured and valid.
 */
function panel_apply_curl_proxy($ch, ?array $panel): void
{
    if (!is_array($panel)) {
        return;
    }
    $proxy = trim((string) ($panel['proxy_url'] ?? ''));
    if ($proxy === '' || $proxy === '0' || !panel_is_valid_proxy_url($proxy)) {
        return;
    }
    $lower = strtolower($proxy);
    if (str_starts_with($lower, 'socks5h://')) {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
    } elseif (str_starts_with($lower, 'socks5://')) {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5);
    } elseif (str_starts_with($lower, 'socks4://')) {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS4);
    } else {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
    }
    curl_setopt($ch, CURLOPT_PROXY, $proxy);
}

/**
 * P1.1: Wallet-only purchase toggle.
 */
function bot_wallet_only_purchase(array $setting): bool
{
    return (string) ($setting['wallet_only_purchase'] ?? '0') === '1';
}

/**
 * P1.2: Add random micro-toman offset (1..999) for card-to-card invoices to avoid ReceiptAutoMatcher collisions.
 */
function bot_apply_card_micro_offset(int $priceToman, array $setting): int
{
    if ((string) ($setting['card_micro_offset'] ?? '0') !== '1' || $priceToman <= 0) {
        return $priceToman;
    }
    return $priceToman + random_int(11, 989);
}

/**
 * P1.4: Check whether a gateway is hidden for a specific user or outside min/max amount limits.
 */
function bot_gateway_allowed_for_user(array $user, string $gwKey, int $amount = 0, int $min = 0, int $max = 0): bool
{
    $hiddenRaw = (string) ($user['hidden_gateways'] ?? '');
    if ($hiddenRaw !== '') {
        $hidden = json_decode($hiddenRaw, true);
        if (is_array($hidden) && in_array($gwKey, $hidden, true)) {
            return false;
        }
    }
    if ($amount > 0) {
        if ($min > 0 && $amount < $min) {
            return false;
        }
        if ($max > 0 && $amount > $max) {
            return false;
        }
    }
    return true;
}

/**
 * P1.5: First-purchase automatic discount calculation.
 */
function bot_first_purchase_discount(PDO $pdo, string $userId, int $priceToman, array $setting): array
{
    $pct = max(0, min(90, (int) ($setting['first_purchase_discount_pct'] ?? 0)));
    if ($pct <= 0 || $priceToman <= 0) {
        return ['applied' => false, 'pct' => 0, 'discount' => 0, 'final_price' => $priceToman];
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND Status IN ('active','end_of_time','end_of_volume')");
    $stmt->execute([$userId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return ['applied' => false, 'pct' => 0, 'discount' => 0, 'final_price' => $priceToman];
    }
    $disc = (int) round(($priceToman * $pct) / 100);
    return [
        'applied'     => $disc > 0,
        'pct'         => $pct,
        'discount'    => $disc,
        'final_price' => max(0, $priceToman - $disc),
    ];
}

/**
 * P2.1: Check if at least one active discount code exists.
 */
function bot_has_active_discount_codes(PDO $pdo): bool
{
    try {
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM discount WHERE limitused < limituse")->fetchColumn();
        return $cnt > 0;
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * P1.7: Complete RBAC helper for receipt_approver across admin.php.
 */
function admin_role_allows_action(string $role, string $action): bool
{
    $role = strtolower(trim($role));
    if ($role === 'administrator') {
        return true;
    }
    if ($role === 'receipt_approver') {
        $allowedPrefixes = [
            'Confirm_pay_', 'reject_pay_', 'addbalamceuser_', 'blockuserfake_',
            'refund_adm_', 'refund_exec_', 'pending_receipts',
        ];
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($action, $prefix) || $action === $prefix) {
                return true;
            }
        }
        return false;
    }
    return in_array($role, ['seller', 'support'], true);
}

/**
 * 5-Language helper (fa, en, ar, ru, zh) for operational, category, refund, and delivery notices.
 */
function bot_t(string $key, ?string $lang = null, array $vars = []): string
{
    $l = strtolower(trim((string) ($lang ?? ($GLOBALS['user']['lang'] ?? ($GLOBALS['users']['lang'] ?? 'fa')))));
    if (!in_array($l, ['fa', 'en', 'ar', 'ru', 'zh'], true)) {
        $l = 'fa';
    }
    static $dict = [
        'lang_pick_welcome' => [
            'fa' => "🌐 <b>خوش آمدید! لطفاً زبان خود را انتخاب کنید:</b>\nWelcome! Please choose your language:",
            'en' => "🌐 <b>Welcome! Please choose your language:</b>",
            'ar' => "🌐 <b>مرحباً بك! يرجى اختيار لغتك:</b>",
            'ru' => "🌐 <b>Добро пожаловать! Пожалуйста, выберите язык:</b>",
            'zh' => "🌐 <b>欢迎！请选择您的语言：</b>",
        ],
        'sales_paused' => [
            'fa' => '⏸ فروش اشتراک جدید موقتاً متوقف شده است. سرویس‌های فعلی شما بدون اختلال در دسترس هستند.',
            'en' => '⏸ New subscription sales are temporarily paused. Your existing services remain active.',
            'ar' => '⏸ تم إيقاف مبيعات الاشتراكات الجديدة مؤقتاً. خدماتك الحالية تعمل بشكل طبيعي.',
            'ru' => '⏸ Продажа новых подписок временно приостановлена. Ваши текущие сервисы работают.',
            'zh' => '⏸ 新订阅销售已暂时停止。您现有的服务仍可正常使用。',
        ],
        'renew_paused' => [
            'fa' => '⏸ تمدید سرویس موقتاً متوقف شده است. لطفاً کمی بعد مجدداً تلاش کنید.',
            'en' => '⏸ Service renewals are temporarily paused. Please try again shortly.',
            'ar' => '⏸ تم إيقاف تجديد الخدمات مؤقتاً. يرجى المحاولة لاحقاً.',
            'ru' => '⏸ Продление сервисов временно приостановлено. Попробуйте позже.',
            'zh' => '⏸ 服务续费已暂时停止，请稍后再试。',
        ],
        'daily_buy_limit' => [
            'fa' => '⚠️ سقف خرید روزانه شما ({used}/{limit}) تکمیل شده است. لطفاً فردا مجدداً تلاش کنید.',
            'en' => '⚠️ You have reached your daily purchase limit ({used}/{limit}). Please try again tomorrow.',
            'ar' => '⚠️ لقد وصلت إلى الحد اليومي للشراء ({used}/{limit}). يرجى المحاولة غداً.',
            'ru' => '⚠️ Достигнут дневной лимит покупок ({used}/{limit}). Попробуйте завтра.',
            'zh' => '⚠️ 您已达到今日购买上限 ({used}/{limit})，请明天再试。',
        ],
        'wallet_only' => [
            'fa' => '💳 خرید فقط از طریق موجودی کیف پول فعال است. لطفاً ابتدا کیف پول خود را شارژ کنید.',
            'en' => '💳 Purchases are wallet-only. Please top up your wallet balance first.',
            'ar' => '💳 الشراء متاح عبر رصيد المحفظة فقط. يرجى شحن محفظتك أولاً.',
            'ru' => '💳 Покупка доступна только с баланса кошелька. Сначала пополните баланс.',
            'zh' => '💳 当前仅支持钱包余额购买，请先为钱包充值。',
        ],
        'cat_paused' => [
            'fa' => '⛔ فروش و تمدید این دسته‌بندی موقتاً متوقف شده است.',
            'en' => '⛔ This category is temporarily paused for both new purchases and renewals.',
            'ar' => '⛔ تم إيقاف البيع والتجديد لهذه الفئة مؤقتاً.',
            'ru' => '⛔ Покупка и продление в этой категории временно приостановлены.',
            'zh' => '⛔ 该分类的新购和续费均已暂时停止。',
        ],
        'cat_renew_only' => [
            'fa' => '🔄 فروش اشتراک جدید برای این دسته‌بندی بسته است و فقط برای تمدید سرویس‌های فعلی فعال می‌باشد.',
            'en' => '🔄 New purchases are closed for this category — renewals for existing services remain open.',
            'ar' => '🔄 الشراء الجديد مغلق لهذه الفئة، والتجديد متاح فقط للخدمات الحالية.',
            'ru' => '🔄 Новые покупки в этой категории закрыты; доступно только продление текущих сервисов.',
            'zh' => '🔄 该分类暂停新购，仅支持现有服务续费。',
        ],
        'cat_max_buy' => [
            'fa' => '⚠️ سقف خرید مجاز از دسته‌بندی <b>{cat}</b> ({limit} عدد) برای شما تکمیل شده است.',
            'en' => '⚠️ You have reached the purchase limit ({limit}) for category <b>{cat}</b>.',
            'ar' => '⚠️ لقد وصلت إلى الحد الأقصى للشراء ({limit}) في فئة <b>{cat}</b>.',
            'ru' => '⚠️ Достигнут лимит покупок ({limit}) для категории <b>{cat}</b>.',
            'zh' => '⚠️ 您已达到分类 <b>{cat}</b> 的购买上限 ({limit})。',
        ],
        'btn_req_refund' => [
            'fa' => '🗑 درخواست حذف و بازگشت وجه',
            'en' => '🗑 Request Delete & Refund',
            'ar' => '🗑 طلب حذف واسترداد الرصيد',
            'ru' => '🗑 Запрос на удаление и возврат',
            'zh' => '🗑 申请删除并退款',
        ],
        'delivery_failed_title' => [
            'fa' => '⚠️ <b>پرداخت شما با موفقیت ثبت شد، اما تحویل سرویس با خطای موقت مواجه شد.</b>',
            'en' => '⚠️ <b>Your payment succeeded, but service delivery encountered a temporary error.</b>',
            'ar' => '⚠️ <b>تم تأكيد دفعتك بنجاح، لكن تسليم الخدمة واجه خطأً مؤقتاً.</b>',
            'ru' => '⚠️ <b>Оплата прошла успешно, но при выдаче сервиса произошла временная ошибка.</b>',
            'zh' => '⚠️ <b>您的付款已成功，但服务交付遇到临时错误。</b>',
        ],
        'delivery_failed_order' => [
            'fa' => '🧾 کد سفارش: <code>{order}</code>',
            'en' => '🧾 Order ID: <code>{order}</code>',
            'ar' => '🧾 رقم الطلب: <code>{order}</code>',
            'ru' => '🧾 Номер заказа: <code>{order}</code>',
            'zh' => '🧾 订单号：<code>{order}</code>',
        ],
        'delivery_failed_retry' => [
            'fa' => '🔄 سیستم به‌صورت خودکار مجدداً تحویل را تلاش می‌کند. در صورت نیاز با یک کلیک به پشتیبانی پیام دهید:',
            'en' => '🔄 The system will retry delivery automatically. Tap below if you need support:',
            'ar' => '🔄 سيعيد النظام محاولة التسليم تلقائياً. اضغط أدناه للتواصل مع الدعم عند الحاجة:',
            'ru' => '🔄 Система автоматически повторит выдачу. При необходимости свяжитесь с поддержкой:',
            'zh' => '🔄 系统将自动重试交付。如需帮助，请点击下方联系客服：',
        ],
    ];
    $txt = $dict[$key][$l] ?? $dict[$key]['fa'] ?? $key;
    foreach ($vars as $vk => $vv) {
        $txt = str_replace('{' . $vk . '}', (string) $vv, $txt);
    }
    return $txt;
}
