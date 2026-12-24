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

function user_hub_radar_payload(PDO $pdo, string $lang = 'fa', string $statusBaseUrl = ''): array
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

    // Aggregate panel health internally — NEVER expose panel names, counts, percentages, or latency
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

    $bandText = [
        'fa' => [
            'svc_good'    => '🟢 وضعیت اتصال اشتراک مناسب و پایدار است.',
            'svc_fluct'   => '🟡 اتصال در برخی اپراتورها با نوسان همراه است.',
            'svc_down'    => '🔴 اختلال شدید — اتصال موقتاً قطع یا ناپایدار است.',
            'svc_unknown' => '⚪ در حال بررسی وضعیت اتصال.',
            'net_good'    => '🟢 وضعیت اینترنت کشور عادی و پایدار است.',
            'net_fluct'   => '🟡 افت کیفیت و نوسان در اینترنت کشور مشاهده می‌شود.',
            'net_down'    => '🔴 اختلال گسترده در اینترنت کشور گزارش شده است.',
            'net_unknown' => '⚪ در حال بررسی وضعیت اینترنت کشور.',
        ],
        'en' => [
            'svc_good'    => '🟢 Subscription connection is healthy and stable.',
            'svc_fluct'   => '🟡 Minor connection fluctuations on some ISPs.',
            'svc_down'    => '🔴 Severe disruption — connection is temporarily down.',
            'svc_unknown' => '⚪ Checking connection status.',
            'net_good'    => '🟢 National internet conditions are normal.',
            'net_fluct'   => '🟡 Partial internet degradation detected.',
            'net_down'    => '🔴 Widespread internet disruption detected.',
            'net_unknown' => '⚪ Checking internet status.',
        ],
        'ar' => [
            'svc_good'    => '🟢 حالة اتصال الاشتراك مستقرة ومناسبة.',
            'svc_fluct'   => '🟡 تذبذب بسيط في الاتصال لدى بعض المزودين.',
            'svc_down'    => '🔴 انقطاع أو اضطراب مؤقت في الاتصال.',
            'svc_unknown' => '⚪ جارٍ فحص حالة الاتصال.',
            'net_good'    => '🟢 حالة الإنترنت طبيعية ومستقرة.',
            'net_fluct'   => '🟡 تراجع جزئي في جودة الإنترنت.',
            'net_down'    => '🔴 انقطاع واسع في الإنترنت.',
            'net_unknown' => '⚪ جارٍ فحص حالة الإنترنت.',
        ],
        'ru' => [
            'svc_good'    => '🟢 Подключение стабильно и работает штатно.',
            'svc_fluct'   => '🟡 Небольшие колебания у отдельных провайдеров.',
            'svc_down'    => '🔴 Сбой — соединение временно недоступно.',
            'svc_unknown' => '⚪ Проверка статуса соединения.',
            'net_good'    => '🟢 Сеть работает в обычном режиме.',
            'net_fluct'   => '🟡 Зафиксировано снижение качества сети.',
            'net_down'    => '🔴 Зафиксирован масштабный сбой интернета.',
            'net_unknown' => '⚪ Проверка состояния сети.',
        ],
        'zh' => [
            'svc_good'    => '🟢 订阅连接状态良好且稳定。',
            'svc_fluct'   => '🟡 部分运营商线路存在轻微波动。',
            'svc_down'    => '🔴 严重中断 — 连接暂时不可用。',
            'svc_unknown' => '⚪ 正在检测连接状态。',
            'net_good'    => '🟢 本地网络整体正常。',
            'net_fluct'   => '🟡 检测到局部网络波动。',
            'net_down'    => '🔴 检测到大规模网络中断。',
            'net_unknown' => '⚪ 正在检测网络状态。',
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

    $kb = [];
    $publicUrl = trim($statusBaseUrl);
    if ($publicUrl === '' && function_exists('config_get')) {
        $publicUrl = trim((string) config_get('setting', 'public_status_url', ''));
    }
    if ($publicUrl !== '' && preg_match('#^https?://#i', $publicUrl)) {
        $sep = str_contains($publicUrl, '?') ? '&' : '?';
        $kb[] = [['text' => $tx['btn_status_web'], 'url' => rtrim($publicUrl, '/') . $sep . 'lang=' . $l, 'style' => 'success']];
    }
    $kb[] = [
        ['text' => $tx['btn_refresh'], 'callback_data' => 'user_radar_status', 'style' => 'primary'],
        ['text' => $tx['btn_back'], 'callback_data' => 'user_smart_hub', 'style' => 'primary'],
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
    $tx = user_hub_texts($lang);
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
        $msg .= $tx['dev_empty'];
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
