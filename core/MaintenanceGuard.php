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
    $lang = (string) ($GLOBALS['user']['lang'] ?? ($GLOBALS['users']['lang'] ?? 'fa'));
    $eta = trim((string) ($setting['maintenance_eta'] ?? ''));
    $until = (int) ($setting['maintenance_until'] ?? 0);
    if ($eta === '' && $until > 0) {
        $eta = date('Y-m-d H:i', $until);
    }
    $tpl = trim((string) ($setting['maintenance_message'] ?? ''));
    if ($tpl === '') {
        $tpl = (string) ($textbotlang['textbot']['botOff'] ?? bot_t('maint_default', $lang));
        if ($eta !== '') {
            $tpl .= "\n" . bot_t('maint_eta', $lang);
        }
    }
    $text = str_replace('{eta}', htmlspecialchars($eta !== '' ? $eta : bot_t('maint_soon', $lang), ENT_QUOTES, 'UTF-8'), $tpl);

    $kb = null;
    if (($setting['maintenance_support_btn'] ?? '1') === '1') {
        $row = [];
        $sup = ltrim(trim((string) ($setting['id_support'] ?? '')), '@');
        if ($sup !== '') {
            $row[] = ['text' => bot_t('maint_btn_support', $lang), 'url' => 'https://t.me/' . $sup, 'style' => 'primary'];
        }
        $chan = ltrim(trim((string) ($setting['Channel_Report'] ?? '')), '@');
        if ($chan !== '' && !preg_match('/^-?\d+$/', $chan)) {
            $row[] = ['text' => bot_t('maint_btn_channel', $lang), 'url' => 'https://t.me/' . $chan, 'style' => 'success'];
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
    return $msg !== '' ? $msg : bot_t('newuser_closed');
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
 * P1.2: Add collision-free micro-toman offset (e.g. +100..+900 Toman = +1,000..+9,000 Rials)
 * for card-to-card invoices so SMS auto-approval never collides on identical plan prices.
 */
function bot_apply_card_micro_offset(int $priceToman, array $setting, ?PDO $pdo = null): int
{
    if ((string) ($setting['card_micro_offset'] ?? '0') !== '1' || $priceToman <= 0) {
        return $priceToman;
    }
    $taken = [];
    $db = $pdo ?? ($GLOBALS['pdo'] ?? null);
    if ($db instanceof PDO) {
        try {
            $st = $db->prepare("SELECT price FROM payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'cart to cart' AND price BETWEEN ? AND ? ORDER BY id DESC LIMIT 40");
            $st->execute([$priceToman, $priceToman + 999]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
                $taken[(int) $p] = true;
            }
        } catch (Throwable $e) {
        }
    }
    $hundreds = [100, 200, 300, 400, 500, 600, 700, 800, 900];
    shuffle($hundreds);
    foreach ($hundreds as $step) {
        $cand = $priceToman + $step;
        $rem = $cand % 1000;
        if ($rem === 0 || $rem === 900) {
            continue;
        }
        if (!isset($taken[$cand])) {
            return $cand;
        }
    }
    for ($i = 0; $i < 20; $i++) {
        $cand = $priceToman + random_int(11, 989);
        if (($cand % 1000) !== 0 && !isset($taken[$cand])) {
            return $cand;
        }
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
 * True if the user has never completed a paid purchase (eligible for new_users_only categories).
 */
function bot_user_is_new_buyer(PDO $pdo, string $userId): bool
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM payment_report WHERE id_user = ? AND payment_Status = 'paid'");
        $st->execute([$userId]);
        if ((int) $st->fetchColumn() > 0) {
            return false;
        }
        $st2 = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND Status IN ('active','end_of_time','end_of_volume') AND CAST(price_product AS UNSIGNED) > 0");
        $st2->execute([$userId]);
        return (int) $st2->fetchColumn() === 0;
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Resolve effective category sales rule including parent category inheritance.
 */
function bot_effective_category_rule(PDO $pdo, ?array $catRow): array
{
    if (!is_array($catRow)) {
        return ['sales_status' => 'active', 'pause_message' => '', 'hide_in_buy' => 0, 'allow_discount' => 1, 'max_buy_per_user' => 0, 'allow_change_location' => 0];
    }
    $eff = [
        'sales_status'          => (string) ($catRow['sales_status'] ?? 'active'),
        'pause_message'         => trim((string) ($catRow['pause_message'] ?? '')),
        'hide_in_buy'           => !empty($catRow['hide_in_buy']) ? 1 : 0,
        'allow_discount'        => isset($catRow['allow_discount']) ? (int) $catRow['allow_discount'] : 1,
        'max_buy_per_user'      => (int) ($catRow['max_buy_per_user'] ?? 0),
        'allow_change_location' => !empty($catRow['allow_change_location']) ? 1 : 0,
    ];
    $parentId = (int) ($catRow['parent_id'] ?? 0);
    if ($parentId > 0) {
        try {
            $pStmt = $pdo->prepare("SELECT * FROM category WHERE id = ? LIMIT 1");
            $pStmt->execute([$parentId]);
            $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($pRow)) {
                $pSt = (string) ($pRow['sales_status'] ?? 'active');
                $priority = ['paused' => 3, 'renew_only' => 2, 'new_users_only' => 1, 'active' => 0];
                if (($priority[$pSt] ?? 0) > ($priority[$eff['sales_status']] ?? 0)) {
                    $eff['sales_status'] = $pSt;
                    if ($eff['pause_message'] === '' && !empty($pRow['pause_message'])) {
                        $eff['pause_message'] = trim((string) $pRow['pause_message']);
                    }
                }
                if (!empty($pRow['hide_in_buy'])) {
                    $eff['hide_in_buy'] = 1;
                }
                if (isset($pRow['allow_discount']) && (int) $pRow['allow_discount'] === 0) {
                    $eff['allow_discount'] = 0;
                }
                if (!empty($pRow['allow_change_location'])) {
                    $eff['allow_change_location'] = 1;
                }
            }
        } catch (Throwable $e) {
        }
    }
    return $eff;
}

/**
 * Determine whether an invoice's category allows change-location (and whether it belongs to Single-Location).
 */
function bot_invoice_allows_change_location(PDO $pdo, array $invoice): array
{
    $nameProd = (string) ($invoice['name_product'] ?? '');
    $loc = (string) ($invoice['Service_location'] ?? '');
    if ($nameProd === '') {
        return ['allowed' => false, 'category' => null, 'is_singleloc' => false];
    }
    try {
        $pStmt = $pdo->prepare("SELECT category FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') LIMIT 1");
        $pStmt->execute([$nameProd, $loc]);
        $catName = (string) ($pStmt->fetchColumn() ?: '');

        // Handle custom-volume / single-location test invoices whose name_product starts with a country flag
        $catRow = null;
        if ($catName !== '') {
            $cStmt = $pdo->prepare("SELECT * FROM category WHERE remark = ? LIMIT 1");
            $cStmt->execute([$catName]);
            $catRow = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$catRow) {
            $allCats = $pdo->query("SELECT * FROM category WHERE parent_id > 0")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($allCats as $ac) {
                $flag = strtok((string) $ac['remark'], ' ');
                if ($flag !== '' && str_contains($nameProd, $flag)) {
                    $catRow = $ac;
                    break;
                }
            }
        }
        if (!is_array($catRow)) {
            return ['allowed' => false, 'category' => null, 'is_singleloc' => false];
        }
        $eff = bot_effective_category_rule($pdo, $catRow);
        $isSl = false;
        if ((int) ($catRow['parent_id'] ?? 0) > 0) {
            $pr = $pdo->prepare("SELECT remark FROM category WHERE id = ? LIMIT 1");
            $pr->execute([(int) $catRow['parent_id']]);
            $pRem = (string) ($pr->fetchColumn() ?: '');
            if (str_contains($pRem, 'تک لوکیشن') || str_contains($pRem, 'تک‌لوکیشن')) {
                $isSl = true;
            }
        } elseif (str_contains((string) $catRow['remark'], 'تک لوکیشن') || str_contains((string) $catRow['remark'], 'تک‌لوکیشن')) {
            $isSl = true;
        }
        return [
            'allowed'      => !empty($eff['allow_change_location']),
            'category'     => $catRow,
            'is_singleloc' => $isSl,
        ];
    } catch (Throwable $e) {
        return ['allowed' => false, 'category' => null, 'is_singleloc' => false];
    }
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
 * P1.7: Complete RBAC helpers across index.php & admin.php.
 */
function admin_is_super(PDO $pdo, $fromId): bool
{
    try {
        $st = $pdo->prepare("SELECT rule FROM admin WHERE id_admin = ? LIMIT 1");
        $st->execute([(string) $fromId]);
        $rule = strtolower(trim((string) $st->fetchColumn()));
        return $rule === 'administrator';
    } catch (Throwable $e) {
        return false;
    }
}

function admin_role_allows_action(string $role, string $action): bool
{
    $role = strtolower(trim($role));
    if ($role === 'administrator') {
        return true;
    }
    if ($role === 'receipt_approver') {
        $allowedPrefixes = [
            'Confirm_pay_', 'reject_pay_', 'pending_receipts',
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
        'cat_new_users_only' => [
            'fa' => '🆕 خرید از این دسته‌بندی فقط مخصوص کاربران جدید (خرید اول) است.',
            'en' => '🆕 This category is exclusively available for new users (first-time purchase).',
            'ar' => '🆕 الشراء من هذه الفئة متاح فقط للمستخدمين الجدد (أول عملية شراء).',
            'ru' => '🆕 Покупка в этой категории доступна только новым пользователям (первая покупка).',
            'zh' => '🆕 该分类仅限新用户（首次购买）选购。',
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
        'maint_default' => [
            'fa' => '🛠 ربات موقتاً در حال بروزرسانی و نگهداری است. لطفاً کمی بعد مجدداً تلاش کنید.',
            'en' => '🛠 The bot is temporarily under maintenance. Please try again shortly.',
            'ar' => '🛠 البوت قيد الصيانة والتحديث مؤقتاً. يرجى المحاولة بعد قليل.',
            'ru' => '🛠 Бот временно на техническом обслуживании. Попробуйте позже.',
            'zh' => '🛠 机器人正在维护升级中，请稍后再试。',
        ],
        'maint_eta' => [
            'fa' => '⏳ زمان تقریبی بازگشت: <b>{eta}</b>',
            'en' => '⏳ Estimated return: <b>{eta}</b>',
            'ar' => '⏳ الوقت المتوقع للعودة: <b>{eta}</b>',
            'ru' => '⏳ Ожидаемое время возврата: <b>{eta}</b>',
            'zh' => '⏳ 预计恢复时间：<b>{eta}</b>',
        ],
        'maint_soon' => [
            'fa' => 'به‌زودی',
            'en' => 'soon',
            'ar' => 'قريباً',
            'ru' => 'скоро',
            'zh' => '很快',
        ],
        'maint_btn_support' => [
            'fa' => '💬 پشتیبانی',
            'en' => '💬 Support',
            'ar' => '💬 الدعم الفني',
            'ru' => '💬 Поддержка',
            'zh' => '💬 联系客服',
        ],
        'maint_btn_channel' => [
            'fa' => '📢 کانال اطلاع‌رسانی',
            'en' => '📢 Announcements Channel',
            'ar' => '📢 قناة الإعلانات',
            'ru' => '📢 Канал новостей',
            'zh' => '📢 官方频道',
        ],
        'newuser_closed' => [
            'fa' => '⛔ عضویت کاربران جدید موقتاً بسته است.',
            'en' => '⛔ New user registration is temporarily closed.',
            'ar' => '⛔ تسجيل المستخدمين الجدد مغلق مؤقتاً.',
            'ru' => '⛔ Регистрация новых пользователей временно закрыта.',
            'zh' => '⛔ 暂时关闭新用户注册。',
        ],
        'merge_otp' => [
            'fa' => "🔗 <b>کد انتقال/ادغام حساب شما:</b>\n<code>/merge {code}</code>\n\nاین کد تا ۱۵ دقیقه معتبر است. از حساب تلگرام جدید خود همین دستور را ارسال کنید تا موجودی، سرویس‌ها و سفارش‌ها منتقل شوند.",
            'en' => "🔗 <b>Your account merge code:</b>\n<code>/merge {code}</code>\n\nValid for 15 minutes. Send this command from your new Telegram account to transfer balance, services, and orders.",
            'ar' => "🔗 <b>كود دمج/نقل حسابك:</b>\n<code>/merge {code}</code>\n\nصالح لمدة 15 دقيقة. أرسل هذا الأمر من حسابك الجديد لنقل الرصيد والخدمات والطلبات.",
            'ru' => "🔗 <b>Код переноса/слияния аккаунта:</b>\n<code>/merge {code}</code>\n\nДействует 15 минут. Отправьте эту команду с нового аккаунта Telegram для переноса баланса, сервисов и заказов.",
            'zh' => "🔗 <b>您的账号合并码：</b>\n<code>/merge {code}</code>\n\n15分钟内有效。请在新 Telegram 账号发送此命令以转移余额、服务和订单。",
        ],
        'merge_ok' => [
            'fa' => "✅ ادغام حساب با موفقیت انجام شد!\n💰 موجودی منتقل‌شده: <b>{balance}</b>\n📦 سرویس‌ها: <b>{invoices}</b> | سفارش‌ها: <b>{orders}</b>",
            'en' => "✅ Account merge completed!\n💰 Transferred balance: <b>{balance}</b>\n📦 Services: <b>{invoices}</b> | Orders: <b>{orders}</b>",
            'ar' => "✅ تم دمج الحساب بنجاح!\n💰 الرصيد المنقول: <b>{balance}</b>\n📦 الخدمات: <b>{invoices}</b> | الطلبات: <b>{orders}</b>",
            'ru' => "✅ Слияние аккаунта выполнено!\n💰 Перенесённый баланс: <b>{balance}</b>\n📦 Сервисы: <b>{invoices}</b> | Заказы: <b>{orders}</b>",
            'zh' => "✅ 账号合并成功！\n💰 已转移余额：<b>{balance}</b>\n📦 服务：<b>{invoices}</b> | 订单：<b>{orders}</b>",
        ],
        'merge_bad' => [
            'fa' => '❌ کد ادغام نامعتبر یا منقضی شده است.',
            'en' => '❌ Invalid or expired merge code.',
            'ar' => '❌ كود الدمج غير صالح أو منتهي الصلاحية.',
            'ru' => '❌ Неверный или просроченный код слияния.',
            'zh' => '❌ 合并码无效或已过期。',
        ],
        'autorenew_on' => [
            'fa' => '✅ تمدید خودکار از کیف‌پول برای این سرویس فعال شد.',
            'en' => '✅ Auto-renew from wallet has been enabled for this service.',
            'ar' => '✅ تم تفعيل التجديد التلقائي من المحفظة لهذه الخدمة.',
            'ru' => '✅ Автопродление с кошелька для этого сервиса включено.',
            'zh' => '✅ 已为此服务开启钱包自动续费。',
        ],
        'autorenew_off' => [
            'fa' => '⏸ تمدید خودکار برای این سرویس غیرفعال شد.',
            'en' => '⏸ Auto-renew has been disabled for this service.',
            'ar' => '⏸ تم إيقاف التجديد التلقائي لهذه الخدمة.',
            'ru' => '⏸ Автопродление для этого сервиса отключено.',
            'zh' => '⏸ 已关闭此服务的自动续费。',
        ],
        'gw_waitlist_ok' => [
            'fa' => '🔔 شما در لیست انتظار این درگاه ثبت شدید. به‌محض فعال‌شدن دوباره به شما اطلاع می‌دهیم.',
            'en' => '🔔 You have joined the waitlist for this gateway. We will notify you once it is back online.',
            'ar' => '🔔 تم تسجيلك في قائمة الانتظار لهذه البوابة. سنبلغك فور عودتها للعمل.',
            'ru' => '🔔 Вы добавлены в список ожидания этого шлюза. Мы уведомим вас, когда он снова заработает.',
            'zh' => '🔔 您已加入该支付通道等待列表，恢复后将立即通知您。',
        ],
        'reseller_ok' => [
            'fa' => '✅ درخواست نمایندگی شما با موفقیت ثبت شد. تیم مدیریت پس از بررسی به شما اطلاع می‌دهد.',
            'en' => '✅ Your reseller application has been submitted. Our team will review it and notify you here.',
            'ar' => '✅ تم إرسال طلب الوكالة بنجاح. سيتم إعلامك بعد المراجعة.',
            'ru' => '✅ Ваша заявка на статус реселлера отправлена. Мы уведомим вас после проверки.',
            'zh' => '✅ 您的代理申请已提交，审核通过后会在此通知您。',
        ],
        'refund_inactive' => [
            'fa' => '❌ این سرویس فعال نیست یا متعلق به شما نمی‌باشد.',
            'en' => '❌ This service is not active or does not belong to you.',
            'ar' => '❌ هذه الخدمة غير نشطة أو لا تخص حسابك.',
            'ru' => '❌ Этот сервис неактивен или не принадлежит вам.',
            'zh' => '❌ 该服务未激活或不属于您。',
        ],
        'refund_confirm_btn' => [
            'fa' => '✅ بله، ارسال درخواست حذف و بازگشت وجه',
            'en' => '✅ Yes, submit delete & refund request',
            'ar' => '✅ نعم، إرسال طلب الحذف والاسترداد',
            'ru' => '✅ Да, отправить запрос на удаление и возврат',
            'zh' => '✅ 确认提交删除并退款申请',
        ],
        'refund_cancel_btn' => [
            'fa' => '🔙 انصراف',
            'en' => '🔙 Cancel',
            'ar' => '🔙 إلغاء',
            'ru' => '🔙 Отмена',
            'zh' => '🔙 取消',
        ],
        'refund_confirm_msg' => [
            'fa' => "🗑 <b>درخواست حذف سرویس و بازگشت وجه</b>\n\n🔹 سرویس: <code>{user}</code>\n📦 پلن: {plan}\n💰 مبلغ پرداختی: <b>{price}</b>\n\nآیا مطمئن هستید که درخواست حذف این سرویس و بازگشت وجه برای مدیریت ارسال شود؟",
            'en' => "🗑 <b>Delete Service & Refund Request</b>\n\n🔹 Service: <code>{user}</code>\n📦 Plan: {plan}\n💰 Paid amount: <b>{price}</b>\n\nAre you sure you want to submit a deletion and refund request to support?",
            'ar' => "🗑 <b>طلب حذف الخدمة واسترداد الرصيد</b>\n\n🔹 الخدمة: <code>{user}</code>\n📦 الباقة: {plan}\n💰 المبلغ المدفوع: <b>{price}</b>\n\nهل أنت متأكد من إرسال طلب الحذف والاسترداد للإدارة؟",
            'ru' => "🗑 <b>Запрос на удаление сервиса и возврат</b>\n\n🔹 Сервис: <code>{user}</code>\n📦 Тариф: {plan}\n💰 Оплачено: <b>{price}</b>\n\nВы уверены, что хотите отправить запрос на удаление и возврат?",
            'zh' => "🗑 <b>删除服务与退款申请</b>\n\n🔹 服务：<code>{user}</code>\n📦 套餐：{plan}\n💰 支付金额：<b>{price}</b>\n\n确定要向管理员提交删除并退款申请吗？",
        ],
        'refund_sent' => [
            'fa' => '✅ درخواست حذف و بازگشت وجه سرویس <code>{user}</code> با موفقیت برای مدیریت ارسال شد. نتیجه پس از بررسی به شما اطلاع داده می‌شود.',
            'en' => '✅ Your delete & refund request for <code>{user}</code> has been sent to management. You will be notified once reviewed.',
            'ar' => '✅ تم إرسال طلب حذف واسترداد الخدمة <code>{user}</code> للإدارة بنجاح. سيتم إعلامك بعد المراجعة.',
            'ru' => '✅ Запрос на удаление и возврат для <code>{user}</code> отправлен администратору. Результат придёт после проверки.',
            'zh' => '✅ 服务 <code>{user}</code> 的删除及退款申请已提交，审核完成后会通知您。',
        ],
        'refund_back_services' => [
            'fa' => '🔙 بازگشت به سرویس‌ها',
            'en' => '🔙 Back to Services',
            'ar' => '🔙 العودة للخدمات',
            'ru' => '🔙 Назад к сервисам',
            'zh' => '🔙 返回我的服务',
        ],
        'refund_rejected_user' => [
            'fa' => '❌ درخواست حذف و بازگشت وجه سرویس <code>{user}</code> توسط مدیریت تایید نشد.',
            'en' => '❌ Your delete & refund request for <code>{user}</code> was not approved.',
            'ar' => '❌ لم تتم الموافقة على طلب حذف واسترداد الخدمة <code>{user}</code>.',
            'ru' => '❌ Запрос на удаление и возврат для <code>{user}</code> был отклонён.',
            'zh' => '❌ 您对服务 <code>{user}</code> 的删除及退款申请未获批准。',
        ],
        'refund_done_user' => [
            'fa' => '✅ درخواست حذف سرویس <code>{user}</code> انجام شد.',
            'en' => '✅ Your service <code>{user}</code> has been removed.',
            'ar' => '✅ تم تنفيذ طلب حذف الخدمة <code>{user}</code>.',
            'ru' => '✅ Сервис <code>{user}</code> удалён по вашему запросу.',
            'zh' => '✅ 您的服务 <code>{user}</code> 已按申请删除。',
        ],
        'refund_done_user_amt' => [
            'fa' => "\n💰 مبلغ <b>{amount}</b> به کیف پول شما بازگردانده شد.",
            'en' => "\n💰 <b>{amount}</b> has been refunded to your wallet.",
            'ar' => "\n💰 تمت إعادة مبلغ <b>{amount}</b> إلى محفظتك.",
            'ru' => "\n💰 Сумма <b>{amount}</b> возвращена на ваш кошелёк.",
            'zh' => "\n💰 金额 <b>{amount}</b> 已退回至您的钱包。",
        ],
        'custom_vol_prompt' => [
            'fa' => "🎚 <b>{name}</b>\n\n📌 حجم درخواستی خود را به گیگابایت ارسال کنید.\n🔹 حداقل: <b>{min} GB</b>\n🔹 حداکثر: <b>{max} GB</b>\n⏳ مدت اعتبار: <b>{days}</b>\n💵 قیمت هر گیگابایت: <b>{price}</b>",
            'en' => "🎚 <b>{name}</b>\n\n📌 Send your desired traffic volume in GB.\n🔹 Min: <b>{min} GB</b>\n🔹 Max: <b>{max} GB</b>\n⏳ Duration: <b>{days}</b>\n💵 Price per GB: <b>{price}</b>",
            'ar' => "🎚 <b>{name}</b>\n\n📌 أرسل حجم البيانات المطلوب بالجيجابايت.\n🔹 الحد الأدنى: <b>{min} GB</b>\n🔹 الحد الأقصى: <b>{max} GB</b>\n⏳ المدة: <b>{days}</b>\n💵 السعر لكل جيجابايت: <b>{price}</b>",
            'ru' => "🎚 <b>{name}</b>\n\n📌 Отправьте нужный объём трафика в ГБ.\n🔹 Мин.: <b>{min} GB</b>\n🔹 Макс.: <b>{max} GB</b>\n⏳ Срок: <b>{days}</b>\n💵 Цена за ГБ: <b>{price}</b>",
            'zh' => "🎚 <b>{name}</b>\n\n📌 请发送您需要的流量大小 (GB)。\n🔹 最小：<b>{min} GB</b>\n🔹 最大：<b>{max} GB</b>\n⏳ 有效期：<b>{days}</b>\n💵 每 GB 单价：<b>{price}</b>",
        ],
        'custom_vol_range_err' => [
            'fa' => '⚠️ حجم واردشده باید بین <b>{min}</b> تا <b>{max}</b> گیگابایت باشد.',
            'en' => '⚠️ Volume must be between <b>{min}</b> and <b>{max}</b> GB.',
            'ar' => '⚠️ يجب أن يكون الحجم بين <b>{min}</b> و <b>{max}</b> جيجابايت.',
            'ru' => '⚠️ Объём должен быть от <b>{min}</b> до <b>{max}</b> ГБ.',
            'zh' => '⚠️ 流量大小必须在 <b>{min}</b> 至 <b>{max}</b> GB 之间。',
        ],
        'per_gb_label' => [
            'fa' => 'هر گیگ',
            'en' => 'per GB',
            'ar' => 'لكل GB',
            'ru' => 'за ГБ',
            'zh' => '每GB',
        ],
        'cat_no_discount' => [
            'fa' => '⛔ استفاده از کد تخفیف برای این دسته‌بندی مجاز نیست.',
            'en' => '⛔ Discount codes are not allowed for this category.',
            'ar' => '⛔ أكواد الخصم غير مسموحة لهذه الفئة.',
            'ru' => '⛔ Промокоды не действуют для этой категории.',
            'zh' => '⛔ 该分类不支持使用优惠码。',
        ],
        'admin_shop_mgr_btn' => [
            'fa' => '🏪 مدیریت فروشگاه',
            'en' => '🏪 Shop Manager',
            'ar' => '🏪 إدارة المتجر',
            'ru' => '🏪 Управление магазином',
            'zh' => '🏪 商城管理',
        ],
        'gift_detected' => [
            'fa' => "🎁 کد هدیه اشتراک شناسایی شد: <code>{code}</code>\nبرای فعال‌سازی، کد را با دستور <code>/redeemgift {code}</code> ارسال کنید.",
            'en' => "🎁 Gift subscription code detected: <code>{code}</code>\nSend <code>/redeemgift {code}</code> to redeem it.",
            'ar' => "🎁 تم اكتشاف كود اشتراك هدية: <code>{code}</code>\nأرسل <code>/redeemgift {code}</code> لتفعيله.",
            'ru' => "🎁 Обнаружен подарочный код подписки: <code>{code}</code>\nОтправьте <code>/redeemgift {code}</code> для активации.",
            'zh' => "🎁 检测到礼品订阅码：<code>{code}</code>\n请发送 <code>/redeemgift {code}</code> 进行兑换。",
        ],
        'custom_vol_tag' => [
            'fa' => '🎛 حجم دلخواه',
            'en' => '🎛 Custom Volume',
            'ar' => '🎛 حجم مخصص',
            'ru' => '🎛 Свой объём',
            'zh' => '🎛 自定义流量',
        ],
        'paysupport_default' => [
            'fa' => '💬 برای پیگیری تراکنش‌ها و پشتیبانی پرداخت، شناسه سفارش یا رسید خود را به بخش پشتیبانی ارسال کنید.',
            'en' => '💬 For payment tracking and billing support, send your order ID or receipt to support.',
            'ar' => '💬 لمتابعة المدفوعات ودعم الفواتير، أرسل رقم الطلب أو الإيصال إلى الدعم الفني.',
            'ru' => '💬 Для проверки платежей отправьте номер заказа или чек в поддержку.',
            'zh' => '💬 如需查询支付记录或账单支持，请将订单号或付款凭证发送给客服。',
        ],
        'alt_sub_link' => [
            'fa' => '🌐 <b>لینک جایگزین (دامنه دوم):</b>',
            'en' => '🌐 <b>Backup Link (Secondary Domain):</b>',
            'ar' => '🌐 <b>رابط بديل (النطاق الثاني):</b>',
            'ru' => '🌐 <b>Резервная ссылка (второй домен):</b>',
            'zh' => '🌐 <b>备用订阅链接（第二域名）：</b>',
        ],
        'tetrapay_bot_btn' => [
            'fa' => '🤖 پرداخت در ربات تتراپی',
            'en' => '🤖 Pay via TetraPay Bot',
            'ar' => '🤖 الدفع عبر بوت تترابي',
            'ru' => '🤖 Оплатить в боте TetraPay',
            'zh' => '🤖 通过 TetraPay 机器人支付',
        ],
        'onboard_nudge_msg' => [
            'fa' => "👋 سلام! متوجه شدیم بیش از ۲ ساعت از خرید سرویس <code>{user}</code> گذشته اما هنوز به آن متصل نشده‌اید.\n\nاگر در وارد کردن لینک اشتراک یا انتخاب اپلیکیشن نیاز به راهنمایی دارید، از منوی «آموزش اتصال» استفاده کنید یا به پشتیبانی پیام دهید.",
            'en' => "👋 Hi! We noticed it has been over 2 hours since you purchased service <code>{user}</code> and you haven't connected yet.\n\nIf you need help importing your subscription link or choosing an app, check the Setup Guide or message support.",
            'ar' => "👋 مرحباً! لاحظنا مرور أكثر من ساعتين على شراء الخدمة <code>{user}</code> ولم تتصل بها بعد.\n\nإذا كنت بحاجة لمساعدة في إضافة رابط الاشتراك أو اختيار التطبيق، استخدم قسم الشروحات أو تواصل مع الدعم.",
            'ru' => "👋 Привет! Прошло более 2 часов с покупки сервиса <code>{user}</code>, но вы ещё не подключились.\n\nЕсли нужна помощь с добавлением ссылки или выбором приложения — откройте «Обучение» или напишите в поддержку.",
            'zh' => "👋 您好！您购买服务 <code>{user}</code> 已超过 2 小时但尚未连接。\n\n如需导入订阅链接或选择客户端帮助，请查看「使用教程」或联系客服。",
        ],
        'onboard_nudge_btn' => [
            'fa' => '⚙️ مشاهده تنظیمات و لینک سرویس',
            'en' => '⚙️ Open Service Settings & Link',
            'ar' => '⚙️ فتح إعدادات ورابط الخدمة',
            'ru' => '⚙️ Открыть настройки сервиса',
            'zh' => '⚙️ 查看服务设置与订阅链接',
        ],
        'order_tracking_line' => [
            'fa' => "\n🧾 کد پیگیری سفارش: <code>{code}</code>",
            'en' => "\n🧾 Order Tracking ID: <code>{code}</code>",
            'ar' => "\n🧾 رمز تتبع الطلب: <code>{code}</code>",
            'ru' => "\n🧾 Код заказа: <code>{code}</code>",
            'zh' => "\n🧾 订单追踪码：<code>{code}</code>",
        ],
    ];
    $txt = $dict[$key][$l] ?? $dict[$key]['fa'] ?? $key;
    foreach ($vars as $vk => $vv) {
        $txt = str_replace('{' . $vk . '}', (string) $vv, $txt);
    }
    return $txt;
}
