<?php
declare(strict_types=1);

/**
 * Smart Non-Buyer Conversion & Campaign Attribution Engine
 * Stages:
 *   1.  abandoned_pay  — Unpaid/expired checkout 30m-48h ago (high intent)
 *   2a. test_to_paid   — Took test account >= 1.5h ago & never bought (15% 24h code)
 *   2b. test_to_paid_2 — 24h after test_to_paid & still no buy (20% 24h urgency code)
 *   5a. winback        — Former buyer with expired service >= 1d ago & no active/recent renewal (15% 48h code)
 *   5b. winback_2      — 5d after winback & still no renewal/buy (20% 48h comeback code)
 *   3.  wallet_remind  — Has unused wallet balance & never bought >= 2h after register
 *   4.  first_buy_disc — Received wallet_remind >= 24h ago & still no buy (15% 24h code)
 *   6.  survey_test    — Post-test speed micro-survey
 *   7.  survey_paid    — Post-purchase speed micro-survey
 */

function conversion_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $mig = __DIR__ . '/../db/migrations/037_conversion_engine.php';
    if (is_file($mig)) {
        $fn = require $mig;
        if (is_callable($fn)) {
            try {
                $fn($pdo);
            } catch (Throwable $e) {
            }
        }
    }
    $done = true;
}

/**
 * Active Iran daytime/evening purchasing window (IRST = UTC+3:30):
 *   10:00 - 23:30 (never disturbs users overnight)
 */
function conversion_is_peak_hour_irst(?int $now = null): bool
{
    $ts = ($now ?? time()) + 12600;
    $h = (int) gmdate('G', $ts);
    $m = (int) gmdate('i', $ts);
    $mins = ($h * 60) + $m;
    return ($mins >= 600 && $mins <= 1410);
}

function conversion_enabled(): bool
{
    if (!function_exists('config_get')) {
        return true;
    }
    return config_get('setting', 'conversion_engine_enabled', '1') !== '0';
}

function conversion_min_plan_price(PDO $pdo): int
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $p = (int) $pdo->query("
            SELECT MIN(CAST(p.price_product AS UNSIGNED))
            FROM product p
            WHERE p.status_product != 'disable'
              AND CAST(p.price_product AS UNSIGNED) > 0
              AND CAST(p.Volume_constraint AS UNSIGNED) > 0
              AND (p.Location = '/all' OR EXISTS (SELECT 1 FROM marzban_panel mp WHERE mp.name_panel = p.Location AND mp.status = 'active'))
        ")->fetchColumn();
        $cached = $p > 0 ? $p : 0;
    } catch (Throwable $e) {
        $cached = 0;
    }
    return $cached;
}

/**
 * 5-language dictionary (fa, en, ar, ru, zh) for automated conversion, win-back & survey nudges.
 */
function conversion_t(string $key, ?string $lang = 'fa', array $vars = []): string
{
    $l = strtolower(trim((string) $lang));
    if (!in_array($l, ['fa', 'en', 'ar', 'ru', 'zh'], true)) {
        $l = 'fa';
    }
    static $dict = [
        'abandoned_msg' => [
            'fa' => "سلام رفیق 👋\n\nدیدم سفارشت تا مرحله پرداخت رفته ولی کامل نشده. اگر وسط پرداخت یا کارت‌به‌کارت به مشکلی خوردی بگو سریع برات حلش کنم، یا از دکمه پایین راحت ادامه بده 👇",
            'en' => "Hi there 👋\n\nIt looks like your order reached checkout but wasn't completed. If you ran into any issue during payment, tap Support and we'll help right away — or continue directly below 👇",
            'ar' => "مرحباً 👋\n\nلاحظنا أن طلبك وصل لمرحلة الدفع ولم يكتمل. إذا واجهت أي مشكلة أثناء الدفع تواصل معنا وسنساعدك فوراً، أو أكمل الشراء من الزر بالأسفل 👇",
            'ru' => "Привет 👋\n\nПохоже, ваш заказ дошёл до оплаты, но не был завершён. Если возникла проблема — напишите в поддержку, мы быстро поможем, или продолжите оформление ниже 👇",
            'zh' => "你好 👋\n\n看到您的订单已进入支付步骤但尚未完成。如在支付过程中遇到问题，可点击下方客服按钮获得帮助，或直接继续完成购买 👇",
        ],
        'btn_continue_buy' => [
            'fa' => '🛒 ادامه خرید اشتراک',
            'en' => '🛒 Continue Purchase',
            'ar' => '🛒 متابعة الشراء',
            'ru' => '🛒 Продолжить покупку',
            'zh' => '🛒 继续购买订阅',
        ],
        'btn_support' => [
            'fa' => '💬 پیام به پشتیبانی',
            'en' => '💬 Contact Support',
            'ar' => '💬 تواصل مع الدعم',
            'ru' => '💬 Написать в поддержку',
            'zh' => '💬 联系客服',
        ],
        'test1_bal' => [
            'fa' => "\nتازه <b>{bal} تومان</b> هم هنوز توی کیف‌پولت داری که خودش از مبلغ کم میشه!",
            'en' => "\nPlus you still have <b>{bal}</b> in your wallet balance that will be deducted automatically!",
            'ar' => "\nولديك أيضاً رصيد <b>{bal}</b> في محفظتك يُخصم تلقائياً عند الشراء!",
            'ru' => "\nК тому же у вас на балансе есть <b>{bal}</b> — они спишутся автоматически!",
            'zh' => "\n此外您钱包里还有 <b>{bal}</b> 余额，下单时会自动抵扣！",
        ],
        'test1_code' => [
            'fa' => "\n\n🎁 کد تخفیف اختصاصی <b>{pct}٪</b> (اعتبار ۲۴ ساعته):\n<code>{code}</code>",
            'en' => "\n\n🎁 Personal <b>{pct}%</b> discount code (valid 24h):\n<code>{code}</code>",
            'ar' => "\n\n🎁 كود خصم خاص <b>{pct}%</b> (صالح لـ 24 ساعة):\n<code>{code}</code>",
            'ru' => "\n\n🎁 Персональный промокод <b>{pct}%</b> (действует 24ч):\n<code>{code}</code>",
            'zh' => "\n\n🎁 专属 <b>{pct}%</b> 优惠码（24小时有效）：\n<code>{code}</code>",
        ],
        'test1_msg' => [
            'fa' => "سلام 👋\n\nاکانت تستت روی نتت چطور بود؟ اگر سرعت و وصل‌شدنش اوکی بود، همین الان می‌تونی سرویس اصلی بگیری.{balLine}{codeLine}\n\nبعد از خرید هم یک <b>جعبه پاداش بدون باخت</b> (حجم اضافه، کد تخفیف یا اعتبار) برات باز میشه 🎁\nاگر هم هر مشکلی توی اتصال داشتی دکمه پایین رو بزن سریع کمکت کنیم 👇",
            'en' => "Hi 👋\n\nHow did your free test account perform? If you liked the speed and stability, you can upgrade to a full plan right now.{balLine}{codeLine}\n\nEvery purchase also unlocks a <b>no-lose reward box</b> (bonus GB, discount code, or wallet credit) 🎁\nNeed help connecting? Tap Support below 👇",
            'ar' => "مرحباً 👋\n\nكيف كانت تجربة الحساب المجاني؟ إذا أعجبتك السرعة والاستقرار، يمكنك تفعيل الاشتراك الكامل الآن.{balLine}{codeLine}\n\nمع كل عملية شراء يُفتح لك <b>صندوق مكافأة مضمون</b> 🎁\nوإذا واجهت مشكلة بالاتصال اضغط الدعم بالأسفل 👇",
            'ru' => "Привет 👋\n\nКак показал себя тестовый аккаунт? Если скорость и стабильность понравились, можно оформить полную подписку прямо сейчас.{balLine}{codeLine}\n\nПосле каждой покупки открывается <b>беспроигрышная бонус-коробка</b> 🎁\nЕсли возникли трудности с подключением — нажмите кнопку ниже 👇",
            'zh' => "你好 👋\n\n免费测试账号体验如何？如果速度和稳定性满意，现在即可升级正式套餐。{balLine}{codeLine}\n\n每次购买后还将解锁一个<b>必中奖励盲盒</b> 🎁\n如连接遇到问题，点击下方按钮即可获得帮助 👇",
        ],
        'btn_buy_disc' => [
            'fa' => '🛒 خرید با {pct}٪ تخفیف',
            'en' => '🛒 Buy with {pct}% Off',
            'ar' => '🛒 شراء بخصم {pct}%',
            'ru' => '🛒 Купить со скидкой {pct}%',
            'zh' => '🛒 享 {pct}% 折扣购买',
        ],
        'btn_conn_help' => [
            'fa' => '🛠 مشکل اتصال داشتم',
            'en' => '🛠 Connection Issue',
            'ar' => '🛠 واجهت مشكلة بالاتصال',
            'ru' => '🛠 Проблема с подключением',
            'zh' => '🛠 连接遇到问题',
        ],
        'test2_price_bal' => [
            'fa' => "\nبا <b>{bal} تومان</b> موجودی کیف‌پولت + این تخفیف، ارزان‌ترین سرویس برات حدود <b>{eff} تومان</b> درمیاد!",
            'en' => "\nWith your <b>{bal}</b> wallet balance + this discount, the entry plan comes down to around <b>{eff}</b>!",
            'ar' => "\nمع رصيد محفظتك <b>{bal}</b> + هذا الخصم، ستصل تكلفة أرخص باقة إلى حوالي <b>{eff}</b>!",
            'ru' => "\nС вашим балансом <b>{bal}</b> и этой скидкой стартовый тариф обойдётся примерно в <b>{eff}</b>!",
            'zh' => "\n叠加您的钱包余额 <b>{bal}</b> 和本次折扣，入门套餐最低仅需约 <b>{eff}</b>！",
        ],
        'test2_price_min' => [
            'fa' => "\nپلن‌ها از <b>{min} تومان</b> شروع میشن و با این کد خیلی ارزون‌تر برات درمیاد!",
            'en' => "\nPlans start from <b>{min}</b> and get even cheaper with this code!",
            'ar' => "\nتبدأ الباقات من <b>{min}</b> وتصبح أوفر بكثير مع هذا الكود!",
            'ru' => "\nТарифы начинаются от <b>{min}</b>, а с этим промокодом выйдет ещё выгоднее!",
            'zh' => "\n套餐低至 <b>{min}</b> 起，使用此优惠码更划算！",
        ],
        'test2_bal_only' => [
            'fa' => "\nتازه <b>{bal} تومان</b> هم توی کیف‌پولت داری که از مبلغ کم میشه!",
            'en' => "\nYou also have <b>{bal}</b> in your wallet that reduces your total!",
            'ar' => "\nلديك أيضاً <b>{bal}</b> في محفظتك يُخصم من المبلغ!",
            'ru' => "\nУ вас также есть <b>{bal}</b> на балансе кошелька!",
            'zh' => "\n您钱包里还有 <b>{bal}</b> 余额可直接抵扣！",
        ],
        'test2_code' => [
            'fa' => "\n\n🔥 کد تخفیف ویژه <b>{pct}٪</b> (آخرین فرصت — ۲۴ ساعته):\n<code>{code}</code>",
            'en' => "\n\n🔥 Special <b>{pct}%</b> discount code (last chance — 24h):\n<code>{code}</code>",
            'ar' => "\n\n🔥 كود خصم خاص <b>{pct}%</b> (الفرصة الأخيرة — 24 ساعة):\n<code>{code}</code>",
            'ru' => "\n\n🔥 Спецпромокод <b>{pct}%</b> (последний шанс — 24ч):\n<code>{code}</code>",
            'zh' => "\n\n🔥 限时专属 <b>{pct}%</b> 优惠码（最后机会 · 24小时有效）：\n<code>{code}</code>",
        ],
        'test2_msg' => [
            'fa' => "سلام رفیق 👋\n\nمهلت اکانت تستت تموم شد! اگر سرعتش به دلت نشست، برات یه پیشنهاد بهتر گذاشتم تا اولین سرویست رو خیلی ارزون‌تر بگیری:{priceLine}{codeLine}\n\nفقط کافیه روی دکمه پایین بزنی 👇",
            'en' => "Hi again 👋\n\nYour free test has ended! If you enjoyed the speed, here's an even better deal for your first subscription:{priceLine}{codeLine}\n\nTap below to get started 👇",
            'ar' => "مرحباً مجدداً 👋\n\nانتهت صلاحية حساب التجربة! إذا أعجبتك السرعة، جهّزنا لك عرضاً أفضل لاشتراكك الأول:{priceLine}{codeLine}\n\nاضغط بالأسفل للبدء 👇",
            'ru' => "Привет снова 👋\n\nСрок тестового аккаунта истёк! Если скорость понравилась, вот ещё более выгодное предложение на первую покупку:{priceLine}{codeLine}\n\nПросто нажмите кнопку ниже 👇",
            'zh' => "你好 👋\n\n您的免费测试账号已到期！如果对速度满意，为您准备了更优惠的首单专属福利：{priceLine}{codeLine}\n\n点击下方按钮立即开通 👇",
        ],
        'btn_buy_special' => [
            'fa' => '⚡ خرید با {pct}٪ تخفیف ویژه',
            'en' => '⚡ Buy with {pct}% Special Off',
            'ar' => '⚡ شراء بخصم خاص {pct}%',
            'ru' => '⚡ Купить со скидкой {pct}%',
            'zh' => '⚡ 享 {pct}% 特惠购买',
        ],
        'btn_question' => [
            'fa' => '💬 سوال یا مشکل دارم',
            'en' => '💬 Question / Support',
            'ar' => '💬 لدي سؤال أو مشكلة',
            'ru' => '💬 Есть вопрос / Поддержка',
            'zh' => '💬 咨询客服',
        ],
        'win1_bal' => [
            'fa' => "\n💰 ضمناً <b>{bal} تومان</b> اعتبار هم توی کیف‌پولت داری.",
            'en' => "\n💰 You also have <b>{bal}</b> available in your wallet balance.",
            'ar' => "\n💰 ولديك أيضاً رصيد <b>{bal}</b> في محفظتك.",
            'ru' => "\n💰 Также на вашем балансе есть <b>{bal}</b>.",
            'zh' => "\n💰 另外您的钱包里还有 <b>{bal}</b> 余额可用。",
        ],
        'win1_code' => [
            'fa' => "\n\n🎁 کد تخفیف اختصاصی <b>{pct}٪</b> تمدید/خرید (تا ۴۸ ساعت):\n<code>{code}</code>",
            'en' => "\n\n🎁 Personal <b>{pct}%</b> renewal/purchase code (valid 48h):\n<code>{code}</code>",
            'ar' => "\n\n🎁 كود خصم خاص <b>{pct}%</b> للتجديد أو الشراء (48 ساعة):\n<code>{code}</code>",
            'ru' => "\n\n🎁 Персональный промокод <b>{pct}%</b> на продление/покупку (48ч):\n<code>{code}</code>",
            'zh' => "\n\n🎁 专属 <b>{pct}%</b> 续费/购买优惠码（48小时有效）：\n<code>{code}</code>",
        ],
        'win1_msg' => [
            'fa' => "سلام رفیق 👋\n\nدیدم سرویست تموم شده و هنوز تمدیدش نکردی! توی این مدت سرورها و سرعت سرویس‌ها بهتر شده و بعد از هر خرید هم جعبه پاداش بدون باخت برات باز میشه.{balLine}{codeLine}\n\nهم می‌تونی همون سرویس قبلیت رو تمدید کنی و هم سرویس جدید بگیری 👇",
            'en' => "Hi 👋\n\nWe noticed your subscription ended and hasn't been renewed yet! Servers and speeds have been upgraded, and every order unlocks a no-lose reward box.{balLine}{codeLine}\n\nRenew your existing service or pick a new plan below 👇",
            'ar' => "مرحباً 👋\n\nلاحظنا أن اشتراكك انتهى ولم يتم تجديده بعد! قمنا بتحسين الخوادم والسرعة ومع كل طلب تحصل على صندوق مكافأة مضمون.{balLine}{codeLine}\n\nيمكنك تجديد خدمتك السابقة أو شراء باقة جديدة من الأسفل 👇",
            'ru' => "Привет 👋\n\nЗаметили, что ваша подписка закончилась и ещё не продлена! Мы улучшили серверы и скорость, а после каждого заказа открывается беспроигрышная бонус-коробка.{balLine}{codeLine}\n\nПродлите прошлый сервис или выберите новый ниже 👇",
            'zh' => "你好 👋\n\n看到您的订阅已到期尚未续费！近期服务器和速度均已优化，且每笔订单都会解锁必中奖励盲盒。{balLine}{codeLine}\n\n点击下方即可直接续费或选购新套餐 👇",
        ],
        'btn_renew_disc' => [
            'fa' => '🔄 تمدید با {pct}٪ تخفیف',
            'en' => '🔄 Renew with {pct}% Off',
            'ar' => '🔄 تجديد بخصم {pct}%',
            'ru' => '🔄 Продлить со скидкой {pct}%',
            'zh' => '🔄 享 {pct}% 折扣续费',
        ],
        'btn_buy_new' => [
            'fa' => '🛒 خرید سرویس جدید',
            'en' => '🛒 Buy New Plan',
            'ar' => '🛒 شراء باقة جديدة',
            'ru' => '🛒 Купить новый тариф',
            'zh' => '🛒 购买新套餐',
        ],
        'win2_code' => [
            'fa' => "\n\n🔥 کد تخفیف ویژه بازگشت <b>{pct}٪</b> (تا ۴۸ ساعت):\n<code>{code}</code>",
            'en' => "\n\n🔥 Special <b>{pct}%</b> welcome-back code (valid 48h):\n<code>{code}</code>",
            'ar' => "\n\n🔥 كود خصم العودة الخاص <b>{pct}%</b> (48 ساعة):\n<code>{code}</code>",
            'ru' => "\n\n🔥 Промокод возвращения <b>{pct}%</b> (48ч):\n<code>{code}</code>",
            'zh' => "\n\n🔥 回归专属 <b>{pct}%</b> 优惠码（48小时有效）：\n<code>{code}</code>",
        ],
        'win2_msg' => [
            'fa' => "دلمون برات تنگ شده رفیق 👋\n\nبه عنوان مشتری قبلی ما، یه کد تخفیف <b>{pct}٪</b> مخصوص بازگشت برات فعال کردیم که هم روی تمدید سرویس قبلی و هم روی خرید سرویس جدید کار می‌کنه!{codeLine}\n\nبعد از خرید هم جعبه پاداش هدیه برات باز میشه 🎁👇",
            'en' => "We miss you 👋\n\nAs a returning customer, we've activated a special <b>{pct}%</b> comeback code valid on both renewals and new plans!{codeLine}\n\nPlus you'll unlock a reward box right after purchase 🎁👇",
            'ar' => "اشتقنا لك 👋\n\nبصفتك عميلنا السابق، فعّلنا لك كود خصم عودة خاص بنسبة <b>{pct}%</b> صالح للتجديد أو الشراء الجديد!{codeLine}\n\nوستحصل بعد الشراء على صندوق مكافأة هدية 🎁👇",
            'ru' => "Мы скучали 👋\n\nКак нашему клиенту, мы активировали для вас спецкод <b>{pct}%</b> на возвращение — действует и на продление, и на новый тариф!{codeLine}\n\nПосле покупки вас ждёт бонус-коробка 🎁👇",
            'zh' => "好久不见 👋\n\n作为老客户，我们为您激活了专属 <b>{pct}%</b> 回归优惠码，续费与新购均可使用！{codeLine}\n\n下单后还将解锁惊喜奖励盲盒 🎁👇",
        ],
        'btn_view_plans' => [
            'fa' => '🛒 مشاهده پلن‌ها و خرید',
            'en' => '🛒 View Plans',
            'ar' => '🛒 عرض الباقات',
            'ru' => '🛒 Смотреть тарифы',
            'zh' => '🛒 查看套餐',
        ],
        'btn_view_plans_from' => [
            'fa' => '🛒 مشاهده پلن‌ها (از {min} ت)',
            'en' => '🛒 View Plans (from {min})',
            'ar' => '🛒 عرض الباقات (من {min})',
            'ru' => '🛒 Тарифы (от {min})',
            'zh' => '🛒 查看套餐（{min} 起）',
        ],
        'btn_free_test' => [
            'fa' => '🎁 دریافت تست رایگان',
            'en' => '🎁 Get Free Test',
            'ar' => '🎁 احصل على تجربة مجانية',
            'ru' => '🎁 Получить бесплатный тест',
            'zh' => '🎁 领取免费测试',
        ],
        'wallet_msg' => [
            'fa' => "سلام 👋\n\nخواستم یادآوری کنم <b>{bal} تومان</b> اعتبار هدیه توی کیف‌پولت مونده و هنوز ازش استفاده نکردی!\n\nاول می‌تونی رایگان تست بگیری سرعتش رو روی نتت ببینی، اگر خوشت اومد با همین اعتبار کیف‌پولت سرویس برات خیلی ارزون‌تر درمیاد 👇",
            'en' => "Hi 👋\n\nQuick reminder: you still have <b>{bal}</b> unused credit sitting in your wallet!\n\nYou can try a free test first to check the speed, and then use your wallet credit to get a plan for much less 👇",
            'ar' => "مرحباً 👋\n\nتذكير سريع: لا يزال لديك رصيد هدية بقيمة <b>{bal}</b> في محفظتك لم تستخدمه بعد!\n\nيمكنك تجربة الخدمة مجاناً أولاً، ثم استخدام رصيدك للحصول على اشتراك بسعر أقل 👇",
            'ru' => "Привет 👋\n\nНапоминаем: у вас на балансе всё ещё лежит неиспользованный бонус <b>{bal}</b>!\n\nСначала можно бесплатно протестировать скорость, а затем оплатить подписку намного выгоднее 👇",
            'zh' => "你好 👋\n\n温馨提醒：您的钱包里还有 <b>{bal}</b> 赠送余额尚未使用！\n\n您可以先领取免费测试体验速度，满意后直接用钱包余额抵扣购买 👇",
        ],
        'first_code' => [
            'fa' => "\n\n🎁 کد تخفیف <b>{pct}٪</b> خرید اول (اعتبار ۲۴ ساعته):\n<code>{code}</code>",
            'en' => "\n\n🎁 First-order <b>{pct}%</b> discount code (valid 24h):\n<code>{code}</code>",
            'ar' => "\n\n🎁 كود خصم <b>{pct}%</b> لأول شراء (صالح لـ 24 ساعة):\n<code>{code}</code>",
            'ru' => "\n\n🎁 Промокод <b>{pct}%</b> на первую покупку (24ч):\n<code>{code}</code>",
            'zh' => "\n\n🎁 首单专属 <b>{pct}%</b> 优惠码（24小时有效）：\n<code>{code}</code>",
        ],
        'first_price_hint' => [
            'fa' => "\nبا موجودی کیف‌پولت + این تخفیف، ارزان‌ترین سرویس برات حدود <b>{eff} تومان</b> درمیاد!",
            'en' => "\nWith your wallet balance + this code, the starter plan is only around <b>{eff}</b>!",
            'ar' => "\nمع رصيد محفظتك + هذا الكود، ستكون أرخص باقة بحوالي <b>{eff}</b> فقط!",
            'ru' => "\nС балансом кошелька и этим кодом стартовый тариф выйдет около <b>{eff}</b>!",
            'zh' => "\n叠加钱包余额与优惠码，入门套餐仅需约 <b>{eff}</b>！",
        ],
        'first_msg' => [
            'fa' => "یه هدیه کوچیک برای اولین خریدت گذاشتم 👇{codeLine}{priceHint}\n\nبعد از خرید هم یه جعبه پاداش بدون باخت برات باز میشه 🎁",
            'en' => "Here's a little gift for your first order 👇{codeLine}{priceHint}\n\nEvery purchase also unlocks a no-lose reward box 🎁",
            'ar' => "هدية صغيرة لأول عملية شراء لك 👇{codeLine}{priceHint}\n\nوبعد الشراء يُفتح لك صندوق مكافأة مضمون 🎁",
            'ru' => "Небольшой подарок на вашу первую покупку 👇{codeLine}{priceHint}\n\nПосле покупки откроется беспроигрышная бонус-коробка 🎁",
            'zh' => "送您一份首单小礼物 👇{codeLine}{priceHint}\n\n购买后还可开启必中奖励盲盒 🎁",
        ],
        'survey_test_msg' => [
            'fa' => "سلام 👋\n\nیه ثانیه وقت بذار بگو سرعت <b>اکانت تست ({svc})</b> روی اینترنتت چطور بود؟\nرأی تو مستقیم روی <b>گواهی کیفیت SLA همین سرویس</b> ثبت میشه 👇\n\nاول اپراتورت رو انتخاب کن:",
            'en' => "Hi 👋\n\nTake 1 second to rate the speed of your <b>test account ({svc})</b> on your network!\nYour vote updates the live <b>SLA Quality Certificate</b> 👇\n\nFirst, choose your ISP:",
            'ar' => "مرحباً 👋\n\nقيّم في ثانية واحدة سرعة <b>حساب التجربة ({svc})</b> على شبكتك!\nتصويتك يُسجَّل مباشرة في <b>شهادة جودة SLA</b> 👇\n\nاختر مزود الإنترنت أولاً:",
            'ru' => "Привет 👋\n\nОцените за 1 секунду скорость <b>тестового аккаунта ({svc})</b> на вашей сети!\nВаш голос сразу попадёт в <b>сертификат качества SLA</b> 👇\n\nСначала выберите оператора:",
            'zh' => "你好 👋\n\n花 1 秒评价一下<b>测试账号（{svc}）</b>在您网络下的速度吧！\n您的评分将直接计入实时 <b>SLA 质量证书</b> 👇\n\n请先选择您的运营商：",
        ],
        'survey_paid_msg' => [
            'fa' => "سلام رفیق 👋\n\nالان که با سرویس <b>{svc}</b> کار کردی، سرعت و پایداریش روی اینترنتت چطوره؟\nرأی تو مستقیم روی <b>گواهی شفافیت SLA همین سرویس</b> ثبت میشه 👇\n\nاول اپراتورت رو انتخاب کن:",
            'en' => "Hi 👋\n\nNow that you've used <b>{svc}</b>, how is its speed and stability on your connection?\nYour vote directly updates the live <b>SLA Transparency Certificate</b> 👇\n\nFirst, select your ISP:",
            'ar' => "مرحباً 👋\n\nبعد استخدامك لخدمة <b>{svc}</b>، كيف ترى سرعتها واستقرارها؟\nتصويتك يُحدّث مباشرة <b>شهادة شفافية SLA</b> 👇\n\nاختر مزود الإنترنت أولاً:",
            'ru' => "Привет 👋\n\nВы уже попользовались сервисом <b>{svc}</b> — как вам скорость и стабильность?\nВаш голос сразу обновит <b>сертификат прозрачности SLA</b> 👇\n\nСначала выберите оператора:",
            'zh' => "你好 👋\n\n使用 <b>{svc}</b> 一段时间后，速度和稳定性如何？\n您的评分将直接更新实时 <b>SLA 透明证书</b> 👇\n\n请先选择您的运营商：",
        ],
        'isp_other' => [
            'fa' => '🌐 سایر',
            'en' => '🌐 Other',
            'ar' => '🌐 أخرى',
            'ru' => '🌐 Другой',
            'zh' => '🌐 其他',
        ],
    ];
    $text = $dict[$key][$l] ?? $dict[$key]['fa'] ?? $key;
    foreach ($vars as $k => $v) {
        $text = str_replace('{' . $k . '}', (string) $v, $text);
    }
    return $text;
}

function conversion_create_personal_code(PDO $pdo, string $prefix, int $pct, int $ttlHours): string
{
    $pct = max(5, min(50, $pct));
    $code = strtoupper($prefix) . strtoupper(bin2hex(random_bytes(3)));
    $exp = time() + (max(1, $ttlHours) * 3600);
    try {
        $stmt = $pdo->prepare("
            INSERT INTO discountsell (codeDiscount, price, limitDiscount, usedDiscount, usefirst, time, useuser, code_product, code_panel, agent, type)
            VALUES (?, ?, 1, 0, '0', ?, 1, 'all', '/all', 'allusers', 'all')
        ");
        $stmt->execute([$code, (string) $pct, (string) $exp]);
        return $code;
    } catch (Throwable $e) {
        try {
            $stmt2 = $pdo->prepare("
                INSERT INTO DiscountSell (codeDiscount, price, limitDiscount, usedDiscount, usefirst)
                VALUES (?, ?, 1, 0, '0')
            ");
            $stmt2->execute([$code, (string) $pct]);
            return $code;
        } catch (Throwable $e2) {
            return '';
        }
    }
}

/**
 * Attribute paid invoices back to the most recent conversion nudge sent within 14 days prior.
 */
function conversion_attribute_conversions(PDO $pdo): int
{
    conversion_ensure_schema($pdo);
    $now = time();
    $cutoff = $now - (14 * 86400);
    $attributed = 0;

    $stmt = $pdo->prepare("
        SELECT id, user_id, sent_at
        FROM conversion_nudges
        WHERE converted_at = 0 AND sent_at >= ? AND voucher_code != 'BLOCKED'
        ORDER BY sent_at DESC
        LIMIT 300
    ");
    $stmt->execute([$cutoff]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $invStmt = $pdo->prepare("
        SELECT id_invoice, price_product, time_sell
        FROM invoice
        WHERE id_user = ?
          AND price_product > 0
          AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')
          AND time_sell REGEXP '^[0-9]+$'
          AND CAST(time_sell AS UNSIGNED) >= ?
        ORDER BY CAST(time_sell AS UNSIGNED) ASC
        LIMIT 1
    ");
    $extStmt = $pdo->prepare("
        SELECT id, price, UNIX_TIMESTAMP(STR_TO_DATE(`time`, '%Y/%m/%d %H:%i:%s')) AS ext_ts
        FROM service_other
        WHERE id_user = ?
          AND type IN ('extend_user', 'extend_user_by_admin')
          AND UNIX_TIMESTAMP(STR_TO_DATE(`time`, '%Y/%m/%d %H:%i:%s')) >= ?
        ORDER BY id ASC
        LIMIT 1
    ");
    $updStmt = $pdo->prepare("
        UPDATE conversion_nudges
        SET converted_at = ?, converted_order_id = ?, converted_amount = ?
        WHERE id = ?
    ");

    foreach ($rows as $n) {
        $uid = (string) $n['user_id'];
        $sentAt = (int) $n['sent_at'];
        $invStmt->execute([$uid, $sentAt]);
        $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
        if ($inv) {
            $updStmt->execute([
                (int) $inv['time_sell'],
                (string) $inv['id_invoice'],
                (int) round((float) $inv['price_product']),
                (int) $n['id'],
            ]);
            $attributed++;
            continue;
        }
        try {
            $extStmt->execute([$uid, $sentAt]);
            $ext = $extStmt->fetch(PDO::FETCH_ASSOC);
            if ($ext && !empty($ext['ext_ts'])) {
                $updStmt->execute([
                    (int) $ext['ext_ts'],
                    'ext_' . (string) $ext['id'],
                    (int) round((float) ($ext['price'] ?? 0)),
                    (int) $n['id'],
                ]);
                $attributed++;
            }
        } catch (Throwable $e) {
        }
    }

    return $attributed;
}

/**
 * Run one active, daytime-gated conversion batch across all stages (existing + new users).
 *
 * @param callable(string $userId, string $text, string $replyMarkupJson): (bool|string) $sendFn
 *        Returns true/'sent' on delivery, 'blocked' on permanent 403/chat-not-found, or false/'retry' on transient error.
 * @param ?callable(array $invRow): string $verifyExpiredFn
 *        Optional live panel check for winback candidates whose DB Status is still 'active'.
 *        Returns 'expired_time', 'expired_volume', 'still_active', or 'unknown'.
 */
function conversion_run_batch(PDO $pdo, callable $sendFn, int $batchLimit = 30, bool $ignorePeakWindow = false, ?callable $verifyExpiredFn = null): array
{
    conversion_ensure_schema($pdo);
    $stats = [
        'skipped_reason' => '',
        'attributed' => 0,
        'sent_total' => 0,
        'blocked_marked' => 0,
        'stages' => [
            'abandoned_pay'  => 0,
            'test_to_paid'   => 0,
            'test_to_paid_2' => 0,
            'winback'        => 0,
            'winback_2'      => 0,
            'wallet_remind'  => 0,
            'first_buy_disc' => 0,
            'survey_test'    => 0,
            'survey_paid'    => 0,
        ],
    ];

    if (!conversion_enabled()) {
        $stats['skipped_reason'] = 'disabled';
        return $stats;
    }

    $stats['attributed'] = conversion_attribute_conversions($pdo);

    if (!$ignorePeakWindow && !conversion_is_peak_hour_irst()) {
        $stats['skipped_reason'] = 'outside_peak_hours';
        return $stats;
    }

    $now = time();
    $remaining = max(1, min(60, $batchLimit));

    $pctFirst  = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_first_buy_pct', '15') : '15')));
    $pctTest   = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_test_pct', '15') : '15')));
    $pctTest2  = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_test2_pct', '20') : '20')));
    $pctWin    = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_winback_pct', '15') : '15')));
    $pctWin2   = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_winback2_pct', '20') : '20')));

    $recordNudge = $pdo->prepare("
        INSERT IGNORE INTO conversion_nudges (user_id, stage, voucher_code, discount_pct, sent_at)
        VALUES (?, ?, ?, ?, ?)
    ");
    $delUnusedCode = $pdo->prepare("DELETE FROM discountsell WHERE codeDiscount = ? AND (usedDiscount = '0' OR usedDiscount = 0)");

    // Skip users who received a real nudge within 12h OR were marked permanently blocked within 30d
    $recentlyNudgedOrBlocked = function (string $uid) use ($pdo, $now): bool {
        $chk = $pdo->prepare("
            SELECT 1 FROM conversion_nudges
            WHERE user_id = ?
              AND ((voucher_code != 'BLOCKED' AND sent_at > ?) OR (voucher_code = 'BLOCKED' AND sent_at > ?))
            LIMIT 1
        ");
        $chk->execute([$uid, $now - (12 * 3600), $now - (30 * 86400)]);
        return $chk->fetchColumn() !== false;
    };

    // Unified dispatcher: marks permanent Telegram blocks so unreachable users never clog any stage queue
    $dispatch = function (string $uid, string $stage, string $msg, string $kb, string $code = '', int $pct = 0) use ($sendFn, $recordNudge, $delUnusedCode, $now, &$stats, &$remaining): bool {
        $res = $sendFn($uid, $msg, $kb);
        if ($res === true || $res === 'sent') {
            $recordNudge->execute([$uid, $stage, $code, $pct, $now]);
            $stats['stages'][$stage] = ($stats['stages'][$stage] ?? 0) + 1;
            $stats['sent_total']++;
            $remaining--;
            return true;
        }
        if ($code !== '') {
            try {
                $delUnusedCode->execute([$code]);
            } catch (Throwable $e) {
            }
        }
        if ($res === 'blocked') {
            $recordNudge->execute([$uid, $stage, 'BLOCKED', 0, $now]);
            $stats['blocked_marked']++;
        }
        return false;
    };

    // STAGE 1: Abandoned checkout (expire / Unpaid / waiting 30m - 48h ago)
    if ($remaining > 0) {
        $stageCap = min($remaining, 6);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT p.id_user, MAX(u.lang) AS u_lang
            FROM payment_report p
            INNER JOIN user u ON u.id = p.id_user
            WHERE u.User_Status = 'Active'
              AND p.payment_Status IN ('expire','Unpaid','waiting')
              AND p.time REGEXP '^[0-9]+$'
              AND CAST(p.time AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = p.id_user AND i.price_product > 0 AND CAST(i.time_sell AS UNSIGNED) >= CAST(p.time AS UNSIGNED))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = p.id_user AND n.stage = 'abandoned_pay')
            GROUP BY p.id_user
            ORDER BY MAX(CAST(p.time AS UNSIGNED)) DESC
            LIMIT 40
        ");
        $st->bindValue(1, $now - (48 * 3600), PDO::PARAM_INT);
        $st->bindValue(2, $now - 1800, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['id_user'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $msg = conversion_t('abandoned_msg', $uLang);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_continue_buy', $uLang), 'callback_data' => 'buy', 'style' => 'success']],
                [['text' => conversion_t('btn_support', $uLang), 'callback_data' => 'support', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'abandoned_pay', $msg, $kb)) {
                $stageSent++;
            }
        }
    }

    // STAGE 2a: Test-only users who never bought (>= 1.5h after test)
    if ($remaining > 0) {
        $stageCap = min($remaining, 8);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT t.id_user, MAX(CAST(t.time_sell AS UNSIGNED)) AS last_test, u.Balance, u.lang AS u_lang
            FROM invoice t
            INNER JOIN user u ON u.id = t.id_user
            WHERE u.User_Status = 'Active'
              AND (t.price_product = 0 OR t.price_product = '0')
              AND t.Status != 'Unsuccessful'
              AND t.time_sell REGEXP '^[0-9]+$'
              AND CAST(t.time_sell AS UNSIGNED) <= ?
              AND NOT EXISTS (SELECT 1 FROM invoice p WHERE p.id_user = t.id_user AND p.price_product > 0 AND p.Status NOT IN ('unpaid','Unsuccessful'))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = t.id_user AND n.stage = 'test_to_paid')
            GROUP BY t.id_user, u.Balance, u.lang
            ORDER BY last_test DESC
            LIMIT 45
        ");
        $st->bindValue(1, $now - 5400, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['id_user'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CVT', $pctTest, 24);
            $bal = (int) ($row['Balance'] ?? 0);
            $balLine = $bal >= 5000 ? conversion_t('test1_bal', $uLang, ['bal' => number_format($bal)]) : '';
            $codeLine = $code !== '' ? conversion_t('test1_code', $uLang, ['pct' => $pctTest, 'code' => $code]) : '';
            $msg = conversion_t('test1_msg', $uLang, ['balLine' => $balLine, 'codeLine' => $codeLine]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_buy_disc', $uLang, ['pct' => $pctTest]), 'callback_data' => 'buy', 'style' => 'success']],
                [['text' => conversion_t('btn_conn_help', $uLang), 'callback_data' => 'support', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'test_to_paid', $msg, $kb, $code, $pctTest)) {
                $stageSent++;
            }
        }
    }

    // STAGE 2b: 2nd follow-up for test users (24h after test_to_paid, right when their test ends) -> stronger 20% offer
    if ($remaining > 0) {
        $stageCap = min($remaining, 6);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT n.user_id, u.Balance, u.lang AS u_lang
            FROM conversion_nudges n
            INNER JOIN user u ON u.id = n.user_id
            WHERE n.stage = 'test_to_paid'
              AND n.voucher_code != 'BLOCKED'
              AND n.converted_at = 0
              AND n.sent_at <= ?
              AND u.User_Status = 'Active'
              AND NOT EXISTS (SELECT 1 FROM invoice p WHERE p.id_user = n.user_id AND p.price_product > 0 AND p.Status NOT IN ('unpaid','Unsuccessful'))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n2 WHERE n2.user_id = n.user_id AND n2.stage = 'test_to_paid_2')
            ORDER BY n.sent_at DESC
            LIMIT 40
        ");
        $st->bindValue(1, $now - (24 * 3600), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['user_id'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CV2', $pctTest2, 24);
            $bal = (int) ($row['Balance'] ?? 0);
            $minPlan = conversion_min_plan_price($pdo);
            if ($minPlan > 0 && $bal >= 5000) {
                $eff = max(0, (int) round($minPlan * (100 - $pctTest2) / 100) - $bal);
                $priceLine = conversion_t('test2_price_bal', $uLang, ['bal' => number_format($bal), 'eff' => number_format($eff)]);
            } elseif ($minPlan > 0) {
                $priceLine = conversion_t('test2_price_min', $uLang, ['min' => number_format($minPlan)]);
            } else {
                $priceLine = $bal >= 5000 ? conversion_t('test2_bal_only', $uLang, ['bal' => number_format($bal)]) : '';
            }
            $codeLine = $code !== '' ? conversion_t('test2_code', $uLang, ['pct' => $pctTest2, 'code' => $code]) : '';
            $msg = conversion_t('test2_msg', $uLang, ['priceLine' => $priceLine, 'codeLine' => $codeLine]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_buy_special', $uLang, ['pct' => $pctTest2]), 'callback_data' => 'buy', 'style' => 'success']],
                [['text' => conversion_t('btn_question', $uLang), 'callback_data' => 'support', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'test_to_paid_2', $msg, $kb, $code, $pctTest2)) {
                $stageSent++;
            }
        }
    }

    // STAGE 5a: Win-back — former paid buyer whose service expired (>= 1d ago) and has no active/renewed service
    if ($remaining > 0) {
        $stageCap = min($remaining, 8);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT i.id_user, i.id_invoice, i.username, i.Service_location, i.Status,
                   CAST(i.time_sell AS UNSIGNED) AS last_buy,
                   CAST(i.Service_time AS UNSIGNED) AS svc_days,
                   u.Balance, u.lang AS u_lang
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND i.price_product > 0
              AND i.time_sell REGEXP '^[0-9]+$'
              AND (
                  i.Status IN ('end_of_time','end_of_volume')
                  OR (i.Status = 'active' AND CAST(i.Service_time AS UNSIGNED) > 0 AND (CAST(i.time_sell AS UNSIGNED) + CAST(i.Service_time AS UNSIGNED) * 86400) <= ?)
              )
              AND NOT EXISTS (
                  SELECT 1 FROM invoice a
                  WHERE a.id_user = i.id_user
                    AND a.price_product > 0
                    AND a.Status = 'active'
                    AND (CAST(a.Service_time AS UNSIGNED) = 0 OR (a.time_sell REGEXP '^[0-9]+$' AND (CAST(a.time_sell AS UNSIGNED) + CAST(a.Service_time AS UNSIGNED) * 86400) > ?))
              )
              AND NOT EXISTS (
                  SELECT 1 FROM service_other s
                  WHERE s.id_user = i.id_user
                    AND s.type IN ('extend_user', 'extend_user_by_admin')
                    AND UNIX_TIMESTAMP(STR_TO_DATE(s.`time`, '%Y/%m/%d %H:%i:%s')) >= ?
              )
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'winback')
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT 45
        ");
        $st->bindValue(1, $now - 86400, PDO::PARAM_INT);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->bindValue(3, $now - (25 * 86400), PDO::PARAM_INT);
        $st->execute();
        $seenWinUsers = [];
        $updInvStatus = $pdo->prepare("UPDATE invoice SET Status = ? WHERE id_invoice = ?");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['id_user'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if (isset($seenWinUsers[$uid]) || $recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $seenWinUsers[$uid] = true;

            // Live panel verification for invoices still marked 'active' in DB (prevents false win-back on renewed users)
            if ((string) $row['Status'] === 'active' && $verifyExpiredFn !== null) {
                $vState = (string) $verifyExpiredFn($row);
                if ($vState === 'still_active') {
                    continue;
                }
                if ($vState === 'expired_time') {
                    $updInvStatus->execute(['end_of_time', (string) $row['id_invoice']]);
                } elseif ($vState === 'expired_volume') {
                    $updInvStatus->execute(['end_of_volume', (string) $row['id_invoice']]);
                } elseif ($vState === 'unknown') {
                    $expTs = (int) $row['last_buy'] + ((int) $row['svc_days'] * 86400);
                    if ($expTs > $now - (5 * 86400)) {
                        continue;
                    }
                }
            }

            $code = conversion_create_personal_code($pdo, 'CVW', $pctWin, 48);
            $bal = (int) ($row['Balance'] ?? 0);
            $balLine = $bal >= 5000 ? conversion_t('win1_bal', $uLang, ['bal' => number_format($bal)]) : '';
            $codeLine = $code !== '' ? conversion_t('win1_code', $uLang, ['pct' => $pctWin, 'code' => $code]) : '';
            $msg = conversion_t('win1_msg', $uLang, ['balLine' => $balLine, 'codeLine' => $codeLine]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_renew_disc', $uLang, ['pct' => $pctWin]), 'callback_data' => 'extendbtn', 'style' => 'success']],
                [['text' => conversion_t('btn_buy_new', $uLang), 'callback_data' => 'buy', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'winback', $msg, $kb, $code, $pctWin)) {
                $stageSent++;
            }
        }
    }

    // STAGE 5b: 2nd Win-back follow-up (5d after winback if still not renewed/bought) -> 20% comeback code
    if ($remaining > 0) {
        $stageCap = min($remaining, 5);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT n.user_id, u.Balance, u.lang AS u_lang
            FROM conversion_nudges n
            INNER JOIN user u ON u.id = n.user_id
            WHERE n.stage = 'winback'
              AND n.voucher_code != 'BLOCKED'
              AND n.converted_at = 0
              AND n.sent_at <= ?
              AND u.User_Status = 'Active'
              AND NOT EXISTS (
                  SELECT 1 FROM invoice a
                  WHERE a.id_user = n.user_id AND a.price_product > 0 AND a.Status = 'active'
                    AND (CAST(a.Service_time AS UNSIGNED) = 0 OR (a.time_sell REGEXP '^[0-9]+$' AND (CAST(a.time_sell AS UNSIGNED) + CAST(a.Service_time AS UNSIGNED) * 86400) > ?))
              )
              AND NOT EXISTS (
                  SELECT 1 FROM service_other s
                  WHERE s.id_user = n.user_id AND s.type IN ('extend_user', 'extend_user_by_admin')
                    AND UNIX_TIMESTAMP(STR_TO_DATE(s.`time`, '%Y/%m/%d %H:%i:%s')) >= n.sent_at
              )
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n2 WHERE n2.user_id = n.user_id AND n2.stage = 'winback_2')
            ORDER BY n.sent_at DESC
            LIMIT 40
        ");
        $st->bindValue(1, $now - (5 * 86400), PDO::PARAM_INT);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['user_id'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CVR', $pctWin2, 48);
            $codeLine = $code !== '' ? conversion_t('win2_code', $uLang, ['pct' => $pctWin2, 'code' => $code]) : '';
            $msg = conversion_t('win2_msg', $uLang, ['pct' => $pctWin2, 'codeLine' => $codeLine]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_renew_disc', $uLang, ['pct' => $pctWin2]), 'callback_data' => 'extendbtn', 'style' => 'success']],
                [['text' => conversion_t('btn_view_plans', $uLang), 'callback_data' => 'buy', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'winback_2', $msg, $kb, $code, $pctWin2)) {
                $stageSent++;
            }
        }
    }

    // STAGE 3: Non-buyers with unused wallet credit (>= 2h after register)
    if ($remaining > 0) {
        $stageCap = min($remaining, 8);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT u.id, u.Balance, u.lang AS u_lang
            FROM user u
            WHERE u.User_Status = 'Active'
              AND u.Balance >= 5000
              AND u.register REGEXP '^[0-9]+$'
              AND CAST(u.register AS UNSIGNED) <= ?
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.price_product > 0 AND i.Status NOT IN ('unpaid','Unsuccessful'))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = u.id AND n.stage = 'wallet_remind')
            ORDER BY CAST(u.register AS UNSIGNED) DESC
            LIMIT 45
        ");
        $st->bindValue(1, $now - 7200, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['id'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $balFmt = number_format((int) $row['Balance']);
            $minPlan = conversion_min_plan_price($pdo);
            $plansBtn = $minPlan > 0
                ? conversion_t('btn_view_plans_from', $uLang, ['min' => number_format($minPlan)])
                : conversion_t('btn_view_plans', $uLang);
            $msg = conversion_t('wallet_msg', $uLang, ['bal' => $balFmt]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_free_test', $uLang), 'callback_data' => 'usertestbtn', 'style' => 'success']],
                [['text' => $plansBtn, 'callback_data' => 'buy', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'wallet_remind', $msg, $kb)) {
                $stageSent++;
            }
        }
    }

    // STAGE 4: Second touch — 24h after wallet_remind if still never bought -> personal 15% code
    if ($remaining > 0) {
        $stageCap = min($remaining, 6);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT n.user_id, u.Balance, u.lang AS u_lang
            FROM conversion_nudges n
            INNER JOIN user u ON u.id = n.user_id
            WHERE n.stage = 'wallet_remind'
              AND n.voucher_code != 'BLOCKED'
              AND n.converted_at = 0
              AND n.sent_at <= ?
              AND u.User_Status = 'Active'
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = n.user_id AND i.price_product > 0 AND i.Status NOT IN ('unpaid','Unsuccessful'))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n2 WHERE n2.user_id = n.user_id AND n2.stage = 'first_buy_disc')
            ORDER BY n.sent_at DESC
            LIMIT 40
        ");
        $st->bindValue(1, $now - (24 * 3600), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $row['user_id'];
            $uLang = (string) ($row['u_lang'] ?? 'fa');
            if ($recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CV1', $pctFirst, 24);
            $bal = (int) ($row['Balance'] ?? 0);
            $minPlan = conversion_min_plan_price($pdo);
            $priceHint = '';
            if ($minPlan > 0 && $bal >= 5000) {
                $eff = max(0, (int) round($minPlan * (100 - $pctFirst) / 100) - $bal);
                $priceHint = conversion_t('first_price_hint', $uLang, ['eff' => number_format($eff)]);
            }
            $codeLine = $code !== '' ? conversion_t('first_code', $uLang, ['pct' => $pctFirst, 'code' => $code]) : '';
            $msg = conversion_t('first_msg', $uLang, ['codeLine' => $codeLine, 'priceHint' => $priceHint]);
            $kb = json_encode(['inline_keyboard' => [
                [['text' => conversion_t('btn_buy_disc', $uLang, ['pct' => $pctFirst]), 'callback_data' => 'buy', 'style' => 'success']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($dispatch($uid, 'first_buy_disc', $msg, $kb, $code, $pctFirst)) {
                $stageSent++;
            }
        }
    }

    // Helper keyboard builder for service-scoped 1-tap ISP speed micro-survey
    if (is_file(__DIR__ . '/SlaGuarantee.php')) {
        require_once __DIR__ . '/SlaGuarantee.php';
    }
    $buildSurveyIspKb = static function (int $panelId, int $catId, string $uLang = 'fa'): string {
        $pfx = ($panelId > 0 && $catId > 0) ? "svcsurv_isp_{$panelId}_{$catId}_" : "svcsurv_isp_0_0_";
        return json_encode([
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
                    ['text' => conversion_t('isp_other', $uLang), 'callback_data' => $pfx . 'other', 'style' => 'primary'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
    };

    // STAGE 6: Post-Test Speed & ISP Survey (capped at 2 so it never starves conversion stages)
    if ($remaining > 0) {
        $stageCap = min($remaining, 2);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT i.id_user, i.Service_location, i.name_product, u.lang AS u_lang
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND (i.price_product = 0 OR i.price_product = '0')
              AND i.time_sell REGEXP '^[0-9]+$'
              AND CAST(i.time_sell AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'survey_test')
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT 25
        ");
        $st->bindValue(1, $now - (72 * 3600), PDO::PARAM_INT);
        $st->bindValue(2, $now - 7200, PDO::PARAM_INT);
        $st->execute();
        $seenTestUsers = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $invRow['id_user'];
            $uLang = (string) ($invRow['u_lang'] ?? 'fa');
            if (isset($seenTestUsers[$uid]) || $recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $seenTestUsers[$uid] = true;
            $scope = function_exists('sla_resolve_invoice_scope') ? sla_resolve_invoice_scope($pdo, $invRow) : ['panel_id' => 0, 'cat_id' => 0, 'service_label' => 'Test'];
            $svcLbl = htmlspecialchars((string) $scope['service_label'], ENT_QUOTES, 'UTF-8');
            $msg = conversion_t('survey_test_msg', $uLang, ['svc' => $svcLbl]);
            if ($dispatch($uid, 'survey_test', $msg, $buildSurveyIspKb((int) $scope['panel_id'], (int) $scope['cat_id'], $uLang))) {
                $stageSent++;
            }
        }
    }

    // STAGE 7: Post-Purchase Speed & ISP Survey (capped at 2)
    if ($remaining > 0) {
        $stageCap = min($remaining, 2);
        $stageSent = 0;
        $st = $pdo->prepare("
            SELECT i.id_user, i.Service_location, i.name_product, u.lang AS u_lang
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND i.price_product > 0
              AND i.Status = 'active'
              AND i.time_sell REGEXP '^[0-9]+$'
              AND CAST(i.time_sell AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'survey_paid')
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT 25
        ");
        $st->bindValue(1, $now - (14 * 86400), PDO::PARAM_INT);
        $st->bindValue(2, $now - 86400, PDO::PARAM_INT);
        $st->execute();
        $seenPaidUsers = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            if ($remaining <= 0 || $stageSent >= $stageCap) {
                break;
            }
            $uid = (string) $invRow['id_user'];
            $uLang = (string) ($invRow['u_lang'] ?? 'fa');
            if (isset($seenPaidUsers[$uid]) || $recentlyNudgedOrBlocked($uid)) {
                continue;
            }
            $seenPaidUsers[$uid] = true;
            $scope = function_exists('sla_resolve_invoice_scope') ? sla_resolve_invoice_scope($pdo, $invRow) : ['panel_id' => 0, 'cat_id' => 0, 'service_label' => 'Service'];
            $svcLbl = htmlspecialchars((string) $scope['service_label'], ENT_QUOTES, 'UTF-8');
            $msg = conversion_t('survey_paid_msg', $uLang, ['svc' => $svcLbl]);
            if ($dispatch($uid, 'survey_paid', $msg, $buildSurveyIspKb((int) $scope['panel_id'], (int) $scope['cat_id'], $uLang))) {
                $stageSent++;
            }
        }
    }

    return $stats;
}

/**
 * Build the nightly HTML report for the dedicated Campaign & Conversion topic.
 */
function conversion_build_daily_campaign_report(PDO $pdo, int $windowSec = 86400): string
{
    conversion_ensure_schema($pdo);
    conversion_attribute_conversions($pdo);

    $now = time();
    $since = $now - $windowSec;
    $dateStr = function_exists('jdate') ? jdate('Y/m/d H:i', $now) : date('Y-m-d H:i', $now);

    $out = "📈 <b>گزارش روزانه کمپین‌ها و موتور تبدیل مشتری</b>\n"
        . "🗓 تاریخ: <code>{$dateStr}</code>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n";

    // 1. Promo deep-link campaigns (?start=promo_<CODE>)
    $out .= "🎯 <b>کمپین‌های لینک اختصاصی (Promo):</b>\n";
    $hasPromo = false;
    if (is_file(__DIR__ . '/PromoCampaign.php')) {
        require_once __DIR__ . '/PromoCampaign.php';
    }
    if (function_exists('promo_list_campaigns')) {
        $allPromoUsers = function_exists('config_all') ? config_all('promo_user') : [];
        foreach (promo_list_campaigns() as $c) {
            $hasPromo = true;
            $code = strtoupper((string) ($c['code'] ?? ''));
            $title = htmlspecialchars((string) ($c['title'] ?? $code), ENT_QUOTES, 'UTF-8');
            $pct = (int) ($c['discount_pct'] ?? 0);
            $active = !empty($c['active']) && ((int) ($c['expires_at'] ?? 0) === 0 || (int) $c['expires_at'] > $now);
            $claims = (int) ($c['used_count'] ?? 0);

            // Find users who claimed this code
            $uids = [];
            foreach ($allPromoUsers as $uid => $raw) {
                $d = json_decode((string) $raw, true);
                if (is_array($d) && strtoupper((string) ($d['code'] ?? '')) === $code) {
                    $uids[] = (string) $uid;
                }
            }
            $buyers24 = 0;
            $rev24 = 0;
            $buyersAll = 0;
            $revAll = 0;
            if (!empty($uids)) {
                $in = implode(',', array_fill(0, count($uids), '?'));
                $stAll = $pdo->prepare("SELECT COUNT(DISTINCT id_user) b, COALESCE(SUM(price_product),0) r FROM invoice WHERE price_product > 0 AND id_user IN ($in)");
                $stAll->execute($uids);
                $rAll = $stAll->fetch(PDO::FETCH_ASSOC) ?: ['b' => 0, 'r' => 0];
                $buyersAll = (int) $rAll['b'];
                $revAll = (int) $rAll['r'];

                $st24 = $pdo->prepare("SELECT COUNT(DISTINCT id_user) b, COALESCE(SUM(price_product),0) r FROM invoice WHERE price_product > 0 AND id_user IN ($in) AND time_sell REGEXP '^[0-9]+$' AND CAST(time_sell AS UNSIGNED) >= ?");
                $st24->execute(array_merge($uids, [$since]));
                $r24 = $st24->fetch(PDO::FETCH_ASSOC) ?: ['b' => 0, 'r' => 0];
                $buyers24 = (int) $r24['b'];
                $rev24 = (int) $r24['r'];
            }
            $convPct = $claims > 0 ? round(($buyersAll * 100) / $claims, 1) : 0.0;
            $stIcon = $active ? '🟢 فعال' : '🔴 پایان‌یافته';
            $out .= "• <b>{$title}</b> (<code>{$code}</code> | {$pct}% | {$stIcon})\n"
                . "  ├ کل کلیک/فعال‌سازی: <b>{$claims}</b> | کل خریداران: <b>{$buyersAll}</b> (<b>{$convPct}%</b>)\n"
                . "  ├ فروش کل: <b>" . number_format($revAll) . "</b> ت\n"
                . "  └ ۲۴ ساعت اخیر: <b>{$buyers24}</b> خریدار — <b>" . number_format($rev24) . "</b> ت\n";
        }
    }
    if (!$hasPromo) {
        $out .= "• هیچ کمپین لینک اختصاصی ثبت نشده.\n";
    }

    // 2. Automated Non-Buyer Conversion Engine stats
    $out .= "\n🤖 <b>موتور تبدیل خودکار نخریده‌ها:</b>\n";
    $stageLabels = [
        'abandoned_pay'  => '🛒 سبد رهاشده',
        'test_to_paid'   => '🧪 تبدیل تست به خرید (مرحله ۱)',
        'test_to_paid_2' => '🔥 پیگیری تست منقضی (مرحله ۲)',
        'winback'        => '🔄 بازگشت تمدیدنشده (مرحله ۱)',
        'winback_2'      => '💫 بازگشت تمدیدنشده (مرحله ۲)',
        'wallet_remind'  => '💰 یادآوری اعتبار کیف‌پول',
        'first_buy_disc' => '🎁 تخفیف خرید اول',
    ];

    $totSent24 = 0;
    $totConv24 = 0;
    $totRev24  = 0;
    $totSentAll = 0;
    $totConvAll = 0;
    $totRevAll  = 0;

    foreach ($stageLabels as $stKey => $stName) {
        $qAll = $pdo->prepare("SELECT COUNT(*) s, SUM(CASE WHEN converted_at > 0 THEN 1 ELSE 0 END) c, COALESCE(SUM(converted_amount),0) r FROM conversion_nudges WHERE stage = ? AND voucher_code != 'BLOCKED'");
        $qAll->execute([$stKey]);
        $a = $qAll->fetch(PDO::FETCH_ASSOC) ?: ['s' => 0, 'c' => 0, 'r' => 0];

        $q24 = $pdo->prepare("SELECT SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) s, SUM(CASE WHEN converted_at >= ? THEN 1 ELSE 0 END) c, COALESCE(SUM(CASE WHEN converted_at >= ? THEN converted_amount ELSE 0 END),0) r FROM conversion_nudges WHERE stage = ? AND voucher_code != 'BLOCKED'");
        $q24->execute([$since, $since, $since, $stKey]);
        $d = $q24->fetch(PDO::FETCH_ASSOC) ?: ['s' => 0, 'c' => 0, 'r' => 0];

        $sAll = (int) $a['s'];
        $cAll = (int) $a['c'];
        $rAll = (int) $a['r'];
        $s24  = (int) ($d['s'] ?? 0);
        $c24  = (int) ($d['c'] ?? 0);
        $r24  = (int) ($d['r'] ?? 0);

        $totSentAll += $sAll;
        $totConvAll += $cAll;
        $totRevAll  += $rAll;
        $totSent24  += $s24;
        $totConv24  += $c24;
        $totRev24   += $r24;

        $pctAll = $sAll > 0 ? round(($cAll * 100) / $sAll, 1) : 0.0;
        $out .= "• {$stName}: امروز <b>{$s24}</b> پیام / <b>{$c24}</b> خرید | کل: <b>{$cAll}/{$sAll}</b> ({$pctAll}%) — <b>" . number_format($rAll) . "</b> ت\n";
    }

    $overallPct = $totSentAll > 0 ? round(($totConvAll * 100) / $totSentAll, 1) : 0.0;
    $out .= "\n📊 <b>جمع کل موتور تبدیل:</b>\n"
        . "• ۲۴ ساعت اخیر: <b>{$totSent24}</b> پیام ⬅️ <b>{$totConv24}</b> خریدار — <b>" . number_format($totRev24) . "</b> ت\n"
        . "• کل تا امروز: <b>{$totSentAll}</b> پیام ⬅️ <b>{$totConvAll}</b> خریدار (<b>{$overallPct}%</b>) — <b>" . number_format($totRevAll) . "</b> ت";

    return $out;
}
