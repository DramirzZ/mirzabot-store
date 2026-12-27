<?php
declare(strict_types=1);

/**
 * User-Facing Bot Hub (5-Lang)
 * Exposes Country Outage Radar, Live Panel Health, Last Connected Devices Telemetry,
 * "Not My Device" Panic Subscription Reset, Auto-Renew Toggle, Account Merge OTP, and Gift Hub.
 */

function user_hub_lang(?string $lang): string
{
    $l = strtolower(trim((string) $lang));
    return in_array($l, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $l : 'fa';
}

function user_hub_texts(string $lang = 'fa'): array
{
    $l = user_hub_lang($lang);
    $dict = [
        'fa' => [
            'main_btn'       => '📡 وضعیت اینترنت و ابزارها',
            'hub_title'      => "🛡 <b>مرکز وضعیت و ابزارهای هوشمند کاربر</b>\nیکی از گزینه‌های زیر را انتخاب کنید:",
            'btn_radar'      => '📡 رادار اینترنت کشور و سرورها',
            'btn_concierge'  => '✨ مشاور هوشمند انتخاب پلن',
            'btn_merge'      => '🔗 کد ادغام حساب (OTP)',
            'btn_gift'       => '🎁 هدیه اشتراک',
            'btn_paysupport' => '💬 پشتیبانی پرداخت',
            'btn_status_web' => '🌐 مشاهده صفحه وضعیت زنده',
            'btn_refresh'    => '🔄 بروزرسانی',
            'btn_back'       => '🔙 بازگشت',
            'btn_devices'    => '📱 دستگاه‌های متصل',
            'btn_panic'      => '🚨 این دستگاه من نیست (ریست اشتراک)',
            'btn_ar_on'      => '🔄 تمدید خودکار: فعال ✅',
            'btn_ar_off'     => '🔄 تمدید خودکار: خاموش ⏸',
            'dev_line'       => "\n📱 <b>آخرین دستگاه متصل:</b> %s",
            'dev_none'       => 'هنوز اتصالی ثبت نشده',
            'dev_title'      => "📱 <b>گزارش دستگاه‌های متصل به اشتراک <code>%s</code></b>\n\n",
            'dev_empty'      => "هنوز هیچ دستگاهی لینک این اشتراک را دریافت نکرده است.\n",
            'dev_hint'       => "\n⚠️ اگر دستگاه ناشناسی می‌بینید، دکمه زیر را بزنید تا لینک و کلیدهای اتصال شما فوراً تغییر کند و دسترسی دستگاه‌های قبلی قطع شود.",
            'panic_warn'     => "🚨 <b>هشدار امنیتی — ریست اضطراری اشتراک</b>\n\nآیا مطمئن هستید که می‌خواهید اطلاعات اتصال سرویس <code>%s</code> را به‌طور کامل تغییر دهید؟\n\n• لینک اشتراک و کلیدهای قبلی فوراً باطل می‌شوند.\n• دسترسی تمام دستگاه‌های قبلی قطع می‌شود.\n• لینک جدید بلافاصله برای شما ارسال می‌شود.",
            'panic_confirm'  => '✅ بله، لینک و کلیدها فوراً عوض شود',
            'panic_done'     => "✅ <b>امنیت اشتراک بازیابی شد!</b>\nتمام لینک‌ها و کلیدهای قبلی سرویس <code>%s</code> باطل شدند.\n\n🔗 <b>لینک اشتراک جدید شما:</b>\n<code>%s</code>\n\nلطفاً لینک جدید را در برنامه خود وارد کنید.",
            'panic_cooldown' => '⏳ برای جلوگیری از اسپم، هر %d ساعت یک‌بار امکان ریست اضطراری دارید. لطفاً %d دقیقه دیگر تلاش کنید.',
            'panic_err'      => '❌ خطا در ارتباط با سرور برای ریست لینک. لطفاً به پشتیبانی پیام دهید.',
            'radar_head'     => "📡 <b>رادار وضعیت اینترنت کشور و سلامت سرورها</b>\n\n",
            'radar_ir'       => "🌍 <b>وضعیت اینترنت کشور (IR):</b> %s\n",
            'radar_score'    => "📊 <b>شاخص پایداری:</b> %s/100\n",
            'radar_srv'      => "\n🖥 <b>وضعیت زنده سرورهای ما:</b>\n",
            'radar_note'     => "\n💡 اگر اینترنت کشور در وضعیت اختلال است ولی سرورها 🟢 هستند، مشکل از سمت اپراتور اینترنت شماست و سرویس سالم است.",
            'merge_text'     => "🔗 <b>کد یک‌بارمصرف ادغام حساب</b>\n\nکد شما: <code>%s</code>\n⏳ اعتبار: ۱۵ دقیقه\n\nبرای انتقال موجودی و سرویس‌ها به حساب جدیدتان، در حساب مقصد این دستور را بفرستید:\n<code>/merge %s</code>",
            'gift_text'      => "🎁 <b>سیستم هدیه اشتراک</b>\n\nاگر کد هدیه دارید، روی لینک هدیه بزنید یا دستور زیر را ارسال کنید:\n<code>/start gift_کد_هدیه</code>",
        ],
        'en' => [
            'main_btn'       => '📡 Network Radar & Tools',
            'hub_title'      => "🛡 <b>User Status & Smart Tools Hub</b>\nChoose an option below:",
            'btn_radar'      => '📡 Country Radar & Server Health',
            'btn_concierge'  => '✨ Smart Plan Concierge',
            'btn_merge'      => '🔗 Account Merge OTP',
            'btn_gift'       => '🎁 Gift Subscription',
            'btn_paysupport' => '💬 Payment Support',
            'btn_status_web' => '🌐 Open Live Status Page',
            'btn_refresh'    => '🔄 Refresh',
            'btn_back'       => '🔙 Back',
            'btn_devices'    => '📱 Connected Devices',
            'btn_panic'      => '🚨 Not My Device (Reset Sub)',
            'btn_ar_on'      => '🔄 Auto-Renew: ON ✅',
            'btn_ar_off'     => '🔄 Auto-Renew: OFF ⏸',
            'dev_line'       => "\n📱 <b>Last Connected Device:</b> %s",
            'dev_none'       => 'No device recorded yet',
            'dev_title'      => "📱 <b>Recent Devices for <code>%s</code></b>\n\n",
            'dev_empty'      => "No subscription fetches recorded yet.\n",
            'dev_hint'       => "\n⚠️ If you don't recognize a device, tap below to immediately revoke all old links/keys and generate a fresh subscription.",
            'panic_warn'     => "🚨 <b>Security Alert — Emergency Subscription Reset</b>\n\nAre you sure you want to rotate all credentials for <code>%s</code>?\n\n• Old links & UUIDs are revoked immediately.\n• All previous devices are disconnected.\n• A brand-new link will be sent right away.",
            'panic_confirm'  => '✅ Yes, Revoke & Reset Now',
            'panic_done'     => "✅ <b>Subscription Secured!</b>\nAll old links & keys for <code>%s</code> have been revoked.\n\n🔗 <b>Your New Subscription Link:</b>\n<code>%s</code>",
            'panic_cooldown' => '⏳ Emergency reset is limited to once every %dh. Please retry in %d min.',
            'panic_err'      => '❌ Failed to reset link on server. Please contact support.',
            'radar_head'     => "📡 <b>Country Internet Radar & Live Server Health</b>\n\n",
            'radar_ir'       => "🌍 <b>Country Internet (IR):</b> %s\n",
            'radar_score'    => "📊 <b>Stability Score:</b> %s/100\n",
            'radar_srv'      => "\n🖥 <b>Live Server Status:</b>\n",
            'radar_note'     => "\n💡 If country internet shows disruption while servers are 🟢, the issue is on your local ISP.",
            'merge_text'     => "🔗 <b>One-Time Account Merge Code</b>\n\nCode: <code>%s</code>\n⏳ Expires in 15 min\n\nSend this command from your destination Telegram account:\n<code>/merge %s</code>",
            'gift_text'      => "🎁 <b>Gift Subscriptions</b>\n\nTo redeem a gift code, open your gift link or send:\n<code>/start gift_CODE</code>",
        ],
        'ar' => [
            'main_btn'       => '📡 رادار الإنترنت والأدوات',
            'hub_title'      => "🛡 <b>مركز الحالة والأدوات الذكية</b>\nاختر أحد الخيارات:",
            'btn_radar'      => '📡 رادار الإنترنت وحالة الخوادم',
            'btn_concierge'  => '✨ مستشار الباقات الذكي',
            'btn_merge'      => '🔗 كود دمج الحساب (OTP)',
            'btn_gift'       => '🎁 إهداء اشتراك',
            'btn_paysupport' => '💬 دعم الدفع',
            'btn_status_web' => '🌐 صفحة الحالة المباشرة',
            'btn_refresh'    => '🔄 تحديث',
            'btn_back'       => '🔙 رجوع',
            'btn_devices'    => '📱 الأجهزة المتصلة',
            'btn_panic'      => '🚨 هذا ليس جهازي (تغيير الرابط)',
            'btn_ar_on'      => '🔄 التجديد التلقائي: مفعل ✅',
            'btn_ar_off'     => '🔄 التجديد التلقائي: متوقف ⏸',
            'dev_line'       => "\n📱 <b>آخر جهاز متصل:</b> %s",
            'dev_none'       => 'لم يتم تسجيل اتصال بعد',
            'dev_title'      => "📱 <b>الأجهزة المتصلة بالاشتراك <code>%s</code></b>\n\n",
            'dev_empty'      => "لا توجد سجلات اتصال حتى الآن.\n",
            'dev_hint'       => "\n⚠️ إذا رأيت جهازاً غير معروف، اضغط أدناه لتغيير رابط الاشتراك والمفاتيح فوراً.",
            'panic_warn'     => "🚨 <b>تنبيه أمني — إعادة تعيين طارئة</b>\n\nهل تريد تغيير رابط ومفاتيح <code>%s</code> فوراً وقطع اتصال جميع الأجهزة السابقة؟",
            'panic_confirm'  => '✅ نعم، غيّر الرابط والمفاتيح فوراً',
            'panic_done'     => "✅ <b>تم تأمين الاشتراك!</b>\nتم إلغاء الروابط القديمة لـ <code>%s</code>.\n\n🔗 <b>رابطك الجديد:</b>\n<code>%s</code>",
            'panic_cooldown' => '⏳ متاح مرة كل %d ساعة. حاول بعد %d دقيقة.',
            'panic_err'      => '❌ تعذر إعادة التعيين على الخادم. تواصل مع الدعم.',
            'radar_head'     => "📡 <b>رادار الإنترنت وحالة الخوادم المباشرة</b>\n\n",
            'radar_ir'       => "🌍 <b>حالة الإنترنت (IR):</b> %s\n",
            'radar_score'    => "📊 <b>مؤشر الاستقرار:</b> %s/100\n",
            'radar_srv'      => "\n🖥 <b>حالة خوادمنا الآن:</b>\n",
            'radar_note'     => "\n💡 إذا كان الخادم 🟢 مع وجود اضطراب محلي، فالمشكلة من مزود الإنترنت لديك.",
            'merge_text'     => "🔗 <b>كود دمج الحساب لمرة واحدة</b>\n\nالكود: <code>%s</code>\nأرسله من الحساب الجديد:\n<code>/merge %s</code>",
            'gift_text'      => "🎁 <b>اشتراكات الهدايا</b>\nلتفعيل كود هدية أرسل:\n<code>/start gift_CODE</code>",
        ],
        'ru' => [
            'main_btn'       => '📡 Радар сети и инструменты',
            'hub_title'      => "🛡 <b>Центр статуса и умных инструментов</b>\nВыберите действие:",
            'btn_radar'      => '📡 Радар интернета и серверы',
            'btn_concierge'  => '✨ Умный подбор тарифа',
            'btn_merge'      => '🔗 Код слияния аккаунта (OTP)',
            'btn_gift'       => '🎁 Подарочная подписка',
            'btn_paysupport' => '💬 Поддержка оплат',
            'btn_status_web' => '🌐 Открыть статус-страницу',
            'btn_refresh'    => '🔄 Обновить',
            'btn_back'       => '🔙 Назад',
            'btn_devices'    => '📱 Подключённые устройства',
            'btn_panic'      => '🚨 Это не моё устройство (Сброс)',
            'btn_ar_on'      => '🔄 Автопродление: ВКЛ ✅',
            'btn_ar_off'     => '🔄 Автопродление: ВЫКЛ ⏸',
            'dev_line'       => "\n📱 <b>Последнее устройство:</b> %s",
            'dev_none'       => 'Пока нет подключений',
            'dev_title'      => "📱 <b>Устройства подписки <code>%s</code></b>\n\n",
            'dev_empty'      => "Записей о подключениях пока нет.\n",
            'dev_hint'       => "\n⚠️ Если видите чужое устройство — нажмите ниже, чтобы мгновенно сбросить ссылку и ключи.",
            'panic_warn'     => "🚨 <b>Экстренный сброс подписки</b>\n\nСбросить все ключи и ссылку для <code>%s</code> и отключить все прежние устройства?",
            'panic_confirm'  => '✅ Да, сбросить ссылку и ключи',
            'panic_done'     => "✅ <b>Подписка защищена!</b>\nСтарые ключи <code>%s</code> отозваны.\n\n🔗 <b>Новая ссылка:</b>\n<code>%s</code>",
            'panic_cooldown' => '⏳ Сброс доступен раз в %d ч. Повторите через %d мин.',
            'panic_err'      => '❌ Ошибка сброса на сервере. Напишите в поддержку.',
            'radar_head'     => "📡 <b>Радар интернета и статус серверов</b>\n\n",
            'radar_ir'       => "🌍 <b>Статус сети (IR):</b> %s\n",
            'radar_score'    => "📊 <b>Индекс стабильности:</b> %s/100\n",
            'radar_srv'      => "\n🖥 <b>Статус серверов:</b>\n",
            'radar_note'     => "\n💡 Если серверы 🟢, а в стране сбой — проблема на стороне провайдера.",
            'merge_text'     => "🔗 <b>Одноразовый код слияния</b>\n\nКод: <code>%s</code>\nОтправьте с нового аккаунта:\n<code>/merge %s</code>",
            'gift_text'      => "🎁 <b>Подарочные подписки</b>\nДля активации отправьте:\n<code>/start gift_CODE</code>",
        ],
        'zh' => [
            'main_btn'       => '📡 网络雷达与智能工具',
            'hub_title'      => "🛡 <b>用户状态与智能工具中心</b>\n请选择功能：",
            'btn_radar'      => '📡 国家网络雷达与节点状态',
            'btn_concierge'  => '✨ 智能套餐推荐',
            'btn_merge'      => '🔗 账号合并验证码 (OTP)',
            'btn_gift'       => '🎁 礼品订阅',
            'btn_paysupport' => '💬 支付客服',
            'btn_status_web' => '🌐 打开实时状态页',
            'btn_refresh'    => '🔄 刷新',
            'btn_back'       => '🔙 返回',
            'btn_devices'    => '📱 最近连接设备',
            'btn_panic'      => '🚨 不是我的设备（立即重置）',
            'btn_ar_on'      => '🔄 自动续费：已开启 ✅',
            'btn_ar_off'     => '🔄 自动续费：已关闭 ⏸',
            'dev_line'       => "\n📱 <b>最近连接设备：</b> %s",
            'dev_none'       => '暂无设备记录',
            'dev_title'      => "📱 <b>订阅 <code>%s</code> 的最近设备</b>\n\n",
            'dev_empty'      => "暂无订阅拉取记录。\n",
            'dev_hint'       => "\n⚠️ 若发现陌生设备，请点击下方按钮立即重置订阅链接和密钥。",
            'panic_warn'     => "🚨 <b>安全警告 — 紧急重置订阅</b>\n\n确定要立即重置 <code>%s</code> 的所有连接密钥并断开旧设备吗？",
            'panic_confirm'  => '✅ 确认立即重置链接与密钥',
            'panic_done'     => "✅ <b>订阅已重新保护！</b>\n<code>%s</code> 的旧链接已失效。\n\n🔗 <b>新订阅链接：</b>\n<code>%s</code>",
            'panic_cooldown' => '⏳ 每 %d 小时仅可重置一次，请 %d 分钟后再试。',
            'panic_err'      => '❌ 服务器重置失败，请联系客服。',
            'radar_head'     => "📡 <b>国家网络中断雷达与节点实时状态</b>\n\n",
            'radar_ir'       => "🌍 <b>国家网络状态 (IR)：</b> %s\n",
            'radar_score'    => "📊 <b>稳定性评分：</b> %s/100\n",
            'radar_srv'      => "\n🖥 <b>服务器实时健康：</b>\n",
            'radar_note'     => "\n💡 若节点均为 🟢 但本地网络异常，通常为本地运营商波动所致。",
            'merge_text'     => "🔗 <b>一次性账号合并码</b>\n\n合并码：<code>%s</code>\n请在新账号发送：\n<code>/merge %s</code>",
            'gift_text'      => "🎁 <b>礼品订阅</b>\n兑换请发送：\n<code>/start gift_CODE</code>",
        ],
    ];
    return $dict[$l];
}

function user_hub_is_trigger_text(string $text): bool
{
    $t = trim($text);
    if ($t === '/tools' || $t === '/hub') {
        return true;
    }
    foreach (['fa', 'en', 'ar', 'ru', 'zh'] as $l) {
        if ($t === user_hub_texts($l)['main_btn']) {
            return true;
        }
    }
    return false;
}

function user_hub_menu_payload(string $lang = 'fa'): array
{
    $tx = user_hub_texts($lang);
    $on = static fn(string $k): bool => !function_exists('bot_feature_enabled') || bot_feature_enabled($k, true);
    $rows = [];
    if ($on('feature_outage_radar')) {
        $rows[] = [['text' => $tx['btn_radar'], 'callback_data' => 'user_radar_status', 'style' => 'primary']];
    }
    if ($on('feature_concierge')) {
        $rows[] = [['text' => $tx['btn_concierge'], 'callback_data' => 'concierge_start', 'style' => 'success']];
    }
    $scanSlaRow = [];
    if (is_file(__DIR__ . '/DelightI18n.php')) {
        require_once __DIR__ . '/DelightI18n.php';
    }
    if ($on('feature_error_scanner')) {
        $scanSlaRow[] = ['text' => function_exists('delight_t') ? delight_t('btn_scanner', $lang) : '🔎 Instant Error Scanner', 'callback_data' => 'error_scan_start', 'style' => 'primary'];
    }
    if ($on('feature_sla_cert')) {
        $scanSlaRow[] = ['text' => function_exists('delight_t') ? delight_t('btn_sla_cert', $lang) : '🛡 SLA Certificate', 'callback_data' => 'user_sla_cert', 'style' => 'success'];
    }
    if (!empty($scanSlaRow)) {
        $rows[] = $scanSlaRow;
    }
    $pair = [];
    if ($on('feature_account_merge')) {
        $pair[] = ['text' => $tx['btn_merge'], 'callback_data' => 'user_merge_otp', 'style' => 'primary'];
    }
    if ($on('feature_gift_sub')) {
        $pair[] = ['text' => $tx['btn_gift'], 'callback_data' => 'user_gift_hub', 'style' => 'primary'];
    }
    if (!empty($pair)) {
        $rows[] = $pair;
    }
    $rows[] = [['text' => $tx['btn_paysupport'], 'callback_data' => 'user_paysupport', 'style' => 'danger']];
    $rows[] = [['text' => $tx['btn_back'], 'callback_data' => 'backuser', 'style' => 'primary']];

    return [
        'text'     => $tx['hub_title'],
        'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Live Iranian ISP (ASN) & Province outage telemetry via IODA v2 API (5-min cached, curl_multi).
 * Never exposes internal panel names, raw online user counts, or percentages.
 */
function user_hub_live_ir_telemetry(bool $forceRefresh = false): array
{
    $cacheFile = sys_get_temp_dir() . '/mirza_ir_radar_live_v1.json';
    if (!$forceRefresh && is_file($cacheFile)) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && (time() - (int) ($cached['ts'] ?? 0)) < 300) {
            return $cached;
        }
    }

    $now = time();
    $from3h = $now - 10800;
    $from6h = $now - 21600;
    $base = 'https://api.ioda.inetintel.cc.gatech.edu/v2/outages/alerts';
    $urls = [
        'regions'  => "{$base}?entityType=region&relatedTo=country/IR&from={$from6h}&until={$now}&limit=40",
        'mci'      => "{$base}?entityType=asn&entityCode=197207&from={$from3h}&until={$now}&limit=5",
        'irancell' => "{$base}?entityType=asn&entityCode=44244&from={$from3h}&until={$now}&limit=5",
        'rightel'  => "{$base}?entityType=asn&entityCode=57218&from={$from3h}&until={$now}&limit=5",
        'tci'      => "{$base}?entityType=asn&entityCode=58224&from={$from3h}&until={$now}&limit=5",
    ];

    $mh = curl_multi_init();
    $handles = [];
    foreach ($urls as $k => $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: MirzaBotRadar/1.0'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$k] = $ch;
    }
    $running = null;
    do {
        $mrc = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 0.25);
        }
    } while ($running > 0 && $mrc === CURLM_OK);

    $raw = [];
    foreach ($handles as $k => $ch) {
        $body = curl_multi_getcontent($ch);
        $raw[$k] = is_string($body) ? json_decode($body, true) : null;
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    $classifyAlerts = static function ($resp): string {
        $items = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (empty($items)) {
            return 'good';
        }
        $crit = 0;
        foreach ($items as $it) {
            $lvl = strtolower((string) ($it['level'] ?? ''));
            if ($lvl === 'critical') {
                $crit++;
            }
        }
        return $crit > 0 ? 'down' : 'fluct';
    };

    $operators = [
        'mci'      => $classifyAlerts($raw['mci'] ?? null),
        'irancell' => $classifyAlerts($raw['irancell'] ?? null),
        'rightel'  => $classifyAlerts($raw['rightel'] ?? null),
        'tci'      => $classifyAlerts($raw['tci'] ?? null),
    ];

    $provFaMap = [
        'tehran' => 'تهران', 'isfahan' => 'اصفهان', 'esfahan' => 'اصفهان', 'khuzestan' => 'خوزستان',
        'fars' => 'فارس', 'razavi khorasan' => 'خراسان رضوی', 'khorasan-e razavi' => 'خراسان رضوی',
        'north khorasan' => 'خراسان شمالی', 'south khorasan' => 'خراسان جنوبی',
        'east azerbaijan' => 'آذربایجان شرقی', 'west azerbaijan' => 'آذربایجان غربی',
        'mazandaran' => 'مازندران', 'gilan' => 'گیلان', 'alborz' => 'البرز', 'kerman' => 'کرمان',
        'sistan and baluchestan' => 'سیستان و بلوچستان', 'kurdistan' => 'کردستان',
        'kermanshah' => 'کرمانشاه', 'hormozgan' => 'هرمزگان', 'yazd' => 'یزد', 'qom' => 'قم',
        'hamedan' => 'همدان', 'hamadan' => 'همدان', 'lorestan' => 'لرستان', 'markazi' => 'مرکزی',
        'qazvin' => 'قزوین', 'golestan' => 'گلستان', 'ardabil' => 'اردبیل', 'bushehr' => 'بوشهر',
        'zanjan' => 'زنجان', 'semnan' => 'سمنان', 'ilam' => 'ایلام', 'chaharmahal' => 'چهارمحال و بختیاری',
        'kohgiluyeh' => 'کهگیلویه و بویراحمد',
    ];

    $provincesEn = [];
    $provincesFa = [];
    $signalTypes = [];
    $regItems = is_array($raw['regions']['data'] ?? null) ? $raw['regions']['data'] : [];
    foreach ($regItems as $it) {
        $ds = strtolower((string) ($it['datasource'] ?? ''));
        if ($ds !== '') {
            $signalTypes[$ds] = true;
        }
        $eName = trim((string) ($it['entity']['name'] ?? ''));
        if ($eName === '' || stripos($eName, 'invalid region') !== false) {
            continue;
        }
        $low = strtolower($eName);
        $faName = $eName;
        foreach ($provFaMap as $enKey => $faVal) {
            if (str_contains($low, $enKey)) {
                $faName = $faVal;
                break;
            }
        }
        $provincesEn[$eName] = true;
        $provincesFa[$faName] = true;
    }

    $result = [
        'ts'           => $now,
        'operators'    => $operators,
        'provinces_fa' => array_slice(array_keys($provincesFa), 0, 6),
        'provinces_en' => array_slice(array_keys($provincesEn), 0, 6),
        'signals'      => array_keys($signalTypes),
    ];
    @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $result;
}

/**
 * Quick 3-step troubleshooting guide shown from Radar's "Quick Fix" button.
 */
function user_hub_radar_fix_payload(string $lang = 'fa'): array
{
    $l = user_hub_lang($lang);
    $tx = user_hub_texts($l);
    $guides = [
        'fa' => "🛠 <b>راهکار سریع رفع قطعی و کندی اتصال</b>\n\n"
            . "1️⃣ <b>بروزرسانی لینک اشتراک:</b> در اپلیکیشن خود (V2rayNG / Hiddify / Streisand / Happ) دکمه <b>Update Subscription</b> را بزنید تا کانفیگ‌های تازه دریافت شوند.\n\n"
            . "2️⃣ <b>تغییر IP اپراتور:</b> حالت پرواز (Airplane Mode) گوشی را ۱۰ ثانیه روشن و سپس خاموش کنید تا IP جدید از اپراتور بگیرید.\n\n"
            . "3️⃣ <b>تست شبکه جایگزین / DNS:</b> در صورت اختلال موقت روی اینترنت موبایل، روی Wi-Fi تست کنید یا در تنظیمات اپ، DNS را روی <code>1.1.1.1</code> قرار دهید.\n\n"
            . "💬 اگر بعد از این ۳ مرحله هنوز متصل نشدید، از منوی «پشتیبانی» به ما پیام دهید.",
        'en' => "🛠 <b>Quick 3-Step Connection Fix</b>\n\n"
            . "1️⃣ <b>Update Subscription:</b> Tap <b>Update Subscription</b> in your VPN app to fetch fresh configs.\n\n"
            . "2️⃣ <b>Refresh ISP IP:</b> Toggle Airplane Mode ON for 10 seconds, then OFF.\n\n"
            . "3️⃣ <b>Switch Network / DNS:</b> Try Wi-Fi vs mobile data or set DNS to <code>1.1.1.1</code>.\n\n"
            . "💬 Still having trouble? Reach out via Support.",
        'ar' => "🛠 <b>دليل سريع لإصلاح الاتصال (3 خطوات)</b>\n\n"
            . "1️⃣ <b>تحديث الاشتراك:</b> اضغط على تحديث الاشتراك في التطبيق لجلب أحدث الإعدادات.\n\n"
            . "2️⃣ <b>تغيير IP:</b> فعّل وضع الطيران 10 ثوانٍ ثم أوقفه.\n\n"
            . "3️⃣ <b>تغيير الشبكة/DNS:</b> جرّب Wi-Fi أو اضبط DNS على <code>1.1.1.1</code>.",
        'ru' => "🛠 <b>Быстрое решение проблем с подключением</b>\n\n"
            . "1️⃣ <b>Обновите подписку</b> в приложении VPN.\n"
            . "2️⃣ <b>Включите авиарежим</b> на 10 секунд и выключите.\n"
            . "3️⃣ <b>Попробуйте Wi-Fi</b> или DNS <code>1.1.1.1</code>.",
        'zh' => "🛠 <b>快速连接排障（3步）</b>\n\n"
            . "1️⃣ 在客户端点击<b>更新订阅</b>获取最新节点。\n"
            . "2️⃣ 开启<b>飞行模式</b> 10 秒后关闭以刷新运营商 IP。\n"
            . "3️⃣ 切换 Wi-Fi / 流量或将 DNS 设为 <code>1.1.1.1</code>。",
    ];
    $kb = [
        [['text' => $tx['btn_back'], 'callback_data' => 'user_radar_status', 'style' => 'primary']],
    ];
    return [
        'text'     => $guides[$l] ?? $guides['fa'],
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Country Outage Radar + Live Operator & Province Status (strictly privacy-safe).
 */
function user_hub_radar_payload(PDO $pdo, string $lang = 'fa', string $statusBaseUrl = '', bool $forceRefresh = false): array
{
    $l = user_hub_lang($lang);
    $tx = user_hub_texts($l);

    $radarStatus = 'unknown';
    if (is_file(__DIR__ . '/../panels/OutageRadar.php')) {
        try {
            require_once __DIR__ . '/../panels/OutageRadar.php';
            $r = radar_cross_reference($pdo, 'IR', $l);
            $radarStatus = (string) ($r['status'] ?? 'unknown');
        } catch (Throwable $e) {
        }
    }

    $upCnt = 0;
    $degCnt = 0;
    $downCnt = 0;
    if (is_file(__DIR__ . '/NodeHealthGuard.php')) {
        require_once __DIR__ . '/NodeHealthGuard.php';
        $healthMap = node_health_badge_map($pdo);
        foreach ($healthMap['by_id'] as $h) {
            $st = (string) ($h['status'] ?? 'unknown');
            if ($st === 'up') {
                $upCnt++;
            } elseif ($st === 'degraded') {
                $degCnt++;
            } elseif ($st === 'down') {
                $downCnt++;
            }
        }
    }
    $tot = $upCnt + $degCnt + $downCnt;
    if ($tot === 0) {
        $svcBand = 'unknown';
    } elseif ($downCnt === $tot || ($upCnt === 0 && $downCnt > 0)) {
        $svcBand = 'down';
    } elseif ($downCnt > 0 || $degCnt > 0 || $radarStatus === 'major_outage') {
        $svcBand = 'fluct';
    } else {
        $svcBand = 'good';
    }

    $liveIr = user_hub_live_ir_telemetry($forceRefresh);
    $ops = $liveIr['operators'] ?? [];
    $opHasDown = in_array('down', $ops, true);
    $opHasFluct = in_array('fluct', $ops, true);
    if ($radarStatus === 'unknown') {
        $radarStatus = $opHasDown ? 'major_outage' : ($opHasFluct ? 'degraded' : 'normal');
    }

    $bandText = [
        'fa' => [
            'svc_good'    => '🟢 وضعیت اتصال اشتراک: <b>مناسب و پایدار</b>',
            'svc_fluct'   => '🟡 وضعیت اتصال اشتراک: <b>نوسان خفیف در برخی اپراتورها</b>',
            'svc_down'    => '🔴 وضعیت اتصال اشتراک: <b>اختلال موقت — در حال بررسی</b>',
            'svc_unknown' => '⚪ وضعیت اتصال اشتراک: <b>در حال سنجش</b>',
            'net_good'    => '🟢 اینترنت کشور (ایران): <b>عادی و پایدار</b>',
            'net_fluct'   => '🟡 اینترنت کشور (ایران): <b>نوسان و افت کیفیت</b>',
            'net_down'    => '🔴 اینترنت کشور (ایران): <b>اختلال گسترده</b>',
            'net_unknown' => '⚪ اینترنت کشور (ایران): <b>در حال سنجش</b>',
            'isp_head'    => "\n📶 <b>وضعیت زنده اپراتورها:</b>\n",
            'isp_names'   => ['mci' => 'همراه اول', 'irancell' => 'ایرانسل', 'rightel' => 'رایتل', 'tci' => 'مخابرات (ثابت)'],
            'isp_st'      => ['good' => '🟢 پایدار', 'fluct' => '🟡 نوسان', 'down' => '🔴 اختلال'],
            'prov_head'   => "\n🗺 <b>استان‌های با اختلال ثبت‌شده (۶ ساعت اخیر):</b>\n",
            'prov_none'   => '✅ در حال حاضر اختلال متمرکز استانی ثبت نشده است.',
            'tip_good'    => "\n💡 <b>پیشنهاد اتصال:</b> وضعیت شبکه عادی است؛ در صورت کندی لینک اشتراک را یک‌بار آپدیت کنید.",
            'tip_warn'    => "\n💡 <b>پیشنهاد اتصال:</b> نوسان اینترنت محلی مشاهده می‌شود؛ حالت پرواز را ۱۰ ثانیه روشن/خاموش کرده و لینک اشتراک را بروزرسانی کنید.",
            'updated'     => "\n🕒 آخرین سنجش زنده: ",
            'btn_fix'     => '🛠 راهکار سریع رفع قطعی',
        ],
        'en' => [
            'svc_good'    => '🟢 Service Connection: <b>Healthy & Stable</b>',
            'svc_fluct'   => '🟡 Service Connection: <b>Minor ISP Fluctuations</b>',
            'svc_down'    => '🔴 Service Connection: <b>Temporary Disruption</b>',
            'svc_unknown' => '⚪ Service Connection: <b>Checking</b>',
            'net_good'    => '🟢 National Internet (IR): <b>Normal</b>',
            'net_fluct'   => '🟡 National Internet (IR): <b>Partial Degradation</b>',
            'net_down'    => '🔴 National Internet (IR): <b>Widespread Disruption</b>',
            'net_unknown' => '⚪ National Internet (IR): <b>Checking</b>',
            'isp_head'    => "\n📶 <b>Live Major Operators:</b>\n",
            'isp_names'   => ['mci' => 'MCI (Hamrah Aval)', 'irancell' => 'MTN Irancell', 'rightel' => 'Rightel', 'tci' => 'TCI (Fixed/ADSL)'],
            'isp_st'      => ['good' => '🟢 Stable', 'fluct' => '🟡 Fluctuating', 'down' => '🔴 Disrupted'],
            'prov_head'   => "\n🗺 <b>Provinces with Detected Disruption (6h):</b>\n",
            'prov_none'   => '✅ No concentrated provincial outages detected right now.',
            'tip_good'    => "\n💡 <b>Tip:</b> Conditions look normal. Update your subscription link if speeds feel slow.",
            'tip_warn'    => "\n💡 <b>Tip:</b> Local ISP instability detected. Toggle Airplane Mode for 10s and refresh your subscription.",
            'updated'     => "\n🕒 Last live check: ",
            'btn_fix'     => '🛠 Quick Connection Fix',
        ],
        'ar' => [
            'svc_good'    => '🟢 حالة الاشتراك: <b>مستقرة ومناسبة</b>',
            'svc_fluct'   => '🟡 حالة الاشتراك: <b>تذبذب بسيط لدى بعض المزودين</b>',
            'svc_down'    => '🔴 حالة الاشتراك: <b>اضطراب مؤقت</b>',
            'svc_unknown' => '⚪ حالة الاشتراك: <b>جارٍ الفحص</b>',
            'net_good'    => '🟢 الإنترنت العام (IR): <b>طبيعي ومستقر</b>',
            'net_fluct'   => '🟡 الإنترنت العام (IR): <b>تراجع جزئي</b>',
            'net_down'    => '🔴 الإنترنت العام (IR): <b>انقطاع واسع</b>',
            'net_unknown' => '⚪ الإنترنت العام (IR): <b>جارٍ الفحص</b>',
            'isp_head'    => "\n📶 <b>حالة المشغلين الرئيسيين:</b>\n",
            'isp_names'   => ['mci' => 'MCI', 'irancell' => 'Irancell', 'rightel' => 'Rightel', 'tci' => 'TCI'],
            'isp_st'      => ['good' => '🟢 مستقر', 'fluct' => '🟡 متذبذب', 'down' => '🔴 اضطراب'],
            'prov_head'   => "\n🗺 <b>المحافظات المتأثرة (آخر 6 ساعات):</b>\n",
            'prov_none'   => '✅ لا توجد انقطاعات إقليمية مسجلة حالياً.',
            'tip_good'    => "\n💡 <b>نصيحة:</b> الشبكة مستقرة، قم بتحديث رابط الاشتراك عند الحاجة.",
            'tip_warn'    => "\n💡 <b>نصيحة:</b> فعّل وضع الطيران 10 ثوانٍ ثم حدّث رابط الاشتراك.",
            'updated'     => "\n🕒 آخر فحص مباشر: ",
            'btn_fix'     => '🛠 حل سريع للاتصال',
        ],
        'ru' => [
            'svc_good'    => '🟢 Подключение: <b>Стабильно</b>',
            'svc_fluct'   => '🟡 Подключение: <b>Небольшие колебания</b>',
            'svc_down'    => '🔴 Подключение: <b>Временный сбой</b>',
            'svc_unknown' => '⚪ Подключение: <b>Проверка</b>',
            'net_good'    => '🟢 Сеть (IR): <b>Нормально</b>',
            'net_fluct'   => '🟡 Сеть (IR): <b>Снижение качества</b>',
            'net_down'    => '🔴 Сеть (IR): <b>Масштабный сбой</b>',
            'net_unknown' => '⚪ Сеть (IR): <b>Проверка</b>',
            'isp_head'    => "\n📶 <b>Статус операторов:</b>\n",
            'isp_names'   => ['mci' => 'MCI', 'irancell' => 'Irancell', 'rightel' => 'Rightel', 'tci' => 'TCI'],
            'isp_st'      => ['good' => '🟢 Стабильно', 'fluct' => '🟡 Колебания', 'down' => '🔴 Сбой'],
            'prov_head'   => "\n🗺 <b>Регионы со сбоями (6 ч):</b>\n",
            'prov_none'   => '✅ Локальных региональных сбоев не зафиксировано.',
            'tip_good'    => "\n💡 <b>Совет:</b> Сеть работает штатно. При замедлении обновите подписку.",
            'tip_warn'    => "\n💡 <b>Совет:</b> Включите авиарежим на 10 сек. и обновите ссылку подписки.",
            'updated'     => "\n🕒 Последняя проверка: ",
            'btn_fix'     => '🛠 Быстрое решение',
        ],
        'zh' => [
            'svc_good'    => '🟢 订阅连接：<b>稳定良好</b>',
            'svc_fluct'   => '🟡 订阅连接：<b>部分运营商轻微波动</b>',
            'svc_down'    => '🔴 订阅连接：<b>暂时中断</b>',
            'svc_unknown' => '⚪ 订阅连接：<b>检测中</b>',
            'net_good'    => '🟢 国家网络 (IR)：<b>正常</b>',
            'net_fluct'   => '🟡 国家网络 (IR)：<b>局部波动</b>',
            'net_down'    => '🔴 国家网络 (IR)：<b>大范围中断</b>',
            'net_unknown' => '⚪ 国家网络 (IR)：<b>检测中</b>',
            'isp_head'    => "\n📶 <b>主要运营商实时状态：</b>\n",
            'isp_names'   => ['mci' => 'MCI', 'irancell' => 'Irancell', 'rightel' => 'Rightel', 'tci' => 'TCI'],
            'isp_st'      => ['good' => '🟢 稳定', 'fluct' => '🟡 波动', 'down' => '🔴 中断'],
            'prov_head'   => "\n🗺 <b>近6小时异常省份：</b>\n",
            'prov_none'   => '✅ 当前未检测到集中性省级中断。',
            'tip_good'    => "\n💡 <b>建议：</b>网络正常，如速度变慢请更新订阅链接。",
            'tip_warn'    => "\n💡 <b>建议：</b>检测到本地运营商波动，请开关飞行模式10秒并刷新订阅。",
            'updated'     => "\n🕒 最近检测：",
            'btn_fix'     => '🛠 快速排障指南',
        ],
    ][$l];

    $netKey = match ($radarStatus) {
        'normal'       => 'net_good',
        'degraded'     => 'net_fluct',
        'major_outage' => 'net_down',
        default        => 'net_unknown',
    };

    $msg = $tx['radar_head'];
    $msg .= $bandText['svc_' . $svcBand] . "\n";
    $msg .= $bandText[$netKey] . "\n";

    $msg .= $bandText['isp_head'];
    foreach (['mci', 'irancell', 'rightel', 'tci'] as $opKey) {
        $stCode = $ops[$opKey] ?? 'good';
        $msg .= "• {$bandText['isp_names'][$opKey]}: <b>{$bandText['isp_st'][$stCode]}</b>\n";
    }

    $provs = ($l === 'fa') ? ($liveIr['provinces_fa'] ?? []) : ($liveIr['provinces_en'] ?? []);
    $msg .= $bandText['prov_head'];
    if (!empty($provs)) {
        $msg .= '⚠️ ' . htmlspecialchars(implode('، ', $provs), ENT_QUOTES, 'UTF-8') . "\n";
    } else {
        $msg .= $bandText['prov_none'] . "\n";
    }

    $msg .= ($opHasDown || $opHasFluct || $radarStatus !== 'normal') ? $bandText['tip_warn'] : $bandText['tip_good'];
    if ((!function_exists('bot_feature_enabled') || bot_feature_enabled('feature_isp_pulse', true)) && is_file(__DIR__ . '/CustomerDelightService.php')) {
        require_once __DIR__ . '/CustomerDelightService.php';
        $msg .= delight_isp_pulse_block($pdo, $l);
    }
    $tehranTime = (new DateTimeImmutable('@' . (int) ($liveIr['ts'] ?? time())))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('H:i');
    $msg .= $bandText['updated'] . "<code>{$tehranTime}</code>";

    $supHintMap = [
        'fa' => "\n\n💬 اگر قطعی یا مشکل اتصال دارید، از طریق دکمه زیر به پشتیبانی پیام دهید.",
        'en' => "\n\n💬 Experiencing an outage or connection issue? Message support using the button below.",
        'ar' => "\n\n💬 إذا كنت تواجه انقطاعاً أو مشكلة في الاتصال، راسل الدعم عبر الزر أدناه.",
        'ru' => "\n\n💬 Есть перебои или проблемы с подключением? Напишите в поддержку по кнопке ниже.",
        'zh' => "\n\n💬 如遇断线或连接问题，请点击下方按钮联系客服。",
    ];
    $supBtnMap = [
        'fa' => '💬 پیام به پشتیبانی',
        'en' => '💬 Contact Support',
        'ar' => '💬 تواصل مع الدعم',
        'ru' => '💬 Написать в поддержку',
        'zh' => '💬 联系客服',
    ];
    $msg .= $supHintMap[$l] ?? $supHintMap['fa'];

    $kb = [];
    $publicUrl = trim($statusBaseUrl);
    if ($publicUrl === '' && function_exists('config_get')) {
        $publicUrl = trim((string) config_get('setting', 'public_status_url', ''));
    }
    if ($publicUrl !== '' && preg_match('#^https?://#i', $publicUrl)) {
        $sep = str_contains($publicUrl, '?') ? '&' : '?';
        $kb[] = [['text' => $tx['btn_status_web'], 'url' => rtrim($publicUrl, '/') . $sep . 'lang=' . $l, 'style' => 'success']];
    }
    $kb[] = [['text' => $bandText['btn_fix'], 'callback_data' => 'user_radar_fix', 'style' => 'primary']];
    if (!function_exists('bot_feature_enabled') || bot_feature_enabled('feature_isp_pulse', true)) {
        if (is_file(__DIR__ . '/DelightI18n.php')) {
            require_once __DIR__ . '/DelightI18n.php';
        }
        $pulseBtnLbl = function_exists('delight_t') ? delight_t('btn_isp_report', $l) : '💓 Report My ISP Pulse';
        $kb[] = [['text' => $pulseBtnLbl, 'callback_data' => 'isppulse_start', 'style' => 'primary']];
    }
    $supId = function_exists('config_get') ? ltrim(trim((string) config_get('setting', 'id_support', '')), '@') : '';
    if ($supId !== '') {
        $kb[] = [['text' => $supBtnMap[$l] ?? $supBtnMap['fa'], 'url' => 'https://t.me/' . $supId, 'style' => 'success']];
    } else {
        $kb[] = [['text' => $supBtnMap[$l] ?? $supBtnMap['fa'], 'callback_data' => 'support', 'style' => 'success']];
    }
    $kb[] = [
        ['text' => $tx['btn_refresh'], 'callback_data' => 'user_radar_refresh', 'style' => 'primary'],
        ['text' => $tx['btn_back'], 'callback_data' => 'user_smart_hub', 'style' => 'danger'],
    ];

    return [
        'text'     => $msg,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Compact 1-line summary of the latest connected device for the service info card.
 */
function user_hub_last_device_line(PDO $pdo, string $username, array $panelUserOut = [], string $lang = 'fa'): string
{
    $tx = user_hub_texts($lang);
    $desc = '';
    try {
        $stmt = $pdo->prepare("SELECT client_app, client_version, os_class, isp_label, last_fetch_at FROM sub_fetch_telemetry WHERE username = ? ORDER BY last_fetch_at DESC LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $app = trim((string) $row['client_app'] . ' ' . (string) $row['client_version']);
            $meta = array_filter([(string) $row['os_class'], (string) ($row['isp_label'] ?? '')], static fn($v) => $v !== '' && $v !== 'unknown');
            $when = !empty($row['last_fetch_at']) ? date('m/d H:i', strtotime((string) $row['last_fetch_at'])) : '';
            $desc = htmlspecialchars($app . (!empty($meta) ? ' (' . implode(' · ', $meta) . ')' : '') . ($when !== '' ? " · {$when}" : ''), ENT_QUOTES, 'UTF-8');
        }
    } catch (Throwable $e) {
    }

    if ($desc === '' && !empty($panelUserOut['sub_last_user_agent'])) {
        $desc = htmlspecialchars(mb_substr((string) $panelUserOut['sub_last_user_agent'], 0, 48), ENT_QUOTES, 'UTF-8');
    }

    if ($desc === '') {
        $desc = $tx['dev_none'];
    }

    return sprintf($tx['dev_line'], $desc);
}

/**
 * Full device telemetry view for a specific subscription + Panic Reset button.
 */
function user_hub_devices_payload(PDO $pdo, array $invoice, string $lang = 'fa'): array
{
    $l = in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $lang : 'fa';
    $tx = user_hub_texts($l);
    $username = (string) ($invoice['username'] ?? '');
    $invId = (string) ($invoice['id_invoice'] ?? '');
    $msg = sprintf($tx['dev_title'], htmlspecialchars($username, ENT_QUOTES, 'UTF-8'));

    $rows = [];
    try {
        $stmt = $pdo->prepare("SELECT client_app, client_version, os_class, isp_label, fetch_count, last_fetch_at FROM sub_fetch_telemetry WHERE username = ? ORDER BY last_fetch_at DESC LIMIT 6");
        $stmt->execute([$username]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
    }

    if (empty($rows)) {
        // Fallback to live panel API telemetry (sub_last_user_agent, online_at, sub_updated_at, peer_ips)
        $panelLines = [];
        try {
            global $ManagePanel;
            $loc = (string) ($invoice['Service_location'] ?? '');
            if ($loc !== '' && $username !== '' && isset($ManagePanel) && is_object($ManagePanel) && method_exists($ManagePanel, 'DataUser')) {
                $pOut = $ManagePanel->DataUser($loc, $username);
                if (is_array($pOut) && (($pOut['status'] ?? '') !== 'Unsuccessful')) {
                    $ua = trim((string) ($pOut['sub_last_user_agent'] ?? ''));
                    if ($ua !== '') {
                        $osGuess = '';
                        $ual = strtolower($ua);
                        if (str_contains($ual, 'v2rayng') || str_contains($ual, 'android') || str_contains($ual, 'nekobox') || str_contains($ual, 'mahsa')) {
                            $osGuess = 'Android';
                        } elseif (str_contains($ual, 'streisand') || str_contains($ual, 'v2box') || str_contains($ual, 'shadowrocket') || str_contains($ual, 'foxray') || str_contains($ual, 'ios') || str_contains($ual, 'iphone')) {
                            $osGuess = 'iOS';
                        } elseif (str_contains($ual, 'v2rayn') || str_contains($ual, 'windows') || str_contains($ual, 'nekoray')) {
                            $osGuess = 'Windows';
                        } elseif (str_contains($ual, 'clash') || str_contains($ual, 'hiddify') || str_contains($ual, 'happ')) {
                            $osGuess = 'Multi-Platform';
                        }
                        $osPart = $osGuess !== '' ? " ({$osGuess})" : '';
                        $panelLines[] = "📱 <b>" . ($l === 'fa' ? 'اپلیکیشن شناسایی‌شده:' : 'Detected Client:') . "</b> <code>" . htmlspecialchars(mb_substr($ua, 0, 64), ENT_QUOTES, 'UTF-8') . "</code>{$osPart}";
                    }
                    $onlineRaw = (string) ($pOut['online_at'] ?? '');
                    if ($onlineRaw !== '' && $onlineRaw !== 'offline') {
                        if ($onlineRaw === 'online') {
                            $panelLines[] = "🟢 <b>" . ($l === 'fa' ? 'وضعیت اتصال:' : 'Connection:') . "</b> " . ($l === 'fa' ? 'آنلاین' : 'Online');
                        } else {
                            try {
                                $dt = (new DateTimeImmutable($onlineRaw, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'));
                                $diffSec = max(0, time() - $dt->getTimestamp());
                                $liveBadge = ($diffSec <= 180)
                                    ? ($l === 'fa' ? '🟢 آنلاین (هم‌اکنون)' : '🟢 Online (Now)')
                                    : $dt->format('Y-m-d H:i');
                                $panelLines[] = "🕒 <b>" . ($l === 'fa' ? 'آخرین اتصال:' : 'Last Active:') . "</b> <code>{$liveBadge}</code>";
                            } catch (Throwable $e) {
                            }
                        }
                    }
                    $subUpdRaw = (string) ($pOut['sub_updated_at'] ?? '');
                    if ($subUpdRaw !== '') {
                        try {
                            $dtSub = (new DateTimeImmutable($subUpdRaw, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'));
                            $panelLines[] = "🔄 <b>" . ($l === 'fa' ? 'آخرین آپدیت اشتراک:' : 'Last Sub Update:') . "</b> <code>" . $dtSub->format('Y-m-d H:i') . "</code>";
                        } catch (Throwable $e) {
                        }
                    }
                    $peerIps = $pOut['uuid']['wireguard']['peer_ips'] ?? [];
                    if (is_array($peerIps) && !empty($peerIps)) {
                        $panelLines[] = "🌐 <b>IP:</b> <code>" . htmlspecialchars(implode(', ', $peerIps), ENT_QUOTES, 'UTF-8') . "</code>";
                    }
                }
            }
        } catch (Throwable $e) {
        }

        if (!empty($panelLines)) {
            $msg .= implode("\n", $panelLines) . "\n";
        } else {
            $msg .= $tx['dev_empty'];
        }
    } else {
        foreach ($rows as $i => $r) {
            $app = htmlspecialchars(trim((string) $r['client_app'] . ' ' . (string) $r['client_version']), ENT_QUOTES, 'UTF-8');
            $os = htmlspecialchars((string) $r['os_class'], ENT_QUOTES, 'UTF-8');
            $isp = !empty($r['isp_label']) ? (' · ' . htmlspecialchars((string) $r['isp_label'], ENT_QUOTES, 'UTF-8')) : '';
            $ts = !empty($r['last_fetch_at']) ? date('Y-m-d H:i', strtotime((string) $r['last_fetch_at'])) : '—';
            $msg .= ($i + 1) . ". <b>{$app}</b> ({$os}{$isp}) — {$ts} ({$r['fetch_count']}x)\n";
        }
    }

    try {
        $dgStmt = $pdo->prepare("SELECT observed_count, max_allowed, created_at FROM device_guard_events WHERE id_invoice = ? ORDER BY id DESC LIMIT 1");
        $dgStmt->execute([$invId]);
        if ($dg = $dgStmt->fetch(PDO::FETCH_ASSOC)) {
            $msg .= "\n🛡 Device Guard: {$dg['observed_count']}/{$dg['max_allowed']} (" . date('Y-m-d H:i', (int) $dg['created_at']) . ")\n";
        }
    } catch (Throwable $e) {
    }

    $msg .= $tx['dev_hint'];

    $kb = [
        [['text' => $tx['btn_panic'], 'callback_data' => 'panic_reset_' . $invId, 'style' => 'danger']],
        [['text' => $tx['btn_back'], 'callback_data' => 'product_' . $invId, 'style' => 'primary']],
    ];

    return [
        'text'     => $msg,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}
