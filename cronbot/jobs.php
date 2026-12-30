<?php

function mirza_cron_jobs(): array
{
    return [
        ['job' => 'croncard', 'schedule' => '*/1 * * * *', 'title' => 'تأیید خودکار رسید کارت به کارت'],
        ['job' => 'NoticationsService', 'schedule' => '*/1 * * * *', 'title' => 'ارسال اعلان‌های ربات'],
        ['job' => 'sendmessage', 'schedule' => '*/1 * * * *', 'title' => 'صف ارسال پیام همگانی'],
        ['job' => 'activeconfig', 'schedule' => '*/1 * * * *', 'title' => 'فعال‌سازی سرویس‌های خریداری‌شده'],
        ['job' => 'disableconfig', 'schedule' => '*/1 * * * *', 'title' => 'غیرفعال‌سازی سرویس‌های منقضی'],
        ['job' => 'iranpay1', 'schedule' => '*/1 * * * *', 'title' => 'پیگیری پرداخت‌های ایران‌پی'],
        ['job' => 'gift', 'schedule' => '*/2 * * * *', 'title' => 'پردازش کدهای هدیه'],
        ['job' => 'configtest', 'schedule' => '*/2 * * * *', 'title' => 'مدیریت سرویس‌های تست'],
        ['job' => 'payment_expire', 'schedule' => '*/5 * * * *', 'title' => 'انقضای فاکتورهای پرداخت‌نشده'],
        ['job' => 'retry_delivery', 'schedule' => '*/2 * * * *', 'title' => 'تلاش مجدد خودکار برای تحویل سفارش‌های پرداخت‌شده'],
        ['job' => 'alert_balance', 'schedule' => '*/2 * * * *', 'title' => 'هشدار کمبود موجودی کیف پول'],
        ['job' => 'optimize_order', 'schedule' => '*/30 * * * *', 'title' => 'پاکسازی فاکتورهای رها شده'],
        ['job' => 'statusday', 'schedule' => '*/15 * * * *', 'title' => 'گزارش وضعیت روزانه'],
        ['job' => 'on_hold', 'schedule' => '*/15 * * * *', 'title' => 'سرویس‌های در حالت انتظار'],
        ['job' => 'uptime_node', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت نودها'],
        ['job' => 'uptime_panel', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت پنل‌ها'],
        ['job' => 'expireagent', 'schedule' => '*/30 * * * *', 'title' => 'انقضای اشتراک نمایندگان'],
        ['job' => 'backupbot', 'schedule' => '0 */5 * * *', 'title' => 'پشتیبان‌گیری ربات‌ساز'],
        ['job' => 'lottery', 'schedule' => '*/1 * * * *', 'title' => 'قرعه‌کشی و امتیازات'],
        ['job' => 'shop_alerts', 'schedule' => '*/10 * * * *', 'title' => 'هشدار کمبود موجودی و سفارش دستی فروشگاه'],
        ['job' => 'outage_radar', 'schedule' => '*/15 * * * *', 'title' => 'به‌روزرسانی رادار اختلال اینترنت کشور'],
        ['job' => 'auto_renew', 'schedule' => '*/15 * * * *', 'title' => 'تمدید خودکار، مهلت ارفاقی، آزادسازی پرداخت ترکیبی و یادآور سبد رهاشده'],
        ['job' => 'growth_nudge', 'schedule' => '*/30 * * * *', 'title' => 'اعلان هوشمند راهنمای اتصال (۲ ساعت پس از خرید بدون مصرف)'],
        ['job' => 'conversion_nudge', 'schedule' => '*/10 * * * *', 'title' => 'موتور تبدیل خودکار نخریده‌ها و بازگشت تمدیدنشده‌ها (۱۰:۰۰ تا ۲۳:۳۰ ایران)'],
        ['job' => 'channel_retention', 'schedule' => '*/15 * * * *', 'title' => 'کد هدیه شبانه کانال (۲۲:۰۰) و قرعه‌کشی هفتگی جمعه ۳×۱۰ گیگ'],
        ['job' => 'status_watchdog', 'schedule' => '*/5 * * * *', 'title' => 'پایش End-to-End سرورها و به‌روزرسانی صفحه وضعیت'],
        ['job' => 'broadcast_worker', 'schedule' => '*/1 * * * *', 'title' => 'پردازشگر صف ارسال همگانی بخش‌بندی‌شده'],
        ['job' => 'calendar_reset', 'schedule' => '0 1 * * *', 'title' => 'ریست تقویمی ماهانه حجم سرویس‌ها'],
        ['job' => 'device_guard', 'schedule' => '*/15 * * * *', 'title' => 'محدودیت همزمانی دستگاه / HWID بین نودها'],
        ['job' => 'sla_guard', 'schedule' => '*/30 * * * *', 'title' => 'ارزیابی گارانتی اعتبار SLA متصل به رادار قطعی'],
    ];
}

function mirza_cron_dispatcher_path(): string
{
    return __DIR__ . '/run.php';
}

function mirza_cron_stagger_seconds(string $seed = ''): int
{
    if ($seed === '') {
        $seed = dirname(__DIR__);
    }

    return (int) (sprintf('%u', crc32($seed)) % 20);
}

function mirza_cron_php_binary(): string
{
    $php = PHP_BINDIR . '/php';
    if (is_executable($php)) {
        return $php;
    }
    if (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    if (is_executable('/usr/bin/php')) {
        return '/usr/bin/php';
    }

    return 'php';
}

function mirza_cron_dispatcher_command(string $seed = ''): string
{
    $sleep = mirza_cron_stagger_seconds($seed);
    $php = mirza_cron_php_binary();
    $path = mirza_cron_dispatcher_path();

    return '* * * * * sleep ' . $sleep . '; ' . $php . ' ' . $path . ' >/dev/null 2>&1';
}

function mirza_cron_dispatcher_curl_command(string $baseUrl): string
{
    return '* * * * * curl -s ' . rtrim($baseUrl, '/') . '/cronbot/run.php > /dev/null 2>&1';
}
