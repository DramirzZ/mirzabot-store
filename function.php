<?php
require_once 'vendor/autoload.php';
require 'config.php';
ini_set('error_log', 'error_log');

const MIN_PHP_VERSION = PHP_VERSION_ID >= 80500 ? '8.5.0' : '8.4.0';

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;

#-----------shell helper utilities------------#
function panel_secret_key(): string
{
    global $panel_enc_key, $passworddb, $APIKEY;
    $raw = !empty($panel_enc_key) ? (string) $panel_enc_key : ('mirza-panel-v1|' . (string) ($passworddb ?? '') . '|' . (string) ($APIKEY ?? ''));
    return hash('sha256', $raw, true);
}

function panel_encrypt_secret(string $plain): string
{
    $plain = trim($plain);
    if ($plain === '' || str_starts_with($plain, 'mgcm:v1:') || str_starts_with($plain, 'enc:')) {
        return $plain;
    }
    if (!function_exists('openssl_encrypt')) {
        return $plain;
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', panel_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false || strlen($tag) !== 16) {
        return $plain;
    }
    return 'mgcm:v1:' . base64_encode($iv . $tag . $cipher);
}

function panel_decrypt_secret(?string $stored): string
{
    $s = (string) ($stored ?? '');
    if (!str_starts_with($s, 'mgcm:v1:') || !function_exists('openssl_decrypt')) {
        return $s;
    }
    $bin = base64_decode(substr($s, 8), true);
    if ($bin === false || strlen($bin) < 29) {
        return $s;
    }
    $iv = substr($bin, 0, 12);
    $tag = substr($bin, 12, 16);
    $cipher = substr($bin, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', panel_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? $s : $plain;
}

function isTestProductRow(array $row): bool
{
    $name = mb_strtolower(trim(strip_tags((string) ($row['name_product'] ?? ''))), 'UTF-8');
    $code = strtolower(trim((string) ($row['code_product'] ?? '')));
    $price = (float) ($row['price_product'] ?? 0);
    $hasTestWord = str_contains($name, 'تست') || str_contains($name, 'test') || str_contains($code, 'usertest');
    if (!$hasTestWord) {
        return false;
    }
    return $price <= 0.0 || ((int) ($row['Service_time'] ?? 0) <= 3 && (float) ($row['Volume_constraint'] ?? 0) <= 2.0);
}

/**
 * Unified feature-toggle helper (single source of truth across Telegram Admin Menu, Web Panel, Bot Brain & Crons).
 */
function bot_feature_enabled(string $key, bool $default = true): bool
{
    if (!function_exists('config_get')) {
        return $default;
    }
    $val = config_get('setting', $key, null);
    if ($val === null || $val === '') {
        return $default;
    }
    return in_array(strtolower(trim((string) $val)), ['1', 'true', 'on', 'yes'], true);
}

function bot_feature_label(string $key, string $lang = 'fa'): string
{
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';
    static $labels = [
        'cat_smart'             => ['fa' => '✨ امکانات هوشمند و کاربری', 'en' => '✨ Smart & User Features', 'ar' => '✨ الميزات الذكية والمستخدم', 'ru' => '✨ Умные функции', 'zh' => '✨ 智能与用户功能'],
        'cat_automation'        => ['fa' => '🤖 خودکارسازی، رشد و امنیت', 'en' => '🤖 Automation, Growth & Security', 'ar' => '🤖 الأتمتة والنمو والأمان', 'ru' => '🤖 Автоматизация и защита', 'zh' => '🤖 自动化、增长与安全'],
        'feature_digital_store' => ['fa' => '🛒 فروشگاه محصولات دیجیتال', 'en' => '🛒 Digital Products Store', 'ar' => '🛒 متجر المنتجات الرقمية', 'ru' => '🛒 Магазин товаров', 'zh' => '🛒 数字商品商店'],
        'feature_user_hub'      => ['fa' => '📡 مرکز وضعیت و ابزارهای کاربر', 'en' => '📡 User Status & Tools Hub', 'ar' => '📡 مركز الحالة والأدوات', 'ru' => '📡 Центр инструментов', 'zh' => '📡 用户工具中心'],
        'feature_outage_radar'  => ['fa' => '🌐 رادار وضعیت اینترنت کشور', 'en' => '🌐 Country Internet Radar', 'ar' => '🌐 رادار حالة الإنترنت', 'ru' => '🌐 Радар интернета', 'zh' => '🌐 国家网络雷达'],
        'feature_concierge'     => ['fa' => '✨ مشاور هوشمند انتخاب پلن', 'en' => '✨ Smart Plan Concierge', 'ar' => '✨ مستشار الباقات الذكي', 'ru' => '✨ Умный подбор тарифа', 'zh' => '✨ 智能套餐推荐'],
        'auto_renew_enabled'    => ['fa' => '🔄 تمدید خودکار اشتراک', 'en' => '🔄 Auto-Renew Subscriptions', 'ar' => '🔄 التجديد التلقائي', 'ru' => '🔄 Автопродление', 'zh' => '🔄 自动续费'],
        'feature_device_panic'  => ['fa' => '🚨 دستگاه‌های متصل و ریست اضطراری', 'en' => '🚨 Connected Devices & Panic Reset', 'ar' => '🚨 الأجهزة وإعادة التعيين الطارئة', 'ru' => '🚨 Устройства и сброс', 'zh' => '🚨 设备与紧急重置'],
        'feature_account_merge' => ['fa' => '🔗 ادغام حساب کاربری (OTP)', 'en' => '🔗 Account Merge (OTP)', 'ar' => '🔗 دمج الحساب (OTP)', 'ru' => '🔗 Слияние аккаунтов', 'zh' => '🔗 账号合并 (OTP)'],
        'feature_gift_sub'      => ['fa' => '🎁 سیستم هدیه اشتراک', 'en' => '🎁 Gift Subscriptions', 'ar' => '🎁 إهداء الاشتراكات', 'ru' => '🎁 Подарочные подписки', 'zh' => '🎁 礼品订阅'],
        'feature_reward_box'      => ['fa' => '🎁 جعبه پاداش بدون بازنده خرید', 'en' => '🎁 Post-Purchase Reward Box', 'ar' => '🎁 صندوق مكافأة الشراء', 'ru' => '🎁 Бонус-коробка после покупки', 'zh' => '🎁 购后必中盲盒'],
        'feature_volume_forecast' => ['fa' => '📉 پیش‌بینی هوشمند پایان حجم', 'en' => '📉 Smart Volume Forecast', 'ar' => '📉 توقع نفاد الحجم', 'ru' => '📉 Прогноз расхода трафика', 'zh' => '📉 智能流量消耗预测'],
        'feature_isp_pulse'       => ['fa' => '💓 نبض زنده اپراتورها (جمع‌سپاری)', 'en' => '💓 Crowdsourced ISP Pulse', 'ar' => '💓 نبض المزودين المباشر', 'ru' => '💓 Пульс провайдеров', 'zh' => '💓 运营商实时脉搏'],
        'feature_error_scanner'   => ['fa' => '🔎 اسکنر فوری خطا و لینک', 'en' => '🔎 Instant Error & Link Scanner', 'ar' => '🔎 فاحص الأخطاء الفوري', 'ru' => '🔎 Сканер ошибок', 'zh' => '🔎 一键故障诊断'],
        'feature_gift_card'       => ['fa' => '🎁 کارت تحویل آماده فوروارد', 'en' => '🎁 Ready-to-Forward Gift Card', 'ar' => '🎁 بطاقة إهداء جاهزة', 'ru' => '🎁 Подарочная карточка', 'zh' => '🎁 新手/礼品转发卡'],
        'feature_travel_freeze'   => ['fa' => '❄️ حالت سفر / فریز موقت اشتراک', 'en' => '❄️ Travel Mode / Freeze', 'ar' => '❄️ وضع السفر / تجميد الاشتراك', 'ru' => '❄️ Заморозка подписки', 'zh' => '❄️ 订阅临时冻结'],
        'feature_group_buy'       => ['fa' => '👥 خرید دونفره ۲۴ ساعته', 'en' => '👥 24h Two-Person Group Buy', 'ar' => '👥 الشراء الثنائي (24 ساعة)', 'ru' => '👥 Парная покупка (24ч)', 'zh' => '👥 24小时双人拼团'],
        'feature_sla_cert'        => ['fa' => '🛡 گواهی شفافیت و ضمانت SLA', 'en' => '🛡 Live SLA Certificate', 'ar' => '🛡 شهادة ضمان SLA', 'ru' => '🛡 Сертификат SLA', 'zh' => '🛡 SLA 透明度证书'],
        'feature_family_pool'     => ['fa' => '👨‍👩‍👧‍👦 اشتراک خانوادگی (سهم‌بندی حجم)', 'en' => '👨‍👩‍👧‍👦 Family Volume Pool', 'ar' => '👨‍👩‍👧‍👦 الاشتراك العائلي', 'ru' => '👨‍👩‍👧‍👦 Семейная подписка', 'zh' => '👨‍👩‍👧‍👦 家庭共享流量池'],
        'savings_badge_enabled' => ['fa' => '🏷 برچسب تخفیف پلن چندماهه', 'en' => '🏷 Multi-Month Savings Badge', 'ar' => '🏷 شارة توفير الباقات', 'ru' => '🏷 Бейдж экономии', 'zh' => '🏷 多月优惠标签'],
        'abandoned_cart_enabled'=> ['fa' => '🛍 یادآور سبد خرید رهاشده', 'en' => '🛍 Abandoned Cart Nudge', 'ar' => '🛍 تذكير السلة المتروكة', 'ru' => '🛍 Брошенная корзина', 'zh' => '🛍 弃购提醒'],
        'onboard_nudge_enabled' => ['fa' => '💡 اعلان راهنمای اتصال ۲ ساعته', 'en' => '💡 2h Connect Onboarding Nudge', 'ar' => '💡 تذكير الاتصال بعد ساعتين', 'ru' => '💡 Подсказка подключения', 'zh' => '💡 2小时连接引导'],
        'sla_enabled'           => ['fa' => '🛡 گارانتی اعتبار SLA در قطعی', 'en' => '🛡 Outage SLA Credit Guarantee', 'ar' => '🛡 ضمان تعويض SLA', 'ru' => '🛡 SLA-компенсация', 'zh' => '🛡 SLA 断网补偿'],
        'auto_pause_down_panel' => ['fa' => '⚡ توقف خودکار پنلِ خراب', 'en' => '⚡ Auto-Pause Down Panel', 'ar' => '⚡ إيقاف تلقائي للوحة المعطلة', 'ru' => '⚡ Автопауза сбойных панелей', 'zh' => '⚡ 故障面板自动暂停'],
        'device_guard_enabled'  => ['fa' => '📱 محدودیت همزمانی دستگاه (HWID)', 'en' => '📱 Device Concurrency Guard', 'ar' => '📱 حماية تعدد الأجهزة', 'ru' => '📱 Лимит устройств (HWID)', 'zh' => '📱 设备并发保护'],
        'login_alerts_enabled'  => ['fa' => '🔔 هشدار ورود به پنل ادمین', 'en' => '🔔 Admin Login Alerts', 'ar' => '🔔 تنبيهات دخول الإدارة', 'ru' => '🔔 Уведомления входа', 'zh' => '🔔 管理员登录提醒'],
        'ip_allowlist_enabled'  => ['fa' => '🔒 لیست سفید IP پنل ادمین', 'en' => '🔒 Admin IP Allowlist', 'ar' => '🔒 القائمة البيضاء لـ IP', 'ru' => '🔒 Белый список IP', 'zh' => '🔒 管理员 IP 白名单'],
        'cron_shop_alerts'      => ['fa' => '🛒 هشدار موجودی فروشگاه', 'en' => '🛒 Shop Stock Alerts Cron', 'ar' => '🛒 تنبيهات مخزون المتجر', 'ru' => '🛒 Алерты склада магазина', 'zh' => '🛒 商店库存告警'],
        'cron_outage_radar'     => ['fa' => '📡 بروزرسانی رادار اختلال', 'en' => '📡 Outage Radar Sync Cron', 'ar' => '📡 تحديث رادار الانقطاع', 'ru' => '📡 Обновление радара', 'zh' => '📡 断网雷达同步'],
        'cron_auto_renew'       => ['fa' => '🔄 کرون تمدید خودکار و سبد رهاشده', 'en' => '🔄 Auto-Renew & Cart Cron', 'ar' => '🔄 كرون التجديد التلقائي', 'ru' => '🔄 Крон автопродления', 'zh' => '🔄 自动续费定时任务'],
        'cron_growth_nudge'     => ['fa' => '💡 کرون اعلان راهنمای اتصال', 'en' => '💡 Onboarding Nudge Cron', 'ar' => '💡 كرون تذكير الاتصال', 'ru' => '💡 Крон подсказок', 'zh' => '💡 连接引导定时任务'],
        'cron_status_watchdog'  => ['fa' => '🩺 پایش زنده سرورها و وضعیت', 'en' => '🩺 Status Watchdog Cron', 'ar' => '🩺 مراقب حالة الخوادم', 'ru' => '🩺 Мониторинг серверов', 'zh' => '🩺 状态页巡检'],
        'cron_calendar_reset'   => ['fa' => '📅 ریست تقویمی ماهانه حجم', 'en' => '📅 Monthly Volume Reset Cron', 'ar' => '📅 إعادة تعيين الحجم الشهري', 'ru' => '📅 Сброс трафика по календарю', 'zh' => '📅 月度流量重置'],
        'cron_device_guard'     => ['fa' => '📱 کرون کنترل همزمانی دستگاه', 'en' => '📱 Device Guard Cron', 'ar' => '📱 كرون حماية الأجهزة', 'ru' => '📱 Крон контроля устройств', 'zh' => '📱 设备并发检查'],
        'cron_sla_guard'        => ['fa' => '🛡 کرون ارزیابی اعتبار SLA', 'en' => '🛡 SLA Credit Guard Cron', 'ar' => '🛡 كرون تقييم SLA', 'ru' => '🛡 Крон SLA-гарантии', 'zh' => '🛡 SLA 补偿检查'],
    ];
    return $labels[$key][$l] ?? $labels[$key]['fa'] ?? $key;
}

function assertSqlIdentifier($name, $allowFieldExpr = false)
{
    if ($name === null) {
        return;
    }
    // Identifiers (table/column names) cannot be bound as parameters, so they
    // are validated against a strict allow-list to prevent SQL injection.
    $pattern = $allowFieldExpr ? '/^[\p{L}\p{N}_*,()\s.`]+$/u' : '/^[\p{L}\p{N}_.`]+$/u';
    if (!preg_match($pattern, (string) $name)) {
        error_log('Blocked unsafe SQL identifier: ' . $name);
        throw new InvalidArgumentException('Invalid SQL identifier');
    }
}
function isShellExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('shell_exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && stripos($disabledFunctions, 'shell_exec') !== false) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function isExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && preg_match('/(^|,)\s*exec\s*(,|$)/i', $disabledFunctions)) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function getCrontabBinary()
{
    static $resolvedPath;

    if ($resolvedPath !== null) {
        return $resolvedPath ?: null;
    }

    $candidateDirectories = [
        '/usr/local/bin',
        '/usr/bin',
        '/bin',
        '/usr/sbin',
        '/sbin',
    ];

    foreach ($candidateDirectories as $directory) {
        $executablePath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'crontab';
        if (@is_file($executablePath) && @is_executable($executablePath)) {
            $resolvedPath = $executablePath;
            return $resolvedPath;
        }
    }

    $knownPaths = ['/usr/bin/crontab', '/usr/sbin/crontab', '/bin/crontab'];
    if (isShellExecAvailable()) {
        $whichOutput = @shell_exec('command -v crontab 2>/dev/null');
        if (is_string($whichOutput)) {
            $whichOutput = trim($whichOutput);
            if ($whichOutput !== '') {
                $resolvedPath = $whichOutput;
                return $resolvedPath;
            }
        }
        foreach ($knownPaths as $knownPath) {
            $probe = @shell_exec('test -x ' . escapeshellarg($knownPath) . ' && printf %s ' . escapeshellarg($knownPath));
            if (is_string($probe) && trim($probe) === $knownPath) {
                $resolvedPath = $knownPath;
                return $resolvedPath;
            }
        }
    }

    $resolvedPath = '';
    error_log('Unable to locate the crontab executable on this system.');

    return null;
}

function runShellCommand($command)
{
    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to run command: ' . $command);
        return null;
    }

    if (getenv('PATH') === false || trim((string) getenv('PATH')) === '') {
        putenv('PATH=/usr/local/bin:/usr/bin:/bin');
    }

    return shell_exec($command);
}

function deleteDirectory($directory)
{
    if (!file_exists($directory)) {
        return true;
    }

    if (!is_dir($directory)) {
        return @unlink($directory);
    }

    $items = scandir($directory);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            if (!deleteDirectory($path)) {
                return false;
            }
        } else {
            if (!@unlink($path)) {
                return false;
            }
        }
    }

    return @rmdir($directory);
}

function ensureTableUtf8mb4($table)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $currentCollation = $stmt->fetchColumn();

        if ($currentCollation === false) {
            error_log("Failed to detect current collation for table {$table}");
            return false;
        }

        if (stripos((string) $currentCollation, 'utf8mb4') === 0) {
            return true;
        }

        $pdo->exec("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        return true;
    } catch (PDOException $e) {
        error_log('Failed to convert table to utf8mb4: ' . $e->getMessage());
        return false;
    }
}

function ensureCardNumberTableSupportsUnicode()
{
    global $pdo;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return;
    }

    try {
        $pdo->exec("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");

        $createQuery = "CREATE TABLE IF NOT EXISTS card_number (" .
            "cardnumber varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PRIMARY KEY," .
            "namecard varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL" .
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $pdo->exec($createQuery);

        ensureTableUtf8mb4('card_number');

        $columnInfo = $pdo->query("SHOW FULL COLUMNS FROM card_number WHERE Field IN ('cardnumber', 'namecard')");
        if ($columnInfo instanceof PDOStatement) {
            while ($column = $columnInfo->fetch(PDO::FETCH_ASSOC)) {
                $collation = $column['Collation'] ?? '';
                if (!is_string($collation) || stripos($collation, 'utf8mb4') === false) {
                    $field = $column['Field'];
                    $type = $field === 'cardnumber' ? 'varchar(500)' : 'varchar(1000)';
                    $alter = sprintf(
                        "ALTER TABLE card_number MODIFY %s %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci%s",
                        $field,
                        $type,
                        $field === 'cardnumber' ? ' PRIMARY KEY' : ' NOT NULL'
                    );
                    $pdo->exec($alter);
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('Unexpected error while ensuring card_number utf8mb4 compatibility: ' . $e->getMessage());
    }
}

function normaliseUpdateValue($value)
{
    if (is_array($value) || is_object($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $value;
}

function copyDirectoryContents($source, $destination)
{
    if (!is_dir($source)) {
        return false;
    }

    if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
        return false;
    }

    $items = scandir($source);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $sourcePath = $source . DIRECTORY_SEPARATOR . $item;
        $destinationPath = $destination . DIRECTORY_SEPARATOR . $item;

        if (is_dir($sourcePath)) {
            if (!copyDirectoryContents($sourcePath, $destinationPath)) {
                return false;
            }
        } else {
            if (!@copy($sourcePath, $destinationPath)) {
                return false;
            }
        }
    }

    return true;
}

#-----------function------------#
function syncReportTopics($chatId, $textbotlang)
{
    $topicNames = [
        'buyreport' => $textbotlang['Admin']['report']['btnPurchaseReports'],
        'otherservice' => $textbotlang['Admin']['report']['btnServicePurchase'],
        'reporttest' => $textbotlang['Admin']['report']['btnTestAccount'],
        'otherreport' => $textbotlang['Admin']['report']['btnOther'],
        'errorreport' => $textbotlang['Admin']['report']['btnErrors'],
        'paymentreport' => $textbotlang['Admin']['report']['btnFinancial'],
        'porsantreport' => $textbotlang['Admin']['affiliates']['titleTopic'],
        'reportnight' => $textbotlang['Admin']['report']['reportNight'],
        'reportcron' => $textbotlang['Admin']['report']['reportCron'],
        'backupfile' => $textbotlang['Admin']['report']['btnBackup'],
        'newuserreport' => '👤 کاربران جدید',
        'rewardreport' => '🎁 پاداش‌ها و جوایز',
        'campaignreport' => '📈 گزارش کمپین‌ها و تبدیل',
        'unpaidreport' => '⏳ سفارش‌های پرداخت‌نشده',
    ];
    foreach ($topicNames as $report => $name) {
        $topicId = intval(config_get('topic', $report) ?? 0);
        if ($topicId > 0) {
            $editTopic = telegram('editForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $topicId, 'name' => $name]);
            if ($editTopic['ok'] || str_contains($editTopic['description'] ?? '', 'TOPIC_NOT_MODIFIED')) {
                continue;
            }
        }
        $createForumTopic = telegram('createForumTopic', ['chat_id' => $chatId, 'name' => $name]);
        if (!$createForumTopic['ok']) {
            return false;
        }
        config_set('topic', $report, $createForumTopic['result']['message_thread_id']);
    }
    return true;
}
function step($step, $from_id)
{
    global $pdo;
    $stmt = $pdo->prepare('UPDATE user SET step = ? WHERE id = ?');
    $stmt->execute([$step, $from_id]);
    clearSelectCache('user');
}
function determineColumnTypeFromValue($value)
{
    if (is_bool($value)) {
        return 'TINYINT(1)';
    }

    if (is_int($value)) {
        return 'INT(11)';
    }

    if (is_float($value)) {
        return 'DOUBLE';
    }

    if ($value === null) {
        return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    if (is_string($value)) {
        if (function_exists('mb_strlen')) {
            $length = mb_strlen($value, 'UTF-8');
        } else {
            $length = strlen($value);
        }

        if ($length <= 191) {
            return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        if ($length <= 500) {
            return 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
}
function ensureColumnExistsForUpdate($tableName, $fieldName, $valueSample = null)
{
    global $pdo;

    static $knownColumns = [];
    $columnKey = $tableName . '.' . $fieldName;
    if (isset($knownColumns[$columnKey])) {
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$tableName, $fieldName]);
        if ((int) $stmt->fetchColumn() > 0) {
            $knownColumns[$columnKey] = true;
            return;
        }

        $datatype = determineColumnTypeFromValue($valueSample);

        $defaultValue = null;
        if (is_bool($valueSample)) {
            $defaultValue = $valueSample ? '1' : '0';
        } elseif (is_scalar($valueSample) && $valueSample !== null) {
            $defaultValue = (string) $valueSample;
        }

        addFieldToTable($tableName, $fieldName, $defaultValue, $datatype);
        $knownColumns[$columnKey] = true;
    } catch (PDOException $e) {
        error_log('Failed to ensure column exists: ' . $e->getMessage());
    }
}
function update($table, $field, $newValue, $whereField = null, $whereValue = null)
{
    global $pdo, $user;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);

    $valueToStore = normaliseUpdateValue($newValue);

    ensureColumnExistsForUpdate($table, $field, $valueToStore);

    $executeUpdate = function ($value) use ($pdo, $table, $field, $whereField, $whereValue) {
        if ($whereField !== null) {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ? WHERE $whereField = ?");
            $stmt->execute([$value, $whereValue]);
        } else {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ?");
            $stmt->execute([$value]);
        }
    };

    try {
        $executeUpdate($valueToStore);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Incorrect string value') !== false) {
            $tableConverted = ensureTableUtf8mb4($table);
            if ($tableConverted) {
                try {
                    $executeUpdate($valueToStore);
                } catch (PDOException $retryException) {
                    error_log('Retry after charset conversion failed: ' . $retryException->getMessage());
                    throw $retryException;
                }
            } else {
                $fallbackValue = is_string($valueToStore) ? @iconv('UTF-8', 'UTF-8//IGNORE', $valueToStore) : $valueToStore;
                if ($fallbackValue === false) {
                    $fallbackValue = '';
                }
                $executeUpdate($fallbackValue);
            }
        } else {
            throw $e;
        }
    }

    $date = date("Y-m-d H:i:s");
    if (!isset($user['step'])) {
        $user['step'] = '';
    }
    $sensitiveFields = ['password', 'token', 'password_panel', 'secret_code', 'datelogin'];
    $logValue = in_array(strtolower((string) $field), $sensitiveFields, true)
        ? '[redacted]'
        : (is_scalar($valueToStore) ? $valueToStore : json_encode($valueToStore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $logss = "{$table}_{$field}_{$logValue}_{$whereField}_{$whereValue}_{$user['step']}_$date";
    if ($field != "message_count" && $field != "last_message_time") {
        $logDir = __DIR__ . '/storage';
        if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
            @file_put_contents($logDir . '/log.txt', "\n" . $logss, @filesize($logDir . '/log.txt') > 5 * 1024 * 1024 ? 0 : FILE_APPEND);
        }
    }

    clearSelectCache($table);
}
function &getSelectCacheStore()
{
    static $store = [
    'results' => [],
    'tableIndex' => [],
    ];

    return $store;
}

function clearSelectCache($table = null)
{
    $store = &getSelectCacheStore();

    if ($table === null) {
        $store['results'] = [];
        $store['tableIndex'] = [];
        return;
    }

    if (!isset($store['tableIndex'][$table])) {
        return;
    }

    foreach (array_keys($store['tableIndex'][$table]) as $cacheKey) {
        unset($store['results'][$cacheKey]);
    }

    unset($store['tableIndex'][$table]);
}

function select($table, $field, $whereField = null, $whereValue = null, $type = "select", $options = [])
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);

    $useCache = true;
    if (is_array($options) && array_key_exists('cache', $options)) {
        $useCache = (bool) $options['cache'];
    }

    $cacheKey = null;
    if ($useCache) {
        $cacheKey = hash('sha256', json_encode([
            $table,
            $field,
            $whereField,
            $whereValue,
            $type,
        ], JSON_UNESCAPED_UNICODE));

        $store = &getSelectCacheStore();
        if (isset($store['results'][$cacheKey])) {
            return $store['results'][$cacheKey];
        }
    }

    if ($type == "count") {
        $query = "SELECT COUNT(*) FROM $table";
    } else {
        $query = "SELECT $field FROM $table";
    }

    if ($whereField !== null) {
        $query .= " WHERE $whereField = :whereValue";
    }

    if (in_array($table, ['product', 'marzban_panel', 'category'], true) && ($type == "fetchAll" || $type == "FETCH_COLUMN")) {
        $query .= " ORDER BY $table.display_order, $table.id";
    }

    if ($type != "count" && $type != "fetchAll" && $type != "FETCH_COLUMN") {
        $query .= " LIMIT 1";
    }

    $result = null;
    $queryFailed = false;
    try {
        $stmt = $pdo->prepare($query);
        if ($whereField !== null) {
            $stmt->bindParam(':whereValue', $whereValue, PDO::PARAM_STR);
        }

        $stmt->execute();
        if ($type == "count") {
            $result = (int) $stmt->fetchColumn();
        } elseif ($type == "FETCH_COLUMN") {
            $results = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($table === 'admin' && $field === 'id_admin') {
                global $adminnumber;
                if (!is_array($results)) {
                    $results = [];
                }

                $results = array_values(array_unique(array_filter($results, function ($value) {
                    return $value !== null && $value !== '';
                })));

                if (empty($results) && isset($adminnumber) && $adminnumber !== '') {
                    $results[] = (string) $adminnumber;
                }
            }
            $result = $results;
        } elseif ($type == "fetchAll") {
            $result = $stmt->fetchAll();
            if ($table === 'marzban_panel' && is_array($result)) {
                foreach ($result as &$panelRow) {
                    if (is_array($panelRow) && isset($panelRow['password_panel'])) {
                        $panelRow['password_panel'] = panel_decrypt_secret((string) $panelRow['password_panel']);
                    }
                }
                unset($panelRow);
            }
        } else {
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($table === 'marzban_panel' && is_array($fetched) && isset($fetched['password_panel'])) {
                $fetched['password_panel'] = panel_decrypt_secret((string) $fetched['password_panel']);
            }
            $result = $fetched === false ? null : $fetched;
        }
    } catch (PDOException $e) {
        $queryFailed = true;
        error_log("Query failed: " . $e->getMessage());
    }

    if (!$queryFailed && $useCache && $cacheKey !== null) {
        $store = &getSelectCacheStore();
        $store['results'][$cacheKey] = $result;
        if (!isset($store['tableIndex'][$table])) {
            $store['tableIndex'][$table] = [];
        }
        $store['tableIndex'][$table][$cacheKey] = true;
    }

    return $result;
}

function config_all(string $scope, bool $fresh = false): array
{
    global $pdo, $dbname;
    static $cache = [];
    $useApcu = function_exists('apcu_fetch') && (bool) ini_get('apc.enabled');
    $apcuKey = 'mirza_cfg_' . (string) ($dbname ?? 'db') . '_' . $scope;
    if ($fresh) {
        if ($useApcu) {
            @apcu_delete($apcuKey);
        }
        unset($cache[$scope]);
    }
    if (!isset($cache[$scope])) {
        if ($useApcu && !$fresh) {
            $hit = false;
            $val = @apcu_fetch($apcuKey, $hit);
            if ($hit && is_array($val)) {
                $cache[$scope] = $val;
                return $cache[$scope];
            }
        }
        try {
            $stmt = $pdo->prepare("SELECT name, value FROM config WHERE scope = ?");
            $stmt->execute([$scope]);
            $cache[$scope] = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($useApcu) {
                @apcu_store($apcuKey, $cache[$scope], 60);
            }
        } catch (PDOException $e) {
            error_log("Query failed: " . $e->getMessage());
            return [];
        }
    }
    return $cache[$scope];
}

function config_get(string $scope, string $name, $default = null)
{
    $all = config_all($scope);
    return array_key_exists($name, $all) ? $all[$name] : $default;
}

function pay_user_list(string $name): array
{
    $list = config_get('pay', $name);
    $list = is_string($list) ? json_decode($list, true) : [];
    return is_array($list) ? array_values(array_map('strval', $list)) : [];
}
function pay_user_list_save(string $name, array $list): void
{
    config_set('pay', $name, json_encode(array_values(array_unique(array_map('strval', $list)))));
}
function pay_user_lists_locked(callable $fn)
{
    global $pdo;
    $got = (int) $pdo->query("SELECT GET_LOCK('paysetting_auto_lists', 5)")->fetchColumn();
    try {
        return $fn();
    } finally {
        if ($got === 1) {
            $pdo->query("SELECT RELEASE_LOCK('paysetting_auto_lists')");
        }
    }
}
function card_autoconfirm_mode(): string
{
    return config_get('pay', 'autoconfirm_mode') === 'whitelist' ? 'whitelist' : 'blacklist';
}
function card_autoconfirm_allowed($userId): bool
{
    $id = (string) $userId;
    if (in_array($id, pay_user_list('Exception_auto_cart'), true)) {
        return false;
    }
    if (card_autoconfirm_mode() === 'whitelist') {
        return in_array($id, pay_user_list('Whitelist_auto_cart'), true);
    }
    return true;
}
function config_set(string $scope, string $name, $value): void
{
    global $pdo;
    if (is_array($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    $value = $value === null ? null : (string) $value;
    $pdo->prepare("INSERT INTO config (scope, name, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$scope, $name, $value]);
    config_all($scope, true);
}

function rowExists($table, $field, $value)
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field);

    try {
        $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE $field = ? LIMIT 1");
        $stmt->execute([$value]);
        return $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        error_log("Query failed: " . $e->getMessage());
        return false;
    }
}
function getPaySettingValue($name, $default = null)
{
    foreach (config_all('pay') as $payName => $payValue) {
        if (strcasecmp(trim((string) $payName), trim((string) $name)) === 0) {
            return $payValue;
        }
    }

    return $default;
}
function generateUUID()
{
    $data = openssl_random_pseudo_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

    $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

    return $uuid;
}
function rate_arze()
{
    $ch = curl_init('https://demo.mirzabot.com/b.php');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    $response = curl_exec($ch);
    if ($response === false) {
        error_log('rate_arze failed: ' . curl_error($ch));
        return null;
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded) || !isset($decoded['result']) || !is_array($decoded['result'])) {
        error_log('rate_arze: unexpected response');
        return null;
    }
    return $decoded['result'];
}
function updatePaymentMessageId($response, $orderId)
{
    if (!is_array($response)) {
        error_log("Failed to send payment message for order {$orderId}: unexpected response");
        return false;
    }

    if (empty($response['ok'])) {
        error_log("Failed to send payment message for order {$orderId}: " . json_encode($response));
        return false;
    }

    if (!isset($response['result']['message_id'])) {
        error_log("Missing message_id for order {$orderId}: " . json_encode($response));
        return false;
    }

    $msgId = intval($response['result']['message_id']);
    update("payment_report", "message_id", $msgId, "id_order", $orderId);
    try {
        global $pdo;
        if (isset($pdo) && $pdo instanceof PDO) {
            $pdo->prepare("UPDATE payment_report SET bot_message_id = ? WHERE id_order = ?")->execute([$msgId, $orderId]);
        }
    } catch (Throwable $e) {
    }
    return true;
}
function nowPayments($payment, $price_amount, $order_id, $order_description)
{
    global $domainhosts;
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/' . $payment,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 7000,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => 1,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments,
            'Content-Type: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $price_amount,
        'price_currency' => 'usd',
        'order_id' => $order_id,
        'order_description' => $order_description,
        'ipn_callback_url' => "https://" . $domainhosts . "/payment/nowpayment.php"
    ]));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function StatusPayment($paymentid)
{
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/payment/' . $paymentid,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments
        ),
    ));
    $response = curl_exec($curl);
    $response = json_decode($response, true);
    return $response;
}
function channel(array $id_channel)
{
    global $from_id;
    $channel_link = array();
    foreach ($id_channel as $channel) {
        if (isTelegramChatIdEmpty($channel)) {
            continue;
        }
        $response = telegram('getChatMember', [
            'chat_id' => $channel,
            'user_id' => $from_id
        ]);
        if ($response['ok']) {
            if (!in_array($response['result']['status'], ['member', 'creator', 'administrator'])) {
                $channel_link[] = $channel;
            }
        }
    }
    if (count($channel_link) == 0) {
        return [];
    } else {
        return $channel_link;
    }
}
function statsOverallText()
{
    global $pdo, $textbotlang;
    $testName = $textbotlang['common']['labels']['testServiceName'];
    $users = $pdo->query("SELECT COUNT(*) AS total, SUM(Balance) AS balance, SUM(agent != 'f') AS agents, SUM(agent = 'n') AS agents_n, SUM(agent = 'n2') AS agents_n2 FROM user")->fetch(PDO::FETCH_ASSOC);
    $sumpanel = select("marzban_panel", "*", null, null, "count");
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum FROM invoice WHERE Status != 'Unpaid' AND name_product != ?");
    $stmt->execute([$testName]);
    $sold = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum, SUM(IF(time_sell BETWEEN ? AND ?, price_product, 0)) AS yesterday FROM invoice WHERE Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold') AND name_product != ?");
    $stmt->execute([strtotime('yesterday'), strtotime('today') - 1, $testName]);
    $active = $stmt->fetch(PDO::FETCH_ASSOC);
    $statisticsorder = (int) $pdo->query("SELECT COUNT(DISTINCT id_user) FROM invoice WHERE Status != 'Unpaid'")->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE name_product = ?");
    $stmt->execute([$testName]);
    $count_usertest = (int) $stmt->fetchColumn();
    $extendsum = (float) $pdo->query("SELECT SUM(price) FROM service_other WHERE type = 'extend_user' AND COALESCE(status, '') NOT IN ('unpaid', 'failed')")->fetchColumn();
    $invoicesum = (float) ($active['sum'] ?? 0);
    $invoicesumall = (float) ($sold['sum'] ?? 0);
    $statistics = (int) $users['total'];
    $ratecustomer = $statistics > 0 ? round(($statisticsorder / $statistics) * 100, 2) : 0;
    $avgbuy_customer = $statisticsorder > 0 ? number_format($invoicesum / $statisticsorder) : '0';
    $monthe_buy = number_format((float) ($active['yesterday'] ?? 0) * 30);
    $percent_of_extend = $invoicesum > 0 ? min(round(($extendsum / $invoicesum) * 100, 2), 100) : 0;
    $paycount = "";
    $paymentLabels = [
        'cart to cart' => $textbotlang['textbot']['cartToCart'],
        'aqayepardakht' => $textbotlang['textbot']['aqayePardakht'],
        'zarinpal' => $textbotlang['textbot']['zarinPal'],
        'arze digital offline' => $textbotlang['textbot']['nowPaymentTron'],
        'Currency Rial 1' => $textbotlang['textbot']['iranPay2'],
        'Currency Rial 2' => $textbotlang['textbot']['iranPay3'],
        'Currency Rial 3' => $textbotlang['textbot']['iranPay1'],
        'paymentnotverify' => $textbotlang['textbot']['paymentNotVerify'],
        'Star Telegram' => $textbotlang['textbot']['starTelegram']
    ];
    foreach ($pdo->query("SELECT SUM(price) AS sumpay, Payment_Method, COUNT(price) AS countpay FROM payment_report WHERE payment_Status = 'paid' AND Payment_Method NOT IN ('add balance by admin','low balance by admin') GROUP BY Payment_Method") as $payment) {
        $status_var = $paymentLabels[$payment['Payment_Method']] ?? $payment['Payment_Method'];
        $paycount .= sprintf($textbotlang['Admin']['report']['gatewayRow'], $status_var, $payment['countpay'], $payment['sumpay']);
    }
    return sprintf($textbotlang['Admin']['stats']['overall'], $statistics, $statisticsorder, $count_usertest, $users['balance'], $sold['count'], $active['count'], number_format($invoicesumall, 0), $invoicesum, number_format($extendsum, 0), $ratecustomer, $avgbuy_customer, $monthe_buy, $percent_of_extend, $users['agents'], $users['agents_n'], $users['agents_n2'], $sumpanel, $paycount);
}
function statsRangeText($textKey, $start_time, $end_time)
{
    global $pdo, $textbotlang;
    $testName = $textbotlang['common']['labels']['testServiceName'];
    $range = [strtotime($start_time), strtotime($end_time)];
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum FROM invoice WHERE time_sell BETWEEN ? AND ? AND Status != 'Unpaid' AND name_product != ?");
    $stmt->execute([...$range, $testName]);
    $orders = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE time_sell BETWEEN ? AND ? AND name_product = ?");
    $stmt->execute([...$range, $testName]);
    $count_test = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT type, COUNT(*) AS count, SUM(price) AS sum FROM service_other WHERE time BETWEEN ? AND ? AND type IN ('extend_user', 'extra_user', 'extra_time_user', 'change_location') AND (type = 'change_location' OR COALESCE(status, '') NOT IN ('unpaid', 'failed')) GROUP BY type");
    $stmt->execute([$start_time, $end_time]);
    $services = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE register BETWEEN ? AND ? AND register != 'none'");
    $stmt->execute($range);
    $countuser_new = (int) $stmt->fetchColumn();
    $values = [$orders['count'], number_format((float) ($orders['sum'] ?? 0))];
    foreach (['extend_user', 'extra_user', 'extra_time_user', 'change_location'] as $type) {
        $values[] = $services[$type]['count'] ?? 0;
        $values[] = number_format((float) ($services[$type]['sum'] ?? 0));
    }
    $values[] = $count_test;
    $values[] = $countuser_new;
    if ($textKey != 'lastHour') {
        array_unshift($values, $start_time, $end_time);
    }
    return vsprintf($textbotlang['Admin']['stats'][$textKey], $values);
}
function isValidDate($date)
{
    return (strtotime($date) != false);
}
function invoiceBelongsToUser($invoice, $userId)
{
    return is_array($invoice) && isset($invoice['id_user']) && (string) $invoice['id_user'] === (string) $userId;
}
function cubepayFeeValue()
{
    $raw = config_get('pay', "feeternado") ?? '0';

    return (float) str_replace([',', '،'], '', (string) $raw);
}
function cubepayApplyFee($base, $fee)
{
    $base = intval($base);
    if ($fee <= 0) {
        return $base;
    }

    return $fee <= 100
        ? (int) ceil($base * (1 + $fee / 100))
        : $base + (int) round($fee);
}
function cubepayPayableAmount($price)
{
    $status = config_get('pay', "feestatusternado") ?? 'offfeeternado';
    if ($status !== 'onfeeternado') {
        return intval($price);
    }

    return cubepayApplyFee($price, cubepayFeeValue());
}
function abangatewayEndpoint(): ?string
{
    $endpoint = trim((string) getPaySettingValue('endpointiranpay4', ''));
    if ($endpoint === '' || $endpoint === '0') {
        return null;
    }

    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
        return null;
    }

    return rtrim($endpoint, '/');
}

function abangatewayCardInvoice($pay, $order_id)
{
    global $textbotlang;

    $number = preg_replace('/\D/', '', (string) ($pay['card']['number'] ?? ''));
    $rial = intval($pay['payable_rial'] ?? 0);
    $toman = intval($pay['payable_toman'] ?? 0);
    $minutes = intval($pay['minutes_left'] ?? 0);
    if (empty($pay['card_in_bot']) || $number === '' || $rial < 1 || $toman < 1 || $minutes < 1) {
        return null;
    }

    $holder = htmlspecialchars(trim((string) ($pay['card']['holder'] ?? '')), ENT_QUOTES, 'UTF-8');
    $bank = trim((string) ($pay['card']['bank'] ?? ''));
    if ($bank !== '') {
        $holder .= ' (' . htmlspecialchars($bank, ENT_QUOTES, 'UTF-8') . ')';
    }

    $lang = $textbotlang['users']['Balance'];
    return [
        'text' => sprintf($lang['abangatewayCardInvoice'], $order_id, $number, $holder, number_format($toman), $rial, $toman, $minutes),
        'keyboard' => json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['keyboard']['copyCardNumber'], 'copy_text' => ['text' => $number]]],
                [
                    ['text' => $textbotlang['keyboard']['abangatewayCopyRial'], 'copy_text' => ['text' => (string) $rial]],
                    ['text' => $textbotlang['keyboard']['abangatewayCopyToman'], 'copy_text' => ['text' => (string) $toman]],
                ],
                [['text' => $lang['payments'], 'url' => $pay['payment_link']]],
            ],
        ]),
    ];
}

function createPayiranpay4($price, $order_id, $user_id)
{
    global $domainhosts;

    $api_key = trim((string) getPaySettingValue('apiiranpay4', ''));
    $endpoint = abangatewayEndpoint();
    if ($api_key === '' || $api_key === '0' || $endpoint === null) {
        return ['success' => false, 'message' => 'iranpay4: key or endpoint is unset'];
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $endpoint . '/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_key,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => intval($price),
            'order_id' => $order_id,
            'user_id' => (string) $user_id,
            'callback_url' => "https://$domainhosts/payment/iranpay4.php",
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $response = curl_exec($curl);
    if ($response === false) {
        return ['success' => false, 'message' => 'iranpay4: gateway unreachable'];
    }

    return json_decode($response, true) ?: ['success' => false, 'message' => 'iranpay4: bad response'];
}

function cubepay($order_id, $price, $customer_user_id)
{
    global $domainhosts;
    $token_cubepay = config_get('pay', "apiternado");
    $amount_toman = cubepayPayableAmount($price);
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://cubevps.ir/pay/create-order.php',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token_cubepay
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $amount_toman,
        'order_id' => $order_id,
        'callback_url' => "https://$domainhosts/payment/iranpay2.php",
        'redirect_after_payment' => false,
        'customer_user_id' => (string) $customer_user_id,
    ], JSON_UNESCAPED_UNICODE));

    $response = curl_exec($curl);

    $decoded = json_decode($response, true);
    if (is_array($decoded) && empty($decoded['payment_link']) && !empty($decoded['pay_page_url'])) {
        $decoded['payment_link'] = $decoded['pay_page_url'];
    }

    return $decoded;
}

function cubepayCardDetailsText($payment)
{
    global $textbotlang;

    if (empty($payment['show_card_in_bot']) || empty($payment['card']['number'])) {
        return null;
    }

    $amount  = intval($payment['pay_amount_toman'] ?? 0);
    $minutes = intval($payment['expires_in_minutes'] ?? 0);
    if ($amount < 1 || $minutes < 1) {
        return null;
    }

    $holder = trim((string) ($payment['card']['holder'] ?? ''));
    if ($holder === '') {
        $holder = '-';
    }

    $template = $textbotlang['users']['Balance']['cubepayCardDetails'] ?? '';
    if ($template === '') {
        return null;
    }

    return sprintf(
        $template,
        htmlspecialchars((string) $payment['card']['number'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($holder, ENT_QUOTES, 'UTF-8'),
        number_format($amount),
        $minutes
    );
}
function formatBytes($bytes, $precision = 2): string
{
    global $textbotlang;
    $bytes = (float) $bytes;
    $suffixes = [
        $textbotlang['common']['units']['byte'] ?? 'B',
        $textbotlang['common']['units']['kilobyte'] ?? 'KB',
        $textbotlang['common']['units']['megabyte'] ?? 'MB',
        $textbotlang['common']['units']['gigabyteAlt'] ?? 'GB',
        $textbotlang['common']['units']['terabyte'] ?? 'TB',
    ];
    if (!is_finite($bytes) || $bytes <= 0) {
        return '0 ' . $suffixes[0];
    }
    $power = (int) floor(log($bytes, 1024));
    $power = max(0, min($power, count($suffixes) - 1));
    $val = round($bytes / pow(1024, $power), $precision);
    $valStr = rtrim(rtrim(number_format($val, $precision, '.', ''), '0'), '.');
    return ($valStr === '' ? '0' : $valStr) . ' ' . $suffixes[$power];
}
function parseVolumeGb($raw): float
{
    $s = trim((string) $raw);
    $s = strtr($s, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ',' => '.', '/' => '.', '٫' => '.',
    ]);
    if ($s === '' || !is_numeric($s)) {
        return 0.0;
    }
    return max(0.0, round((float) $s, 4));
}
function formatVolumeNumber(float $gb): string
{
    if ($gb <= 0) {
        return '0';
    }
    $out = rtrim(rtrim(sprintf('%.4f', $gb), '0'), '.');
    return $out === '' ? '0' : $out;
}
function formatVolumeGb($volumeGb, bool $includeUnitForGb = false): array
{
    global $textbotlang;
    $gb = is_numeric($volumeGb) ? (float) $volumeGb : 0.0;
    if ($gb <= 0) {
        return [
            'text' => $textbotlang['users']['status']['unlimited'] ?? 'نامحدود',
            'has_unit' => true,
            'is_unlimited' => true,
        ];
    }
    if ($gb < 1.0) {
        $bytes = (int) round($gb * 1073741824);
        return [
            'text' => formatBytes($bytes, 2),
            'has_unit' => true,
            'is_unlimited' => false,
        ];
    }
    $num = formatVolumeNumber($gb);
    if ($includeUnitForGb) {
        return [
            'text' => $num . ' ' . ($textbotlang['common']['units']['gigabyte'] ?? 'GB'),
            'has_unit' => true,
            'is_unlimited' => false,
        ];
    }
    return [
        'text' => $num,
        'has_unit' => false,
        'is_unlimited' => false,
    ];
}
function stripVolumeTrailingUnit(string $text, bool $hasUnit): string
{
    global $textbotlang;
    if (!$hasUnit) {
        return $text;
    }
    foreach (['gigabyte', 'gb'] as $unitKey) {
        $unit = trim((string) ($textbotlang['common']['units'][$unitKey] ?? ''));
        if ($unit !== '') {
            $text = preg_replace('/[ \t]*' . preg_quote($unit, '/') . '(?=\s|$|[<،.!؟])/u', '', $text);
        }
    }
    $adminGb = trim((string) ($textbotlang['Admin']['unit']['gigabytes'] ?? ''));
    if ($adminGb !== '') {
        $text = preg_replace('/\s*' . preg_quote($adminGb, '/') . '/u', '', $text);
    }
    return $text;
}
function resolveCustomVolumeProduct(PDO $pdo, string $loc, string $panelName, string $agent = '', bool $onlyActive = false): ?array
{
    if (!preg_match('/^customprod_(.+)_([0-9]+(?:\.[0-9]+)?)$/', $loc, $m)) {
        return null;
    }
    $code = $m[1];
    $chosenVol = parseVolumeGb($m[2]);
    $sql = "SELECT * FROM product WHERE code_product = :code AND (Location = :loc OR Location = '/all')";
    $params = [':code' => $code, ':loc' => $panelName];
    if ($agent !== '') {
        $sql .= " AND agent = :agent";
        $params[':agent'] = $agent;
    }
    if ($onlyActive) {
        $sql .= " AND status_product != 'disable'";
    }
    $sql .= " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod || empty($prod['is_custom_volume'])) {
        return null;
    }
    $minVol = (float) ($prod['min_volume'] ?? 0);
    $maxVol = (float) ($prod['max_volume'] ?? 0);
    if ($chosenVol <= 0 || ($minVol > 0 && $chosenVol < $minVol) || ($maxVol > 0 && $chosenVol > $maxVol)) {
        return null;
    }
    $prod['Volume_constraint'] = formatVolumeNumber($chosenVol);
    $prod['price_product'] = (int) round($chosenVol * (float) $prod['price_product']);
    return $prod;
}
function generateUsername($from_id, $Metode, $username, $randomString, $text, $namecustome, $usernamecustom)
{
    $setting = config_all('setting');
    $user = select("user", "*", "id", $from_id, "select");
    if ($user == false) {
        $user = array('number_username' => '');
    }
    $randomString = trim((string) $randomString);
    if ($randomString === '')
        $randomString = bin2hex(random_bytes(4));
    $fallback = $from_id . "_" . $randomString;
    switch (usernameMethodKey($Metode)) {
        case 'usernameSequential':
            if ($username == "NOT_USERNAME" && preg_match('/^\w{3,32}$/', (string) $namecustome))
                $username = $namecustome;
            $generated = $username . "_" . $user['number_username'];
            break;
        case 'customUsername':
            $generated = $text;
            break;
        case 'customUsernameRandom':
            $generated = $text . "_" . random_int(1000000, 9999999);
            break;
        case 'customTextRandom':
            $generated = $namecustome . "_" . $randomString;
            break;
        case 'customTextSequential':
            $generated = $namecustome . "_" . $setting['numbercount'];
            break;
        case 'numericIdSequential':
            $generated = $from_id . "_" . $user['number_username'];
            break;
        case 'agentCustomTextSequential':
            if ($usernamecustom == "none")
                $generated = $namecustome . "_" . $setting['numbercount'];
            else
                $generated = $usernamecustom . "_" . $user['number_username'];
            break;
        case 'numericIdRandom':
        default:
            $generated = $fallback;
    }
    $generated = trim((string) $generated, " _");
    if (strlen($generated) < 3)
        $generated = $fallback;
    return $generated;
}
function outputlink($text, $allowInsecureSsl = null)
{
    if ($allowInsecureSsl === null) {
        $envSkip = strtolower(trim((string) (getenv('MIRZA_ALLOW_INSECURE_SSL') ?: '0')));
        $allowInsecureSsl = in_array($envSkip, ['1', 'true', 'on', 'yes'], true);
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $text);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $allowInsecureSsl ? 0 : 2);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$allowInsecureSsl);
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36';
    curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
    $response = curl_exec($ch);
    if ($response === false) {
        return null;
    } else {
        return $response;
    }
}

function deductBalance($user, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return true;
    }
    $minBalance = $user['agent'] == "n2" ? (intval($user['maxbuyagent']) != 0 ? -intval($user['maxbuyagent']) : null) : 0;
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND (? IS NULL OR Balance - ? >= ?)");
    $stmt->execute([$amount, $user['id'], $minBalance, $amount, $minBalance]);
    clearSelectCache('user');
    return $stmt->rowCount() === 1;
}
function addBalance($userId, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return;
    }
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
    $stmt->execute([$amount, $userId]);
    clearSelectCache('user');
}
function consumeDiscountCode($code, $userId): bool
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE discountsell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) + 1 WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) < CAST(limitDiscount AS UNSIGNED)");
    $stmt->execute([$code]);
    clearSelectCache('discountsell');
    if ($stmt->rowCount() !== 1) {
        return false;
    }
    $pdo->prepare("INSERT INTO giftcodeconsumed (id_user, code) VALUES (?, ?)")->execute([$userId, $code]);
    return true;
}
function releaseDiscountCode($code, $userId): void
{
    global $pdo;
    $pdo->prepare("UPDATE discountsell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) - 1 WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) > 0")->execute([$code]);
    $pdo->prepare("DELETE FROM giftcodeconsumed WHERE id_user = ? AND code = ? LIMIT 1")->execute([$userId, $code]);
    clearSelectCache('discountsell');
}
function admin_order_price(array $owner, array $product): int
{
    $price = floatval($product['price_product']);
    if (intval($owner['pricediscount'] ?? 0) != 0) {
        $price = $price - ($price * $owner['pricediscount']) / 100;
    }
    return (int) max(0, round($price));
}
function cancelPendingGatewayOrders($id_user): void
{
    global $pdo;
    $pendingInvoice = "id_user = ? AND Status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = invoice.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))";
    $pendingService = "id_user = ? AND status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = service_other.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))";
    $stmt = $pdo->prepare("SELECT discount_code FROM invoice WHERE $pendingInvoice AND discount_code IS NOT NULL AND discount_code != ''");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        releaseDiscountCode($code, $id_user);
    }
    $stmt = $pdo->prepare("SELECT value FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $code = json_decode((string) $value, true)['discount_code'] ?? '';
        if ($code !== '') {
            releaseDiscountCode($code, $id_user);
        }
    }
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE $pendingInvoice");
    $stmt->execute([$id_user]);
    $stmt = $pdo->prepare("DELETE FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    clearSelectCache('invoice');
    clearSelectCache('service_other');
}
function linkPaymentToOrder(string $order_id, $user): void
{
    if ($user['step'] == "get_step_payment_buy") {
        update("invoice", "id_payment", $order_id, "id_invoice", $user['Processing_value_one']);
        step('home', $user['id']);
    } elseif ($user['step'] == "get_step_payment_service") {
        update("service_other", "id_payment", $order_id, "id", $user['Processing_value_one']);
        step('home', $user['id']);
    }
    reportUnpaidOrderToTopic($order_id, is_array($user) ? $user : []);
}

/**
 * Post newly created unpaid purchase/renewal/wallet-charge requests into the dedicated unpaidreport forum topic.
 */
function reportUnpaidOrderToTopic(string $orderId, array $user = []): void
{
    try {
        $setting = function_exists('config_all') ? config_all('setting') : [];
        $chatId = (string) ($setting['Channel_Report'] ?? '');
        $unpaidTopic = function_exists('config_get') ? (string) config_get('topic', 'unpaidreport', '') : '';
        if ($chatId === '' || $unpaidTopic === '' || $unpaidTopic === '0' || !function_exists('telegram')) {
            return;
        }
        $pr = select('payment_report', '*', 'id_order', $orderId, 'select');
        if (!is_array($pr)) {
            return;
        }
        $uid = (string) ($pr['id_user'] ?? ($user['id'] ?? ''));
        $uRow = !empty($user['id']) ? $user : (select('user', '*', 'id', $uid, 'select') ?: []);
        $uName = trim((string) ($uRow['username'] ?? ''));
        $uTag = ($uName !== '' && $uName !== 'none') ? '@' . htmlspecialchars($uName, ENT_QUOTES, 'UTF-8') : '—';
        $balFmt = number_format((int) ($uRow['Balance'] ?? 0));
        $priceFmt = number_format((int) ($pr['price'] ?? 0));
        $method = htmlspecialchars((string) ($pr['Payment_Method'] ?? '—'), ENT_QUOTES, 'UTF-8');

        $ord = function_exists('paymentOrder') ? paymentOrder($orderId) : ['invoice' => false, 'service' => false];
        $typeTitle = '💳 درخواست شارژ کیف‌پول (Unpaid)';
        $detailLine = '';
        if (!empty($ord['invoice']) && is_array($ord['invoice'])) {
            $inv = $ord['invoice'];
            $typeTitle = '🛒 درخواست خرید سرویس (Unpaid)';
            $pName = htmlspecialchars((string) ($inv['name_product'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $pLoc  = htmlspecialchars((string) ($inv['Service_location'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $pUsr  = htmlspecialchars((string) ($inv['username'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $detailLine = "\n📦 پلن: <b>{$pName}</b> ({$pLoc})\n🏷 نام سرویس: <code>{$pUsr}</code>";
        } elseif (!empty($ord['service']) && is_array($ord['service'])) {
            $so = $ord['service'];
            $typeTitle = '🔄 درخواست تمدید / خدمات (Unpaid)';
            $sUsr = htmlspecialchars((string) ($so['username'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $detailLine = "\n🏷 سرویس: <code>{$sUsr}</code>";
        }

        $msg = "⏳ <b>{$typeTitle}</b>\n\n"
            . "🧾 کد سفارش: <code>#{$orderId}</code>\n"
            . "👤 کاربر: <code>{$uid}</code> ({$uTag})\n"
            . "💼 موجودی کیف‌پول: <b>{$balFmt} تومان</b>{$detailLine}\n"
            . "💰 مبلغ قابل پرداخت: <b>{$priceFmt} تومان</b>\n"
            . "💳 روش پرداخت: <b>{$method}</b>\n"
            . "📌 وضعیت: <b>در انتظار پرداخت (Unpaid)</b>";

        $kb = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => '👤 اطلاعات کاربر', 'callback_data' => 'manageuser_' . $uid, 'style' => 'primary'],
                    ['text' => '💬 پیام به کاربر', 'callback_data' => 'sendmessageuser_' . $uid, 'style' => 'success'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        telegram('sendMessage', [
            'chat_id' => $chatId,
            'message_thread_id' => $unpaidTopic,
            'text' => $msg,
            'parse_mode' => 'HTML',
            'reply_markup' => $kb,
        ]);
    } catch (Throwable $e) {
        error_log('reportUnpaidOrderToTopic error: ' . $e->getMessage());
    }
}
function formatUserServiceListButton(array $row, bool $showCustomName = false, string $lang = 'fa'): array
{
    $st = strtolower(trim((string) ($row['Status'] ?? ($row['status'] ?? 'active'))));
    $notePart = ($showCustomName && !empty($row['note'])) ? (' | ' . (string) $row['note']) : '';
    $uname = (string) ($row['username'] ?? '');

    if ($st === 'active') {
        return [
            'text' => '🟢 ' . $uname . $notePart,
            'callback_data' => 'product_' . $row['id_invoice'],
            'style' => 'success',
        ];
    }
    if ($st === 'send_on_hold') {
        $tag = match ($lang) { 'en' => 'On Hold', 'ar' => 'معلق', 'ru' => 'Ожидание', 'zh' => '待激活', default => 'در انتظار اتصال' };
        return [
            'text' => '⏸ ' . $uname . $notePart . ' (' . $tag . ')',
            'callback_data' => 'product_' . $row['id_invoice'],
            'style' => 'primary',
        ];
    }
    if ($st === 'sendedwarn') {
        return [
            'text' => '⚠️ ' . $uname . $notePart,
            'callback_data' => 'product_' . $row['id_invoice'],
            'style' => 'primary',
        ];
    }
    $expTag = ($st === 'end_of_volume')
        ? match ($lang) { 'en' => 'Out of Data', 'ar' => 'نفد الحجم', 'ru' => 'Нет трафика', 'zh' => '流量已尽', default => 'اتمام حجم' }
        : match ($lang) { 'en' => 'Expired', 'ar' => 'منتهي', 'ru' => 'Истёк', 'zh' => '已过期', default => 'منقضی' };
    return [
        'text' => '🔴 ' . $uname . $notePart . ' (' . $expTag . ')',
        'callback_data' => 'product_' . $row['id_invoice'],
        'style' => 'danger',
    ];
}

function formatAdminReceiptCard(array $PaymentReport, ?array $userRow, array $paymentOrder, string $firstName = '', string $note = '', ?string $approvedByAdmin = null): string
{
    global $usernamebot;
    $orderId = htmlspecialchars((string) ($PaymentReport['id_order'] ?? ''), ENT_QUOTES, 'UTF-8');
    $uid = htmlspecialchars((string) ($PaymentReport['id_user'] ?? ($userRow['id'] ?? '')), ENT_QUOTES, 'UTF-8');
    $uname = trim((string) ($userRow['username'] ?? ''));
    $unameDisplay = ($uname !== '' && $uname !== 'none') ? ('@' . htmlspecialchars(ltrim($uname, '@'), ENT_QUOTES, 'UTF-8')) : '-';
    $fName = trim($firstName) !== '' ? htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') : $unameDisplay;
    $walletFmt = number_format((int) ($userRow['Balance'] ?? 0));
    $priceToman = (int) ($PaymentReport['price'] ?? 0);
    $tomanFmt = number_format($priceToman);
    $rialFmt = number_format($priceToman * 10);

    $cardRaw = function_exists('config_get') ? (string) config_get('pay', 'Carttocart_info', '') : '';
    $cardNum = '-';
    if ($cardRaw !== '') {
        $cj = json_decode($cardRaw, true);
        if (is_array($cj) && !empty($cj['cart'])) {
            $cardNum = (string) $cj['cart'];
        } elseif (preg_match('/\d{12,20}/', $cardRaw, $cm)) {
            $cardNum = $cm[0];
        }
    }
    if ($cardNum === '-' && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        try {
            $cDb = (string) $GLOBALS['pdo']->query("SELECT cardnumber FROM card_number ORDER BY id ASC LIMIT 1")->fetchColumn();
            if ($cDb !== '') {
                $cardNum = $cDb;
            }
        } catch (Throwable $e) {
        }
    }

    $inv = is_array($paymentOrder['invoice'] ?? null) ? $paymentOrder['invoice'] : null;
    $svc = is_array($paymentOrder['service'] ?? null) ? $paymentOrder['service'] : null;
    $title = 'درخواست شارژ کیف پول جدید';
    $svcType = 'شارژ کیف پول';
    $serverName = '-';
    $svcUser = '-';

    if ($inv) {
        $title = 'درخواست خرید سرویس جدید';
        $svcType = (string) ($inv['name_product'] ?? '-');
        $serverName = (string) ($inv['Service_location'] ?? '-');
        $svcUser = (string) ($inv['username'] ?? '-');
    } elseif ($svc) {
        $sType = (string) ($svc['type'] ?? '');
        $svcUser = (string) ($svc['username'] ?? '-');
        $invLookup = $svcUser !== '-' ? select('invoice', '*', 'username', $svcUser, 'select') : false;
        if (is_array($invLookup)) {
            $serverName = (string) ($invLookup['Service_location'] ?? '-');
            $svcType = (string) ($invLookup['name_product'] ?? '-');
        }
        if ($sType === 'extend_user') {
            $title = 'درخواست تمدید سرویس جدید';
        } elseif ($sType === 'extra_user') {
            $title = 'درخواست افزایش حجم سرویس';
        } elseif ($sType === 'extra_time_user') {
            $title = 'درخواست افزایش زمان سرویس';
        }
    }

    $botHandle = ltrim(trim((string) ($usernamebot ?? '')), '@');
    $userLink = $botHandle !== ''
        ? ("\n👁 <a href=\"https://t.me/{$botHandle}?start=admuser_{$uid}\">مشاهده اطلاعات کاربر</a>\n")
        : "\n";
    $noteClean = trim($note) !== '' ? htmlspecialchars(mb_substr(trim($note), 0, 200), ENT_QUOTES, 'UTF-8') : '-';
    $statusDot = $approvedByAdmin !== null ? '🟢' : '🔴';

    $lines = "{$statusDot} <b>{$title} شماره #{$orderId}</b>\n\n"
        . "👤 شناسه کاربر: <code>{$uid}</code>\n"
        . "⚜️ نام تلگرام: <i>{$fName}</i>\n"
        . "🏷 آیدی تلگرام: {$unameDisplay}\n"
        . $userLink . "\n"
        . "⬅️ نوع سرویس: " . htmlspecialchars($svcType, ENT_QUOTES, 'UTF-8') . "\n"
        . "🌐 سرور: " . htmlspecialchars($serverName, ENT_QUOTES, 'UTF-8') . "\n\n"
        . "🏷 نام کاربری سرویس: <code>" . htmlspecialchars($svcUser, ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "💼 موجودی کیف پول: <b>{$walletFmt} تومان</b>\n\n"
        . "💸 مبلغ پرداختی: <b>{$tomanFmt} تومان</b>\n"
        . "💸 مبلغ پرداختی (ریال): <b>{$rialFmt} ریال</b>\n"
        . "💳 شماره کارت مقصد: <code>" . htmlspecialchars($cardNum, ENT_QUOTES, 'UTF-8') . "</code>\n\n"
        . "💬 توضیحات: {$noteClean}";

    if ($approvedByAdmin !== null) {
        $lines .= "\n\n✅ <b>تایید شده توسط ادمین</b> (<code>" . htmlspecialchars($approvedByAdmin, ENT_QUOTES, 'UTF-8') . "</code>)";
    }
    return mb_substr($lines, 0, 1020);
}

function paymentOrder($order_id): array
{
    return [
        'invoice' => select("invoice", "*", "id_payment", $order_id, "select") ?: false,
        'service' => select("service_other", "*", "id_payment", $order_id, "select") ?: false,
    ];
}
function claimPaymentPaid($order_id)
{
    global $pdo;
    try {
        $stmt = $pdo->prepare(
            "UPDATE payment_report
             SET payment_Status = 'paid', delivery_status = 'claiming'
             WHERE id_order = :id_order
               AND (payment_Status <> 'paid' OR delivery_status IN ('pending', 'failed'))"
        );
        $stmt->bindValue(':id_order', $order_id);
        $stmt->execute();
        clearSelectCache('payment_report');
        return $stmt->rowCount() >= 1;
    } catch (Throwable $e) {
        $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid' WHERE id_order = :id_order AND payment_Status <> 'paid'");
        $stmt->bindValue(':id_order', $order_id);
        $stmt->execute();
        clearSelectCache('payment_report');
        return $stmt->rowCount() >= 1;
    }
}

function markPaymentDeliveryStatus($order_id, string $status, bool $force = false): void
{
    global $pdo;
    if (!in_array($status, ['pending', 'claiming', 'done', 'failed', 'queued', 'refunded'], true)) {
        return;
    }
    try {
        if ($status === 'done' && !$force) {
            $stmt = $pdo->prepare("UPDATE payment_report SET delivery_status = :st WHERE id_order = :id_order AND delivery_status <> 'queued'");
        } else {
            $stmt = $pdo->prepare("UPDATE payment_report SET delivery_status = :st WHERE id_order = :id_order");
        }
        $stmt->execute([':st' => $status, ':id_order' => $order_id]);
        clearSelectCache('payment_report');
    } catch (Throwable $e) {
    }
}

function isPaymentFullySettled(?array $payment): bool
{
    if (!is_array($payment)) {
        return false;
    }
    if (($payment['payment_Status'] ?? '') !== 'paid') {
        return false;
    }
    $delivery = (string) ($payment['delivery_status'] ?? 'done');
    return $delivery === 'done' || $delivery === 'claiming' || $delivery === 'queued';
}

function refundQueuedOrder(string $order_id): bool
{
    global $pdo, $textbotlang;
    $Payment_report = select("payment_report", "*", "id_order", $order_id, "select");
    if (!is_array($Payment_report)) {
        return false;
    }
    $uid = (string) ($Payment_report['id_user'] ?? '');
    $linkedOrder = paymentOrder($order_id);
    $get_invoice = $linkedOrder['invoice'];
    $service_order = $linkedOrder['service'];
    $refundAmount = 0;

    if ($get_invoice && ($get_invoice['Status'] ?? '') === 'pending_delivery') {
        $refundAmount = intval($get_invoice['price_product'] ?? $Payment_report['price']);
        update("invoice", "Status", "unpaid", "id_invoice", $get_invoice['id_invoice']);
        if (!empty($get_invoice['discount_code'])) {
            releaseDiscountCode($get_invoice['discount_code'], $uid);
            $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$get_invoice['id_invoice']]);
        }
    } elseif ($service_order && ($service_order['status'] ?? '') === 'pending_delivery') {
        $refundAmount = intval($service_order['price'] ?? $Payment_report['price']);
        update("service_other", "status", "failed", "id", $service_order['id']);
        $serviceParams = json_decode((string) ($service_order['value'] ?? ''), true) ?: [];
        if (!empty($serviceParams['discount_code'])) {
            releaseDiscountCode($serviceParams['discount_code'], $uid);
        }
    }

    if ($refundAmount > 0 && $uid !== '') {
        addBalance($uid, $refundAmount);
        $fmt = number_format($refundAmount);
        $safeOrderId = htmlspecialchars($order_id, ENT_QUOTES, 'UTF-8');
        $uRowR = select("user", "lang", "id", $uid, "select");
        $uLangR = is_array($uRowR) && !empty($uRowR['lang']) ? (string) $uRowR['lang'] : 'fa';
        $refMsg = match ($uLangR) {
            'en' => "⚠️ <b>Automatic Refund for Queued Order</b>\n\nUnfortunately, the target server remained unreachable for an extended period. The full amount of <b>{$fmt}</b> for order <code>{$safeOrderId}</code> has been refunded to your wallet.",
            'ar' => "⚠️ <b>استرداد تلقائي للطلب المعلّق</b>\n\nللأسف تعذّر الوصول إلى الخادم لفترة طويلة. تم إرجاع كامل مبلغ <b>{$fmt}</b> للطلب <code>{$safeOrderId}</code> إلى محفظتك.",
            'ru' => "⚠️ <b>Автовозврат по отложенному заказу</b>\n\nК сожалению, сервер оставался недоступен слишком долго. Полная сумма <b>{$fmt}</b> по заказу <code>{$safeOrderId}</code> возвращена на ваш баланс.",
            'zh' => "⚠️ <b>排队订单自动退款通知</b>\n\n抱歉，目标服务器长时间无法连接。订单 <code>{$safeOrderId}</code> 的全额款项 <b>{$fmt}</b> 已自动退回至您的钱包余额。",
            default => "⚠️ <b>بازگشت خودکار مبلغ سفارش معوق</b>\n\nمتأسفانه سرور مقصد به مدت طولانی در دسترس نبود. مبلغ <b>{$fmt} تومان</b> بابت سفارش <code>{$safeOrderId}</code> به‌صورت کامل به کیف پول شما برگشت داده شد.",
        };
        sendmessage($uid, $refMsg, null, 'HTML');
    }
    markPaymentDeliveryStatus($order_id, 'refunded', true);
    return true;
}

function sendPaymentDeliveryFailureNotice(string $userId, string $orderId, ?int $refundAmount = null): void
{
    global $textbotlang;
    $uRow = select("user", "lang", "id", $userId, "select");
    $uLang = is_array($uRow) && !empty($uRow['lang']) ? (string) $uRow['lang'] : 'fa';
    $supportLabel = (string) ($textbotlang['textbot']['support'] ?? '☎️ Support');
    $safeOrder = htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8');
    if (function_exists('bot_t')) {
        $msg = bot_t('delivery_failed_title', $uLang) . "\n"
             . bot_t('delivery_failed_order', $uLang, ['order' => $safeOrder]) . "\n";
        if ($refundAmount !== null && $refundAmount > 0) {
            $msg .= "💰 " . number_format($refundAmount) . "\n";
        }
        $msg .= bot_t('delivery_failed_retry', $uLang);
    } else {
        $msg = "⚠️ Payment succeeded, delivery delayed. Order: <code>{$safeOrder}</code>";
    }
    $kb = json_encode([
        'inline_keyboard' => [
            [['text' => $supportLabel, 'callback_data' => 'supportbtns']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    sendmessage($userId, $msg, $kb, 'HTML');
}

function affiliateCommissionAmount($orderPrice, array $setting): int
{
    $fixed = max(0, (int) ($setting['affiliate_commission_fixed'] ?? 0));
    if ($fixed > 0) {
        return $fixed;
    }
    $pct = (float) ($setting['affiliatespercentage'] ?? 0);
    if ($pct <= 0) {
        return 0;
    }
    return max(0, (int) round(((float) $orderPrice * $pct) / 100));
}

function DirectPayment($order_id, $image = 'images.jpg', bool $isRetry = false)
{
    global $pdo, $ManagePanel, $textbotlang, $keyboardextendfnished, $keyboard, $Confirm_pay, $from_id, $message_id;
    if (!function_exists('jdate') && is_file(__DIR__ . '/jdf.php')) {
        require_once __DIR__ . '/jdf.php';
    }
    if ($image === 'images.jpg' && !is_file($image) && is_file(__DIR__ . '/images.jpg')) {
        $image = __DIR__ . '/images.jpg';
    }
    $buyreport = config_get('topic', "buyreport");
    $admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
    $otherservice = config_get('topic', "otherservice");
    $otherreport = config_get('topic', "otherreport");
    $errorreport = config_get('topic', "errorreport");
    $porsantreport = config_get('topic', "porsantreport");
    $deliveryQueueTopic = config_get('topic', "delivery_queue") ?: $errorreport;
    $setting = config_all('setting');
    $Payment_report = select("payment_report", "*", "id_order", $order_id, "select");
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    $linkedOrder = paymentOrder($Payment_report['id_order']);
    $get_invoice = $linkedOrder['invoice'];
    $service_order = $linkedOrder['service'];
    if (($get_invoice && $get_invoice['Status'] == "active") || (!$get_invoice && $service_order && $service_order['status'] == "paid")) {
        if (!$isRetry) {
            addBalance($Balance_id['id'], intval($Payment_report['price']));
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(intval($Payment_report['price']))), $keyboard, 'HTML');
        }
        markPaymentDeliveryStatus($order_id, 'done', true);
        return;
    }
    $orderType = "topup";
    $orderPrice = 0;
    if ($get_invoice) {
        $orderType = "buy";
        $orderPrice = intval($get_invoice['price_product']);
    } elseif ($service_order && in_array($service_order['type'], ['extend_user', 'extra_user', 'extra_time_user'], true)) {
        $orderType = $service_order['type'];
        $orderPrice = intval($service_order['price']);
        $serviceParams = json_decode($service_order['value'] ?? '', true) ?: [];
        $nameloc = select("invoice", "*", "username", $service_order['username'], "select");
    }
    if ($orderType != "topup" && !$isRetry) {
        $paidAmount = intval($Payment_report['price']);
        $walletPortion = max(0, $orderPrice - $paidAmount);
        $rawExcess = max(0, $paidAmount - $orderPrice);
        // Do NOT refund the card-to-card micro-offset (<= 999 Toman) to user wallet; only credit genuine overpayments
        $isMicroOffsetOnly = ($rawExcess > 0 && $rawExcess <= 999 && (string) ($setting['card_micro_offset'] ?? '1') === '1');
        $excessAmount = $isMicroOffsetOnly ? 0 : $rawExcess;
        if ($excessAmount > 0) {
            addBalance($Balance_id['id'], $excessAmount);
            $uLangEx = (string) ($Balance_id['lang'] ?? 'fa');
            $exFmt = number_format($excessAmount);
            $newBalRow = select("user", "Balance", "id", $Balance_id['id'], "select");
            $newBalFmt = number_format((int) ($newBalRow['Balance'] ?? ((int) ($Balance_id['Balance'] ?? 0) + $excessAmount)));
            $exMsg = match ($uLangEx) {
                'en' => "💰 <b>Overpayment Credited to Wallet</b>\n\nYou paid <b>{$exFmt} Toman</b> more than the invoice price. The excess has been added to your wallet.\n💳 New Balance: <b>{$newBalFmt} Toman</b>",
                'ar' => "💰 <b>تم إضافة المبلغ الزائد إلى محفظتك</b>\n\nقمت بدفع <b>{$exFmt} تومان</b> إضافي وتمت إضافته إلى رصيد محفظتك.\n💳 الرصيد الجديد: <b>{$newBalFmt} تومان</b>",
                'ru' => "💰 <b>Переплата зачислена на баланс</b>\n\nСумма переплаты <b>{$exFmt} Toman</b> зачислена в ваш кошелёк.\n💳 Новый баланс: <b>{$newBalFmt} Toman</b>",
                'zh' => "💰 <b>多付金额已退入钱包</b>\n\n您多支付的 <b>{$exFmt} Toman</b> 已自动存入您的钱包余额。\n💳 当前余额：<b>{$newBalFmt} Toman</b>",
                default => "💰 <b>واریز مازاد پرداخت به کیف پول</b>\n\nمبلغ <b>{$exFmt} تومان</b> بیشتر از مبلغ فاکتور واریز کردید که به‌صورت خودکار به کیف پول شما اضافه شد.\n💳 موجودی جدید کیف پول: <b>{$newBalFmt} تومان</b>",
            };
            sendmessage($Balance_id['id'], $exMsg, null, 'HTML');
        }
        if ($walletPortion > 0 && !deductBalance($Balance_id, $walletPortion)) {
            addBalance($Balance_id['id'], min($paidAmount, $orderPrice));
            if ($orderType != "buy") {
                update("service_other", "status", "failed", "id", $service_order['id']);
                if (!empty($serviceParams['discount_code'])) {
                    releaseDiscountCode($serviceParams['discount_code'], $Balance_id['id']);
                }
            } elseif (!empty($get_invoice['discount_code'])) {
                releaseDiscountCode($get_invoice['discount_code'], $Balance_id['id']);
                $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$get_invoice['id_invoice']]);
            }
            sendmessage($Balance_id['id'], $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(min($paidAmount, $orderPrice))), $keyboard, 'HTML');
            markPaymentDeliveryStatus($order_id, 'done', true);
            return;
        }
    }
    if (!$isRetry) {
        $stmtReset = $pdo->prepare("UPDATE user SET Processing_value = '0', Processing_value_one = '0', Processing_value_tow = '0', Processing_value_four = '0' WHERE id = ?");
        $stmtReset->execute([$Balance_id['id']]);
        clearSelectCache('user');
    }
    if ($orderType == "buy") {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product = :name_product AND (Location = :Service_location  or Location = '/all')");
        $stmt->bindParam(':name_product', $get_invoice['name_product'], PDO::PARAM_STR);
        $stmt->bindParam(':Service_location', $get_invoice['Service_location'], PDO::PARAM_STR);
        $stmt->execute();
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
            $info_product['data_limit_reset'] = "no_reset";
            $info_product['Volume_constraint'] = $get_invoice['Volume'];
            $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
            $info_product['code_product'] = "customvolume";
            $info_product['Service_time'] = $get_invoice['Service_time'];
            $info_product['price_product'] = $get_invoice['price_product'];
        }
        $username_ac = $get_invoice['username'];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $get_invoice['Service_location'], "select");
        $date = strtotime("+" . $get_invoice['Service_time'] . "days");
        if (intval($get_invoice['Service_time']) == 0) {
            $timestamp = 0;
        } else {
            $timestamp = strtotime(date("Y-m-d H:i:s", $date));
        }
        $datac = array(
            'expire' => $timestamp,
            'data_limit' => $get_invoice['Volume'] * pow(1024, 3),
            'from_id' => $Balance_id['id'],
            'username' => $Balance_id['username'],
            'type' => 'buy'
        );
        $invoiceStatusBefore = $get_invoice['Status'] ?? null;
        $claimInvoice = $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND Status <> 'active'");
        $claimInvoice->execute([$get_invoice['id_invoice']]);
        clearSelectCache('invoice');
        if ($claimInvoice->rowCount() === 0) {
            addBalance($Balance_id['id'], $orderPrice);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), $keyboard, 'HTML');
            return;
        }
        $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_ac, $datac);
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            $errText = is_string($dataoutput['msg'] ?? null) ? $dataoutput['msg'] : json_encode($dataoutput['msg'] ?? $dataoutput ?? 'unknown error', JSON_UNESCAPED_UNICODE);
            update("invoice", "Status", "pending_delivery", "id_invoice", $get_invoice['id_invoice']);
            markPaymentDeliveryStatus($order_id, 'queued', true);
            if ($isRetry) {
                throw new RuntimeException('Panel createUser failed: ' . $errText);
            }
            sendmessage(
                (string) $Balance_id['id'],
                "⏳ <b>پرداخت شما با موفقیت تأیید شد!</b>\n\nبه دلیل اختلال موقت سرور، سفارش شما (کد پیگیری: <code>" . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . "</code>) در <b>صف تحویل خودکار</b> ثبت شد.\n✅ نیازی به انجام کار دیگری نیست؛ به محض اتصال مجدد پنل، سرویس به‌صورت خودکار برایتان ارسال خواهد شد.",
                $keyboard,
                'HTML'
            );
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorConfigCreate'], $errText, $Balance_id['id'], $Balance_id['username'], $marzban_list_get['name_panel'])
                . "\n\n⏳ <b>سفارش <code>" . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . "</code> در صف تحویل خودکار ثبت شد و به محض اتصال پنل ارسال می‌شود.</b>";
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $deliveryQueueTopic,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        markPaymentDeliveryStatus($order_id, 'done', true);
        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['viewTutorial'], 'callback_data' => "helpbtn"],
                ]
            ]
        ]);
        $output_config_link = "";
        $config = "";
        if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $link) {
                $config .= "\n" . $link;
            }
        }
        $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
        if (intval($get_invoice['Service_time']) == 0)
            $get_invoice['Service_time'] = $textbotlang['users']['status']['unlimited'];
        $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $get_invoice['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $get_invoice['Service_time'], $textcreatuser);
        if (function_exists('bot_t')) {
            $textcreatuser .= bot_t('order_tracking_line', (string) ($Balance_id['lang'] ?? 'fa'), ['code' => htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8')]);
        }
        $volFmtDp = formatVolumeGb($get_invoice['Volume']);
        $textcreatuser = stripVolumeTrailingUnit(str_replace('{volume}', $volFmtDp['text'], $textcreatuser), $volFmtDp['has_unit']);
        $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links}', $config, $textcreatuser);
        $textcreatuser = str_replace('{links2}', "{$output_config_link}", $textcreatuser);
        if ($marzban_list_get['type'] == "Manualsale" || $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
            $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
            update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $get_invoice['id_invoice']);
        }
        sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $get_invoice['id_invoice'], $get_invoice['id_user'], $image, wireguard: $dataoutput['wireguard'] ?? []);
        // Feature 1 (No-Lose Reward Box) & Feature 7 (Beginner/Gift Delivery Card)
        try {
            if (is_file(__DIR__ . '/core/CustomerDelightService.php')) {
                require_once __DIR__ . '/core/CustomerDelightService.php';
                $uLangDp = (string) ($Balance_id['lang'] ?? 'fa');
                $postRows = [];
                if (delight_create_reward_box($pdo, (string) $get_invoice['id_invoice'], (string) $get_invoice['id_user'])) {
                    $postRows[] = [delight_reward_box_button((string) $get_invoice['id_invoice'], $uLangDp)];
                }
                if (bot_feature_enabled('feature_gift_card', true)) {
                    $postRows[] = [['text' => delight_t('btn_gift_card_post', $uLangDp), 'callback_data' => 'gift_card_' . $get_invoice['id_invoice'], 'style' => 'primary']];
                }
                if (!empty($postRows)) {
                    sendmessage($get_invoice['id_user'], delight_t('post_delivered', $uLangDp), json_encode(['inline_keyboard' => $postRows], JSON_UNESCAPED_UNICODE), 'HTML');
                }
            }
        } catch (Throwable $e) {
            error_log('post_purchase_delight error: ' . $e->getMessage());
        }
        // Feature 5 (24h Two-Person Group Buy automatic cashback settlement)
        try {
            if (bot_feature_enabled('feature_group_buy', true) && is_file(__DIR__ . '/core/GrowthService.php')) {
                require_once __DIR__ . '/core/GrowthService.php';
                require_once __DIR__ . '/core/DelightI18n.php';
                $gbRes = growth_settle_group_buy($pdo, (string) $get_invoice['id_user'], (string) $get_invoice['id_invoice'], (int) $orderPrice);
                if (!empty($gbRes['ok'])) {
                    $cbFmt = number_format((int) $gbRes['cashback']);
                    $pctGb = (int) $gbRes['discount_pct'];
                    $pLang = (string) ($Balance_id['lang'] ?? 'fa');
                    $crRow = select('user', 'lang', 'id', $gbRes['creator_user_id'], 'select');
                    $cLang = is_array($crRow) ? (string) ($crRow['lang'] ?? 'fa') : 'fa';
                    sendmessage($gbRes['partner_user_id'], delight_t('gb_settled_partner', $pLang, ['cb' => $cbFmt, 'pct' => $pctGb]), null, 'HTML');
                    sendmessage($gbRes['creator_user_id'], delight_t('gb_settled_creator', $cLang, ['cb' => $cbFmt, 'pct' => $pctGb]), null, 'HTML');
                    if (!empty($setting['Channel_Report'])) {
                        $rwTopic = config_get('topic', 'rewardreport') ?: ($otherreport ?? null);
                        $gbRep = "👥 <b>گزارش پاداش کش‌بک خرید دونفره</b>\n\n"
                            . "🎟 کد گروهی: <code>{$gbRes['token']}</code>\n"
                            . "👤 دعوت‌کننده: <code>{$gbRes['creator_user_id']}</code>\n"
                            . "👤 خریدار: <code>{$gbRes['partner_user_id']}</code>\n"
                            . "💰 کش‌بک هر نفر: <b>{$cbFmt} تومان</b> ({$pctGb}٪)";
                        telegram('sendmessage', [
                            'chat_id'           => $setting['Channel_Report'],
                            'message_thread_id' => $rwTopic ?: null,
                            'text'              => $gbRep,
                            'parse_mode'        => 'HTML',
                        ]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('group_buy_settle error: ' . $e->getMessage());
        }
        if (!empty($get_invoice['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsed'], $Balance_id['username'], $Balance_id['id'], $get_invoice['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
        }
        $affiliatescommission = select("affiliates", "*", null, null, "select");
        $marzbanporsant_one_buy = select("affiliates", "*", null, null, "select");
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND Status != 'Unpaid'");
        $stmt->bindParam(':id_user', $Balance_id['id']);
        $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
        $stmt->execute();
        $countinvoice = $stmt->rowCount();
        if ($affiliatescommission['status_commission'] == "oncommission" && ($Balance_id['affiliates'] != null && intval($Balance_id['affiliates']) != 0)) {
            if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
                if ($countinvoice <= 1) {
                    $result = affiliateCommissionAmount($orderPrice, $setting);
                    if ($result <= 0) {
                        $result = 0;
                    } else {
                        $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                            sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                            $scorenew = $user_Balance['score'] + 2;
                            update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                        }
                        $dateacc = date('Y/m/d H:i:s');
                        addBalance($Balance_id['affiliates'], $result);
                        $resultFmt = number_format($result);
                        $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn'], $resultFmt);
                        $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn'], $resultFmt, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                        if (strlen($setting['Channel_Report']) > 0) {
                            telegram('sendmessage', [
                                'chat_id' => $setting['Channel_Report'],
                                'message_thread_id' => $porsantreport,
                                'text' => $textreportport,
                                'parse_mode' => "HTML"
                            ]);
                        }
                        sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
                    }
                }
            } else {

                $result = affiliateCommissionAmount($orderPrice, $setting);
                if ($result > 0) {
                    $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                    if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                        sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                        $scorenew = $user_Balance['score'] + 2;
                        update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                    }
                    $dateacc = date('Y/m/d H:i:s');
                    addBalance($Balance_id['affiliates'], $result);
                    $resultFmt = number_format($result);
                    $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn2'], $resultFmt);
                    $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn2'], $resultFmt, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $porsantreport,
                            'text' => $textreportport,
                            'parse_mode' => "HTML"
                        ]);
                    }
                    sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
                }
            }
        }
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($Balance_id['number_username']) + 1;
            update("user", "number_username", $value, "id", $Balance_id['id']);
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
                $value = intval($setting['numbercount']) + 1;
                config_set('setting', "numbercount", $value);
            }
        }
        $balanceformatsell = select("user", "Balance", "id", $get_invoice['id_user'], "select")['Balance'];
        $balanceformatsell = number_format($balanceformatsell, 0);
        $balancebefore = number_format($Balance_id['Balance'], 0);
        $timejalali = jdate('Y/m/d H:i:s');
        $textonebuy = "";
        if ($countinvoice == 1) {
            $textonebuy = $textbotlang['common']['labels']['firstPurchaseAlt'];
        }
        $Response = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $Balance_id['id']],
                ],
            ]
        ]);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreatedAfterPay'], $textonebuy, $Balance_id['id'], $Balance_id['username'], $username_ac, $get_invoice['Service_location'], $get_invoice['Service_time'], $get_invoice['name_product'], $get_invoice['Volume'], $balancebefore, $balanceformatsell, $get_invoice['id_invoice'], $Balance_id['agent'], $Balance_id['number'], $get_invoice['price_product'], $Payment_report['price'], $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $buyreport,
                'text' => $text_report,
                'parse_mode' => "HTML",
                'reply_markup' => $Response
            ]);
        }
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            update("invoice", "Status", "active", "id_invoice", $get_invoice['id_invoice']);
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedService'], $username_ac, $get_invoice['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extend_user") {
        $balanceformatsell = number_format(select("user", "Balance", "id", $Balance_id['id'], "select")['Balance'], 0);
        $usernamepanel = $service_order['username'];
        $codeproduct = $serviceParams['code_product'] ?? null;
        $targetPanelName = !empty($serviceParams['target_panel']) ? (string) $serviceParams['target_panel'] : (string) $nameloc['Service_location'];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $targetPanelName, "select");
        if (!$marzban_list_get) {
            $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        }
        if ($codeproduct == "custom_volume") {
            $prodcut['code_product'] = "custom_volume";
            $prodcut['name_product'] = $nameloc['name_product'];
            $prodcut['price_product'] = $service_order['price'];
            $prodcut['Service_time'] = $serviceParams['Service_time'];
            $prodcut['Volume_constraint'] = $serviceParams['volumebuy'];
        } else {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :mp2 OR Location = '/all') AND agent= :mp3 AND code_product = :mp4");
            $stmt->execute([':mp2' => $marzban_list_get['name_panel'], ':mp3' => $Balance_id['agent'], ':mp4' => $codeproduct]);
            $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$prodcut) {
                $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :mp4 LIMIT 1");
                $stmt->execute([':mp4' => $codeproduct]);
                $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
        if ($nameloc['name_product'] == $textbotlang['common']['labels']['testServiceFn']) {
            update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']);
            update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']);
        }
        $extend = execute_service_renewal($pdo, $ManagePanel, $nameloc, $prodcut, $marzban_list_get, $Balance_id);
        if (empty($extend['status'])) {
            $errText = is_string($extend['msg'] ?? null) ? $extend['msg'] : json_encode($extend['msg'] ?? 'unknown error', JSON_UNESCAPED_UNICODE);
            update("service_other", "output", json_encode($extend, JSON_UNESCAPED_UNICODE), "id", $service_order['id']);
            update("service_other", "status", "pending_delivery", "id", $service_order['id']);
            markPaymentDeliveryStatus($order_id, 'queued', true);
            if ($isRetry) {
                throw new RuntimeException('Panel extend failed: ' . $errText);
            }
            sendmessage(
                (string) $Balance_id['id'],
                "⏳ <b>پرداخت تمدید شما تأیید شد!</b>\n\nبه دلیل اختلال موقت سرور، تمدید سرویس <code>" . htmlspecialchars((string) $nameloc['username'], ENT_QUOTES, 'UTF-8') . "</code> در <b>صف تحویل خودکار</b> ثبت شد و به محض اتصال مجدد پنل به‌صورت خودکار اعمال می‌شود.",
                $keyboard,
                'HTML'
            );
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorRenewServiceFn'], $marzban_list_get['name_panel'], $nameloc['username'], $errText)
                . "\n\n⏳ <b>سفارش <code>" . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . "</code> در صف تحویل خودکار ثبت شد.</b>";
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $deliveryQueueTopic,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        markPaymentDeliveryStatus($order_id, 'done', true);
        $usernamepanel = (string) ($extend['username'] ?? $usernamepanel);
        $migratedPanel = !empty($extend['migrated']);
        $newSubLink = (string) ($extend['subscription_url'] ?? '');

        update("service_other", "output", json_encode($extend), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        if (!empty($serviceParams['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsedFn'], $Balance_id['username'], $Balance_id['id'], $serviceParams['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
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
        if ($Balance_id['agent'] == "f") {
            $valurcashbackextend = config_get('shop', "chashbackextend");
        } else {
            $valurcashbackextend = json_decode(config_get('shop', "chashbackextend_agent"), true)[$Balance_id['agent']];
        }
        if (intval($valurcashbackextend) != 0) {
            $result = ($orderPrice * $valurcashbackextend) / 100;
            addBalance($Balance_id['id'], $result);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['extend']['giftChargedFn'], $result), null, 'HTML');
        }
        $priceproductformat = number_format($prodcut['price_product']);
        $textextend = sprintf($textbotlang['users']['extend']['successFn'], $usernamepanel, $prodcut['name_product'], $priceproductformat);
        if ($migratedPanel && $newSubLink !== '') {
            $textextend .= "\n\n🔄 <b>سرویس شما با موفقیت به پنل جدید منتقل شد.</b>\n"
                . "🏷 نام کاربری جدید: <code>" . htmlspecialchars($usernamepanel, ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "🔗 لینک اشتراک جدید:\n<code>" . htmlspecialchars($newSubLink, ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "⚠️ لطفاً لینک جدید را در اپلیکیشن خود جایگزین کنید.";
        }
        sendmessage($Balance_id['id'], $textextend, $keyboardextendfnished, 'HTML');
        if ($migratedPanel && !empty($extend['wireguard'])) {
            sendWireguardFiles($Balance_id['id'], $extend['wireguard'], $usernamepanel);
        }
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 2;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $timejalali = jdate('Y/m/d H:i:s');
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewedFn'], $Balance_id['id'], $Balance_id['username'], $usernamepanel, $marzban_list_get['name_panel'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $priceproductformat, $balanceformatsell, $timejalali);
        if ($migratedPanel) {
            $text_report .= "\n🔄 <b>انتقال پنل:</b> " . htmlspecialchars((string) $nameloc['Service_location'], ENT_QUOTES, 'UTF-8') . " ⬅️ " . htmlspecialchars((string) $marzban_list_get['name_panel'], ENT_QUOTES, 'UTF-8');
        }
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {

            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedRenew'], $usernamepanel, $prodcut['name_product'], $nameloc['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volume = $serviceParams['volume_value'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $extra_volume = $ManagePanel->extra_volume($nameloc['username'], $marzban_list_get['code_panel'], $volume);
        if ($extra_volume['status'] == false) {
            $errText = is_string($extra_volume['msg'] ?? null) ? $extra_volume['msg'] : json_encode($extra_volume['msg'] ?? 'unknown error', JSON_UNESCAPED_UNICODE);
            update("service_other", "output", json_encode($extra_volume, JSON_UNESCAPED_UNICODE), "id", $service_order['id']);
            update("service_other", "status", "pending_delivery", "id", $service_order['id']);
            markPaymentDeliveryStatus($order_id, 'queued', true);
            if ($isRetry) {
                throw new RuntimeException('Panel extra_volume failed: ' . $errText);
            }
            sendmessage(
                (string) $Balance_id['id'],
                "⏳ <b>پرداخت حجم اضافه شما تأیید شد!</b>\n\nبه دلیل اختلال موقت سرور، سفارش شما در <b>صف تحویل خودکار</b> ثبت شد و به محض اتصال مجدد پنل به‌صورت خودکار اعمال می‌شود.",
                $keyboard,
                'HTML'
            );
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraVolumeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $errText)
                . "\n\n⏳ <b>سفارش <code>" . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . "</code> در صف تحویل خودکار ثبت شد.</b>";
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $deliveryQueueTopic,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        markPaymentDeliveryStatus($order_id, 'done', true);
        update("service_other", "output", json_encode($extra_volume), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price'], 0);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textvolume = sprintf($textbotlang['users']['extraVolume']['successFn'], $usernamepanel, $volume, $volumesformat);
        sendmessage($Balance_id['id'], $textvolume, $keyboardextrafnished, 'HTML');
        $volumes = $volume;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraVolume'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraVolumeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel, $Balance_id['Balance']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
    } elseif ($orderType == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $tmieextra = $serviceParams['day'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $extra_time = $ManagePanel->extra_time($nameloc['username'], $marzban_list_get['code_panel'], $tmieextra);
        if ($extra_time['status'] == false) {
            $errText = is_string($extra_time['msg'] ?? null) ? $extra_time['msg'] : json_encode($extra_time['msg'] ?? 'unknown error', JSON_UNESCAPED_UNICODE);
            update("service_other", "output", json_encode($extra_time, JSON_UNESCAPED_UNICODE), "id", $service_order['id']);
            update("service_other", "status", "pending_delivery", "id", $service_order['id']);
            markPaymentDeliveryStatus($order_id, 'queued', true);
            if ($isRetry) {
                throw new RuntimeException('Panel extra_time failed: ' . $errText);
            }
            sendmessage(
                (string) $Balance_id['id'],
                "⏳ <b>پرداخت زمان اضافه شما تأیید شد!</b>\n\nبه دلیل اختلال موقت سرور، سفارش شما در <b>صف تحویل خودکار</b> ثبت شد و به محض اتصال مجدد پنل به‌صورت خودکار اعمال می‌شود.",
                $keyboard,
                'HTML'
            );
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraTimeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $errText)
                . "\n\n⏳ <b>سفارش <code>" . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . "</code> در صف تحویل خودکار ثبت شد.</b>";
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $deliveryQueueTopic,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        markPaymentDeliveryStatus($order_id, 'done', true);
        update("service_other", "output", json_encode($extra_time), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price']);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textextratime = sprintf($textbotlang['users']['extraTime']['successFn'], $usernamepanel, $tmieextra, $volumesformat);
        sendmessage($Balance_id['id'], $textextratime, $keyboardextrafnished, 'HTML');
        $volumes = $tmieextra;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraTime'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraTimeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
            ]);
        }
    } else {
        addBalance($Payment_report['id_user'], intval($Payment_report['price']));
        update("payment_report", "payment_Status", "paid", "id_order", $Payment_report['id_order']);
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalanceFn'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $format_price_cart, $Balance_id['Balance'], $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        sendmessage($Payment_report['id_user'], sprintf($textbotlang['users']['Balance']['chargedThanks'], $Payment_report['price'], $Payment_report['id_order']), null, 'HTML');
    }
}
function checkConnection($address, $port)
{
    $socket = @stream_socket_client("tcp://$address:$port", $errno, $errstr, 5);
    if ($socket) {
        fclose($socket);
        return true;
    } else {
        return false;
    }
}
function savedata($type, $namefiled, $valuefiled)
{
    global $from_id;
    if ($type == "clear") {
        $datauser = [];
        $datauser[$namefiled] = $valuefiled;
        $data = json_encode($datauser);
        update("user", "Processing_value", $data, "id", $from_id);
    } elseif ($type == "save") {
        $userdata = select("user", "*", "id", $from_id, "select");
        // Processing_value must be a JSON object string. It can also be null, "", or a
        // plain scalar left over from older flows — those decode to null/int/string.
        $dataperevieos = json_decode((string) ($userdata['Processing_value'] ?? ''), true);
        if (!is_array($dataperevieos)) {
            $dataperevieos = [];
        }
        $dataperevieos[$namefiled] = $valuefiled;
        update("user", "Processing_value", json_encode($dataperevieos), "id", $from_id);
    }
}
function finishAddPanel()
{
    global $pdo, $from_id, $textbotlang, $keyboardadmin;
    $userdata = json_decode(select("user", "Processing_value", "id", $from_id, "select")['Processing_value'], true);
    $defaultPrice = json_encode(['f' => "4000", 'n' => "4000", 'n2' => "4000"]);
    $defaultMain = json_encode(['f' => "1", 'n' => "1", 'n2' => "1"]);
    $defaultMax = json_encode(['f' => "1000", 'n' => "1000", 'n2' => "1000"]);
    $panelData = [
        'code_panel' => bin2hex(random_bytes(2)),
        'name_panel' => $userdata['namepanel'],
        'sublink' => "onsublink",
        'config' => "offconfig",
        'MethodUsername' => "numericIdRandom",
        'TestAccount' => "ONTestAccount",
        'status' => "active",
        'limit_panel' => "unlimited",
        'namecustom' => "none",
        'Methodextend' => "resetVolumeTime",
        'type' => $userdata['type'] == "pasarguard" ? "marzban" : $userdata['type'],
        'conecton' => "offconecton",
        'inboundid' => "1",
        'agent' => "all",
        'inbound_deactive' => "1",
        'inboundstatus' => "offinbounddisable",
        'url_panel' => $userdata['url_panel'],
        'linksubx' => $userdata['url_panel'],
        'username_panel' => $userdata['username'],
        'password_panel' => $userdata['password'],
        'time_usertest' => "1",
        'val_usertest' => "100",
        'priceextravolume' => $defaultPrice,
        'priceextratime' => $defaultPrice,
        'pricecustomvolume' => $defaultPrice,
        'pricecustomtime' => $defaultPrice,
        'mainvolume' => $defaultMain,
        'maxvolume' => $defaultMax,
        'maintime' => $defaultMain,
        'maxtime' => $defaultMax,
        'status_extend' => "on_extend",
        'subvip' => "offsubvip",
        'changeloc' => "offchangeloc",
        'customvolume' => json_encode(['f' => "0", 'n' => "0", 'n2' => "0"]),
        'on_hold_test' => "1",
        'version_panel' => $userdata['type'] == "pasarguard" ? "1" : "0",
    ];
    $stmt = $pdo->prepare("INSERT INTO marzban_panel (" . implode(',', array_keys($panelData)) . ") VALUES (:" . implode(', :', array_keys($panelData)) . ")");
    $stmt->execute($panelData);
    $pdo->prepare("UPDATE marzban_panel SET display_order = id WHERE id = ?")->execute([$pdo->lastInsertId()]);
    step("home", $from_id);
    sendmessage($from_id, $textbotlang['Admin']['managepanel']['addedPanel'] . " 🥳", $keyboardadmin, 'HTML');
    $panelNotes = [
        "x-ui_single" => "noteSetInboundAndDomain",
        "marzban" => "noteSetProtocolInbound",
        "WGDashboard" => "noteSetInboundId",
        "ibsng" => "noteSetGroupNameIbsng",
        "mikrotik" => "noteMikrotikAccounting",
        "hiddify" => "noteSetAdminUuid",
    ];
    if (isset($panelNotes[$panelData['type']])) {
        sendmessage($from_id, $textbotlang['Admin']['managepanel'][$panelNotes[$panelData['type']]], null, 'HTML');
    }
}
function addFieldToTable($tableName, $fieldName, $defaultValue = null, $datatype = "VARCHAR(500)")
{
    global $pdo;

    assertSqlIdentifier($tableName);
    assertSqlIdentifier($fieldName);
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM information_schema.tables WHERE table_name = :tableName");
    $stmt->bindParam(':tableName', $tableName);
    $stmt->execute();
    $tableExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tableExists['count'] == 0)
        return;
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$pdo->query("SELECT DATABASE()")->fetchColumn(), $tableName, $fieldName]);
    $filedExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($filedExists['count'] != 0)
        return;
    $query = "ALTER TABLE $tableName ADD $fieldName $datatype";
    $statement = $pdo->prepare($query);
    $statement->execute();
    if ($defaultValue != null) {
        $stmt = $pdo->prepare("UPDATE $tableName SET $fieldName= ?");
        $stmt->bindParam(1, $defaultValue);
        $stmt->execute();
    }
}
function outtypepanel($typepanel, $message)
{
    global $from_id, $panelOptions;
    if (isset($panelOptions[$typepanel])) {
        sendmessage($from_id, $message, $panelOptions[$typepanel], 'HTML');
    }
}

function addBackgroundImage($urlimage, $qrCodeResult, $backgroundPath)
{
    if (!file_exists($backgroundPath)) {
        error_log("addBackgroundImage: File not found at $backgroundPath");
        file_put_contents($urlimage, $qrCodeResult->getString());
        return;
    }

    $qrString = $qrCodeResult->getString();
    $qrCodeImage = imagecreatefromstring($qrString);
    if (!$qrCodeImage) {
        error_log("addBackgroundImage: Failed to create QR Code resource");
        return;
    }

    $backgroundImage = null;

    try {
        $backgroundImage = imagecreatefromjpeg($backgroundPath);
    } catch (Throwable $t) {
        error_log("addBackgroundImage::EXCEPTION loading image: " . $t->getMessage());
    }

    if (!$backgroundImage) {
        $lastError = error_get_last();
        error_log("addBackgroundImage::System Error: " . $lastError['message']);

        imagepng($qrCodeImage, $urlimage);
        return;
    }

    $qrCodeWidth = imagesx($qrCodeImage);
    $qrCodeHeight = imagesy($qrCodeImage);
    $backgroundWidth = imagesx($backgroundImage);
    $backgroundHeight = imagesy($backgroundImage);

    $x = ($backgroundWidth - $qrCodeWidth) / 2;
    $y = ($backgroundHeight - $qrCodeHeight) / 2;

    imagecopy($backgroundImage, $qrCodeImage, $x, $y, 0, 0, $qrCodeWidth, $qrCodeHeight);

    if (!@imagepng($backgroundImage, $urlimage)) {
        error_log("addBackgroundImage: Failed to write image to $urlimage");
        @file_put_contents($urlimage, $qrString);
    }

}

function isCloudflareIp(string $ip): bool
{
    $cfRanges = [
        ['173.245.48.0', '173.245.63.255'],
        ['103.21.244.0', '103.21.247.255'],
        ['103.22.200.0', '103.22.203.255'],
        ['103.31.4.0', '103.31.7.255'],
        ['141.101.64.0', '141.101.127.255'],
        ['108.162.192.0', '108.162.255.255'],
        ['190.93.240.0', '190.93.255.255'],
        ['188.114.96.0', '188.114.111.255'],
        ['197.234.240.0', '197.234.243.255'],
        ['198.41.128.0', '198.41.255.255'],
        ['162.158.0.0', '162.159.255.255'],
        ['104.16.0.0', '104.23.255.255'],
        ['104.24.0.0', '104.27.255.255'],
        ['172.64.0.0', '172.71.255.255'],
        ['131.0.72.0', '131.0.75.255'],
        ['2400:cb00::', '2400:cb00:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2606:4700::', '2606:4700:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2803:f800::', '2803:f800:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2405:b500::', '2405:b500:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2405:8100::', '2405:8100:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2a06:98c0::', '2a06:98c7:ffff:ffff:ffff:ffff:ffff:ffff'],
        ['2c0f:f248::', '2c0f:f248:ffff:ffff:ffff:ffff:ffff:ffff'],
    ];
    foreach ($cfRanges as $r) {
        if (isClientIpInRange($ip, $r[0], $r[1])) {
            return true;
        }
    }
    return false;
}

function checktelegramip()
{
    $remoteIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteIp === '' || !filter_var($remoteIp, FILTER_VALIDATE_IP)) {
        return false;
    }

    // Trust CF-Connecting-IP only when the direct peer is verified inside Cloudflare's official IP ranges
    $clientIp = $remoteIp;
    $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) && isCloudflareIp($remoteIp)) {
        $clientIp = $cfIp;
    }

    $telegramIpRanges = [
        ['lower' => '149.154.160.0', 'upper' => '149.154.175.255'],
        ['lower' => '91.108.4.0', 'upper' => '91.108.7.255'],
        ['lower' => '2001:67c:4e8::', 'upper' => '2001:67c:4e8:ffff:ffff:ffff:ffff:ffff']
    ];

    foreach ($telegramIpRanges as $range) {
        if (isClientIpInRange($clientIp, $range['lower'], $range['upper'])) {
            return true;
        }
    }

    return false;
}

function isClientIpInRange($clientIp, $lowerBound, $upperBound)
{
    $clientPacked = inet_pton($clientIp);
    $lowerPacked = inet_pton($lowerBound);
    $upperPacked = inet_pton($upperBound);

    if ($clientPacked === false || $lowerPacked === false || $upperPacked === false) {
        return false;
    }

    $length = strlen($clientPacked);
    if ($length !== strlen($lowerPacked) || $length !== strlen($upperPacked)) {
        return false;
    }

    return strcmp($clientPacked, $lowerPacked) >= 0 && strcmp($clientPacked, $upperPacked) <= 0;
}

function webhookSecretMatches($secret)
{
    $secret = (string) $secret;
    if ($secret === '') {
        return false;
    }
    $headerToken = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if ($headerToken !== '' && hash_equals($secret, $headerToken)) {
        return true;
    }
    $received = $_GET['secret'] ?? '';
    return is_string($received) && $received !== '' && hash_equals($secret, $received);
}

function ensureWebhookSecret()
{
    global $domainhosts;

    $stored = (string) (config_all('setting')['webhook_secret'] ?? '');
    if ($stored !== '') {
        return ['secret' => $stored, 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    config_set('setting', "webhook_secret", $secret);

    $stored = (string) (config_all('setting', true)['webhook_secret'] ?? '');
    if ($stored !== '') {
        $secret = $stored;
    }

    telegram('setWebhook', [
        'url' => "https://$domainhosts/index.php",
        'secret_token' => $secret,
    ]);

    return ['secret' => $secret, 'created' => true];
}

function setAgentWebhook($token, $id_user, $username, $secret)
{
    global $domainhosts;

    return telegram('setWebhook', [
        'url' => "https://$domainhosts/vpnbot/{$id_user}{$username}/index.php?secret=$secret",
    ], $token);
}

function ensureAgentWebhookSecret($bot)
{
    $secret = (string) ($bot['webhook_secret'] ?? '');
    if ($secret !== '') {
        return ['secret' => $secret, 'created' => false];
    }

    if (empty($bot['bot_token'])) {
        return ['secret' => '', 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    update("botsaz", "webhook_secret", $secret, "bot_token", $bot['bot_token']);
    setAgentWebhook($bot['bot_token'], $bot['id_user'], $bot['username'], $secret);

    return ['secret' => $secret, 'created' => true];
}

function addCronIfNotExists($cronCommand)
{
    $commands = is_array($cronCommand) ? $cronCommand : [$cronCommand];
    $commands = array_values(array_filter(array_map('trim', $commands), static function ($command) {
        return $command !== '';
    }));

    if (empty($commands)) {
        return true;
    }

    $logContext = implode('; ', $commands);

    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        error_log('crontab executable not found; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $existingCronJobs = runShellCommand(sprintf('%s -l 2>/dev/null', escapeshellarg($crontabBinary)));
    $existingCronJobs = trim((string) $existingCronJobs);
    $cronLines = $existingCronJobs === '' ? [] : preg_split('/\r?\n/', $existingCronJobs);
    $cronLines = array_values(array_filter(array_map('trim', $cronLines), static function ($line) {
        return $line !== ''
            && stripos($line, 'no crontab for') !== 0;
    }));

    $newLineAdded = false;
    foreach ($commands as $command) {
        if (!in_array($command, $cronLines, true)) {
            $cronLines[] = $command;
            $newLineAdded = true;
        }
    }

    if (!$newLineAdded) {
        return true;
    }

    $cronLines = array_values(array_unique($cronLines));
    $cronContent = implode(PHP_EOL, $cronLines) . PHP_EOL;

    $temporaryFile = tempnam(sys_get_temp_dir(), 'cron');
    if ($temporaryFile === false) {
        error_log('Unable to create temporary file for cron job registration.');
        return false;
    }

    if (file_put_contents($temporaryFile, $cronContent) === false) {
        error_log('Unable to write cron configuration to temporary file: ' . $temporaryFile);
        unlink($temporaryFile);
        return false;
    }

    $applyMarker = 'MIRZA_CRON_OK';
    $applyOutput = runShellCommand(sprintf(
        '%s %s >/dev/null 2>&1 && echo %s',
        escapeshellarg($crontabBinary),
        escapeshellarg($temporaryFile),
        $applyMarker
    ));
    unlink($temporaryFile);

    if (strpos((string) $applyOutput, $applyMarker) === false) {
        error_log('crontab install failed; unable to register cron job(s): ' . $logContext);
        return false;
    }

    return true;
}

function removeCron($pattern)
{
    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        return false;
    }

    $crontab = escapeshellarg($crontabBinary);
    if (strpos((string) runShellCommand("$crontab -l 2>/dev/null"), $pattern) === false) {
        return true;
    }

    runShellCommand("$crontab -l 2>/dev/null | grep -vF " . escapeshellarg($pattern) . " | $crontab -");
    return true;
}

function activecron()
{
    global $domainhosts;

    if (!is_string($domainhosts) || $domainhosts === '') {
        return;
    }

    require_once __DIR__ . '/cronbot/jobs.php';

    removeCron("https://$domainhosts/cronbot/");
    removeCron(__DIR__ . '/cronbot/');

    addCronIfNotExists(mirza_cron_dispatcher_command($domainhosts));
}
function createInvoice($amount)
{
    $PaySetting = config_get('pay', "apiiranpay");
    $walletaddress = config_get('pay', "walletaddress");

    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => array('amount' => $amount, 'address' => $walletaddress, 'base' => 'trx'),
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function verifpay($id)
{
    $PaySetting = config_get('pay', "apiiranpay");
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/status?id=' . $id,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);


    return $response;
}
function createInvoiceiranpay1($amount, $id_invoice)
{
    global $domainhosts;
    $PaySetting = config_get('pay', "marchent_floypay");
    $curl = curl_init();
    $amount = intval($amount);
    $data = [
        "ApiKey" => $PaySetting,
        "Hash_id" => $id_invoice,
        "Amount" => $amount . "0",
        "CallbackURL" => "https://$domainhosts/payment/iranpay1.php"
    ];
    curl_setopt_array($curl, array(
        CURLOPT_URL => "https://tetra98.com/api/create_order",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'accept: application/json',
            'Content-Type: application/json'
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function sanitizeUserName($userName)
{
    $forbiddenCharacters = [
        "'",
        "\"",
        "<",
        ">",
        "--",
        "#",
        ";",
        "\\",
        "%",
        "(",
        ")"
    ];

    foreach ($forbiddenCharacters as $char) {
        $userName = str_replace($char, "", $userName);
    }

    return $userName;
}
function panelErrorText($rawError)
{
    global $textbotlang, $request_exec_timeout;
    if (is_array($rawError) || is_object($rawError)) {
        $raw = json_encode($rawError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $raw = trim((string) $rawError);
    }
    if ($raw === '') {
        $raw = 'unknown error';
    }
    error_log('Panel connection error: ' . $raw);
    $messages = $textbotlang['Admin']['managepanel']['panelConnection'] ?? [];
    if (empty($messages)) {
        return $raw;
    }
    $needle = strtolower($raw);
    if (str_contains($needle, 'timed out') || str_contains($needle, 'timeout') || str_contains($needle, 'operation too slow')) {
        $seconds = 0;
        if (preg_match('/after (\d+) milliseconds/', $needle, $matched)) {
            $seconds = (int) round(intval($matched[1]) / 1000);
        }
        if ($seconds < 1) {
            $seconds = (int) round(intval($request_exec_timeout ?: 10000) / 1000);
        }
        $text = sprintf($messages['timeout'], $seconds);
    } elseif (str_contains($needle, 'could not resolve') || str_contains($needle, 'name or service not known') || str_contains($needle, 'name lookup')) {
        $text = $messages['dns'];
    } elseif (str_contains($needle, 'connection refused') || str_contains($needle, 'failed to connect') || str_contains($needle, "couldn't connect") || str_contains($needle, 'connection reset')) {
        $text = $messages['refused'];
    } elseif (str_contains($needle, 'ssl') || str_contains($needle, 'certificate')) {
        $text = $messages['ssl'];
    } else {
        $text = $messages['generic'];
    }
    if (!empty($messages['detail'])) {
        $text .= sprintf($messages['detail'], htmlspecialchars($raw, ENT_NOQUOTES, 'UTF-8'));
    }
    return $text;
}
function panelProtocolsConfigured($rawProxies)
{
    $decoded = json_decode((string) $rawProxies, true);
    return is_array($decoded) && count($decoded) > 0;
}

function panelProtocolsMissingError($panelName = '')
{
    global $textbotlang;
    $panelName = (string) $panelName;
    $message = $textbotlang['Admin']['managepanel']['protocolsNotConfigured'] ?? null;
    if ($message === null) {
        $message = 'Protocols and inbounds are not configured for this location. Open panel management and run the protocol/inbound setup before selling.';
    }
    error_log('Panel protocols not configured' . ($panelName !== '' ? " [$panelName]" : ''));
    return array('error' => $message);
}
function absoluteSubscriptionUrl($subUrl, $panelUrl)
{
    $subUrl = trim((string) $subUrl);
    if ($subUrl === '') {
        return '';
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $subUrl)) {
        return $subUrl;
    }
    if ($subUrl[0] !== '/') {
        $firstSegment = explode('/', $subUrl)[0];
        if (preg_match('/[.:]/', $firstSegment)) {
            return $subUrl;
        }
    }
    return rtrim((string) $panelUrl, '/') . '/' . ltrim($subUrl, '/');
}
function normalizePanelUrl($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return $url;
    }
    $trimmed = rtrim($url, "/");
    return $trimmed === '' ? $url : $trimmed;
}
function publickey()
{
    $privateKey = sodium_crypto_box_keypair();
    $privateKeyEncoded = base64_encode(sodium_crypto_box_secretkey($privateKey));
    $publicKey = sodium_crypto_box_publickey($privateKey);
    $publicKeyEncoded = base64_encode($publicKey);
    $presharedKey = base64_encode(random_bytes(32));
    return [
        'private_key' => $privateKeyEncoded,
        'public_key' => $publicKeyEncoded,
        'preshared_key' => $presharedKey
    ];
}
function containsHtmlMarkup($value)
{
    if (!is_string($value)) {
        return false;
    }
    return strpos($value, '<') !== false;
}
function stripCustomEmojiTags($value)
{
    if (!is_string($value) || stripos($value, '<tg-emoji') === false) {
        return $value;
    }
    $stripped = preg_replace('#<tg-emoji\b[^>]*>(.*?)</tg-emoji>#isu', '$1', $value);
    return is_string($stripped) ? $stripped : $value;
}
function splitCustomEmojiLabel($value)
{
    $text = is_string($value) ? $value : '';
    if ($text === '' || stripos($text, '<tg-emoji') === false) {
        return ['text' => $text, 'icon' => ''];
    }
    $icon = '';
    $stripped = preg_replace_callback(
        '#<tg-emoji\b[^>]*\bemoji-id\s*=\s*"(\d+)"[^>]*>(.*?)</tg-emoji>#isu',
        function ($match) use (&$icon) {
            if ($icon === '') {
                $icon = $match[1];
                return '';
            }
            return $match[2];
        },
        $text
    );
    $fallback = stripCustomEmojiTags($text);
    if (!is_string($stripped)) {
        return ['text' => $fallback, 'icon' => ''];
    }
    $stripped = trim(preg_replace('/[ \t]+/u', ' ', stripCustomEmojiTags($stripped)));
    if ($stripped === '') {
        return ['text' => $fallback, 'icon' => ''];
    }
    return ['text' => $stripped, 'icon' => $icon];
}
function customEmojiLabelText($value)
{
    $label = splitCustomEmojiLabel($value);
    return $label['text'];
}
function customEmojiLabels($labels = null)
{
    static $map = [];
    if (is_array($labels)) {
        $map = $labels;
    }
    return $map;
}
function restoreCustomEmojiLabel($value)
{
    if (!is_string($value) || $value === '' || stripos($value, '<tg-emoji') !== false) {
        return $value;
    }
    $map = customEmojiLabels();
    return $map[$value] ?? $value;
}
function applyKeyboardLabels($rows, array $labels)
{
    if (!is_array($rows)) {
        return [];
    }
    foreach ($rows as $rowKey => $row) {
        if (!is_array($row)) {
            unset($rows[$rowKey]);
            continue;
        }
        foreach ($row as $btnKey => $button) {
            if (is_array($button) && isset($button['text']) && is_string($button['text']) && isset($labels[$button['text']])) {
                $rows[$rowKey][$btnKey]['text'] = $labels[$button['text']];
            }
        }
    }
    return array_values($rows);
}
function languagechange($path_dir = null, ?string $lang = null)
{
    global $from_id;
    if ($lang === null || $lang === '') {
        $user_lang = (!empty($from_id) && $from_id !== 0) ? select("user", "*", "id", $from_id) : false;
        $lang = (is_array($user_lang) && !empty($user_lang['lang'])) ? $user_lang['lang'] : 'fa';
    }
    $allowed = ['fa', 'en', 'ar', 'ru', 'zh'];
    if (!in_array($lang, $allowed, true))
        $lang = 'fa';
    $base_dir = $path_dir ?: __DIR__;
    $texts = require $base_dir . '/lang/' . $lang . '.php';
    if (is_array($texts))
        bottext_apply_overrides($texts, $lang);
    return $texts;
}
function bottext_apply_overrides(array &$base, $lang)
{
    $overrideFile = __DIR__ . '/lang/override/' . $lang . '.php';
    if (is_file($overrideFile) && is_array($overrideTexts = include $overrideFile))
        $base = array_replace_recursive($base, $overrideTexts);
    customEmojiLabels([]);
    $row = config_all('setting');
    $raw = is_array($row) ? ($row['text_edit'] ?? null) : null;
    if (!is_string($raw) || $raw === '')
        return;
    $map = json_decode($raw, true);
    if (!is_array($map))
        return;
    $langMap = $map[$lang] ?? null;
    if (!is_array($langMap))
        return;
    $emojiLabels = [];
    foreach ($langMap as $group => $pairs) {
        if (!is_array($pairs))
            continue;
        if (!isset($base[$group]) || !is_array($base[$group]))
            $base[$group] = [];
        foreach ($pairs as $k => $v) {
            if (!is_string($v))
                continue;
            $base[$group][$k] = $v;
            foreach ([customEmojiLabelText($v), stripCustomEmojiTags($v)] as $plain) {
                if (is_string($plain) && $plain !== $v && $plain !== '')
                    $emojiLabels[$plain] = $v;
            }
        }
    }
    customEmojiLabels($emojiLabels);
}
function extendMethodKeys()
{
    return ['resetVolumeTime', 'addTimeVolumeNextMonth', 'resetTimeAddVolume', 'resetVolumeAddTime', 'addTimeConvertVolume', 'smartRenew'];
}
function extendMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    foreach (['fa', 'en', 'ru', 'zh', 'ar'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (extendMethodKeys() as $key) {
            $label = $texts['keyboard'][$key] ?? null;
            if (is_string($label) && trim($label) !== '')
                $labels[trim($label)] = $key;
        }
    }
    $legacyLabels = [
        'اضافه شدن زمان و تبدیل حجم کل به حجم باقی مانده' => 'addTimeConvertVolume',
        'اضافه شدن زمان و حجم به ماه بعد' => 'addTimeVolumeNextMonth',
        'ریست زمان و اضافه کردن حجم قبلی' => 'resetTimeAddVolume',
        'ریست شدن حجم و اضافه شدن زمان' => 'resetVolumeAddTime',
        'Adding time and converting total volume to remaining volume' => 'addTimeConvertVolume',
        'Adding time and volume to the next month' => 'addTimeVolumeNextMonth',
        'Reset time and add previous volume' => 'resetTimeAddVolume',
        'Reset volume and add time' => 'resetVolumeAddTime',
        'Добавление времени и преобразование общего объёма в остаточный' => 'addTimeConvertVolume',
        'Добавление времени и объёма на следующий месяц' => 'addTimeVolumeNextMonth',
        'Сброс времени и добавление предыдущего объёма' => 'resetTimeAddVolume',
        'Сброс объёма и добавление времени' => 'resetVolumeAddTime',
        '添加时间并将总流量转换为剩余流量' => 'addTimeConvertVolume',
        '将时间和流量添加到下个月' => 'addTimeVolumeNextMonth',
        '重置时间并添加之前的流量' => 'resetTimeAddVolume',
        '重置流量并添加时间' => 'resetVolumeAddTime',
    ];
    $labels += $legacyLabels;
    return $labels;
}
function extendMethodKey($value, $default = 'resetVolumeTime')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, extendMethodKeys(), true))
        return $value;
    $labels = extendMethodLabels();
    return $labels[$value] ?? $default;
}
function usernameMethodKeys()
{
    return ['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'];
}
function usernameMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    $aliases = [
        'customUsername' => ['users.customusername'],
        'agentCustomTextSequential' => ['keyboard.usernameMethodAgentCustom'],
    ];
    foreach (['fa', 'en', 'ru', 'zh', 'ar'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (usernameMethodKeys() as $key) {
            $candidates = [
                $texts['keyboard'][$key] ?? null,
                $texts['common']['labels'][$key] ?? null,
            ];
            foreach ($aliases[$key] ?? [] as $alias) {
                [$group, $name] = explode('.', $alias, 2);
                $candidates[] = $texts[$group][$name] ?? null;
            }
            foreach ($candidates as $label) {
                if (is_string($label) && trim($label) !== '')
                    $labels[trim($label)] = $key;
            }
        }
    }
    return $labels;
}
function usernameMethodKey($value, $default = 'numericIdRandom')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, usernameMethodKeys(), true))
        return $value;
    $labels = usernameMethodLabels();
    return $labels[$value] ?? $default;
}
function createqrcode($contents)
{
    $contents = (string) $contents;
    if ($contents === '') {
        return null;
    }
    if (!mb_check_encoding($contents, 'UTF-8')) {
        $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-8');
        if ($contents === false || $contents === '') {
            return null;
        }
    }
    $builder = new Builder(
        writer: new PngWriter(),
        writerOptions: [],
        data: $contents,
        encoding: new Encoding('UTF-8'),
        errorCorrectionLevel: ErrorCorrectionLevel::High,
        size: 500,
        margin: 10,
    );

    try {
        return $builder->build();
    } catch (\Throwable $e) {
        error_log('createqrcode failed: ' . $e->getMessage());
        return null;
    }
}
function qrTempPath($filename)
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mirzabot_qr';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $dir = sys_get_temp_dir();
    }
    return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($filename, DIRECTORY_SEPARATOR);
}
function sanitize_recursive(array $data): array
{
    $sanitized_data = [];
    foreach ($data as $key => $value) {
        $sanitized_key = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
        if (is_array($value)) {
            $sanitized_data[$sanitized_key] = sanitize_recursive($value);
        } elseif (is_string($value)) {
            $sanitized_data[$sanitized_key] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        } elseif (is_int($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_INT);
        } elseif (is_float($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        } elseif (is_bool($value) || is_null($value)) {
            $sanitized_data[$sanitized_key] = $value;
        } else {
            $sanitized_data[$sanitized_key] = $value;
        }
    }
    return $sanitized_data;
}

function check_active_btn($keyboard, $text_var)
{
    $decoded = is_string($keyboard) ? json_decode($keyboard, true) : null;
    $trace_keyboard = is_array($decoded) && isset($decoded['keyboard']) && is_array($decoded['keyboard'])
        ? $decoded['keyboard']
        : [];
    foreach ($trace_keyboard as $callback_set) {
        if (!is_array($callback_set)) {
            continue;
        }
        foreach ($callback_set as $btn) {
            if (is_array($btn) && ($btn['text'] ?? '') == $text_var) {
                return true;
            }
        }
    }
    // Also allow buttons housed inside the "Account / More" (wallet) menu
    if (function_exists('menuLayoutLoad') && function_exists('menuDefaultWalletKeyboard')) {
        foreach (menuLayoutLoad('wallet', menuDefaultWalletKeyboard()) as $wRow) {
            if (!is_array($wRow)) {
                continue;
            }
            foreach ($wRow as $wBtn) {
                if (is_array($wBtn) && ($wBtn['text'] ?? '') == $text_var && (!function_exists('menuBtnIsHidden') || !menuBtnIsHidden('wallet', $text_var))) {
                    return true;
                }
            }
        }
    }
    return false;
}
function deleteFolder($folderPath)
{
    if (!is_dir($folderPath))
        return false;

    $files = array_diff(scandir($folderPath), ['.', '..']);

    foreach ($files as $file) {
        $filePath = $folderPath . DIRECTORY_SEPARATOR . $file;
        if (is_dir($filePath)) {
            deleteFolder($filePath);
        } else {
            unlink($filePath);
        }
    }

    return rmdir($folderPath);
}
function isBase64($string)
{
    if (base64_encode(base64_decode($string, true)) === $string) {
        return true;
    }
    return false;
}
function sendMessageService($panel_info, $config, $sub_link, $username_service, $reply_markup, $caption, $invoice_id, $user_id = null, $image = 'images.jpg', $wireguard = [])
{
    global $setting, $from_id, $textbotlang;
    if (!check_active_btn($setting['keyboardmain'], "text_help"))
        $reply_markup = null;
    $user_id = $user_id == null ? $from_id : $user_id;
    if (isTelegramChatIdEmpty($user_id)) {
        return;
    }
    $STATUS_SEND_MESSAGE_PHOTO = $panel_info['config'] == "onconfig" && (is_array($config) ? count($config) : 0) != 1 ? false : true;
    $out_put_qrcode = "";
    if ($panel_info['sublink'] == "onsublink" && $panel_info['config']) {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['sublink'] == "onsublink") {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['config'] == "onconfig") {
        $out_put_qrcode = $config[0];
    }
    if ($STATUS_SEND_MESSAGE_PHOTO) {
        if ($panel_info['type'] == "WGDashboard") {
            $urlimage = qrTempPath("{$panel_info['inboundid']}_{$invoice_id}.conf");
            if (@file_put_contents($urlimage, $sub_link) === false) {
                sendmessage($user_id, $caption, $reply_markup, 'HTML');
            } else {
                telegram('senddocument', [
                    'chat_id' => $user_id,
                    'document' => new CURLFile($urlimage),
                    'reply_markup' => $reply_markup,
                    'caption' => $caption,
                    'parse_mode' => "HTML",
                ]);
                @unlink($urlimage);
            }
        } else {
            $urlimage = qrTempPath("$user_id$invoice_id.png");
            $qrCode = createqrcode($out_put_qrcode);
            $photoSent = false;
            if ($qrCode !== null && @file_put_contents($urlimage, $qrCode->getString()) !== false) {
                addBackgroundImage($urlimage, $qrCode, $image);
                $response = telegram('sendphoto', [
                    'chat_id' => $user_id,
                    'photo' => new CURLFile($urlimage),
                    'reply_markup' => $reply_markup,
                    'caption' => $caption,
                    'parse_mode' => "HTML",
                ]);
                $photoSent = is_array($response) && !empty($response['ok']);
                @unlink($urlimage);
            }
            if (!$photoSent) {
                sendmessage($user_id, $caption, $reply_markup, 'HTML');
            }
        }
    } else {
        sendmessage($user_id, $caption, $reply_markup, 'HTML');
    }
    if ($panel_info['config'] == "onconfig" && $setting['status_keyboard_config'] == "1") {
        if (is_array($config)) {
            sendmessage($user_id, $textbotlang['users']['status']['getConfigHint'], keyboard_config($config, $invoice_id, false), 'HTML');
        }
    }
    sendWireguardFiles($user_id, $wireguard, $username_service);
}
function sendWireguardFiles($user_id, $links, $username)
{
    global $textbotlang;
    if (!is_array($links)) {
        return;
    }
    $wireguardLinks = array_values(array_filter($links, fn($link) => is_string($link) && stripos(trim($link), 'wireguard://') === 0));
    foreach ($wireguardLinks as $index => $link) {
        [$main] = explode('#', substr(trim($link), strlen('wireguard://')), 2);
        [$auth, $queryString] = array_pad(explode('?', $main, 2), 2, '');
        $at = strrpos($auth, '@');
        $endpoint = rtrim(substr($auth, $at === false ? 0 : $at + 1), '/');
        parse_str(str_replace('+', '%2B', $queryString), $rawQuery);
        $query = [];
        foreach ($rawQuery as $key => $value) {
            $query[strtolower(str_replace(['_', '-'], '', $key))] = is_array($value) ? reset($value) : $value;
        }
        $privateKey = $at === false ? ($query['privatekey'] ?? '') : rawurldecode(substr($auth, 0, $at));
        $publicKey = $query['publickey'] ?? ($query['peerpublickey'] ?? '');
        if ($endpoint === '' || $privateKey === '' || $publicKey === '') {
            continue;
        }
        $conf = "[Interface]\nPrivateKey = $privateKey\n";
        $conf .= !empty($query['address']) ? "Address = {$query['address']}\n" : "";
        $conf .= !empty($query['dns']) ? "DNS = {$query['dns']}\n" : "";
        $conf .= !empty($query['mtu']) ? "MTU = {$query['mtu']}\n" : "";
        $conf .= "\n[Peer]\nPublicKey = $publicKey\n";
        $conf .= !empty($query['presharedkey']) ? "PresharedKey = {$query['presharedkey']}\n" : "";
        $conf .= "AllowedIPs = " . ($query['allowedips'] ?? '0.0.0.0/0, ::/0') . "\n";
        $conf .= "Endpoint = $endpoint\n";
        $conf .= "PersistentKeepalive = " . ($query['keepalive'] ?? ($query['persistentkeepalive'] ?? '25')) . "\n";
        $fileName = (substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $username), 0, 12) ?: 'wireguard') . (count($wireguardLinks) > 1 ? "_" . ($index + 1) : "") . ".conf";
        $filePath = qrTempPath(bin2hex(random_bytes(6)) . ".conf");
        if (@file_put_contents($filePath, $conf) === false) {
            continue;
        }
        telegram('sendDocument', [
            'chat_id' => $user_id,
            'document' => new CURLFile($filePath, 'text/plain', $fileName),
            'caption' => $textbotlang['users']['status']['wireguardFile'],
        ]);
        @unlink($filePath);
    }
}
function isValidInvitationCode($setting, $fromId, $verfy_status)
{
    global $textbotlang;

    if ($setting['verifybucodeuser'] == "onverify" && $verfy_status != 1) {
        sendmessage($fromId, $textbotlang['users']['account']['verified'], null, 'html');
        update("user", "verify", "1", "id", $fromId);
        update("user", "cardpayment", "1", "id", $fromId);
    }
}
function createPayZarinpal($price, $order_id)
{
    global $domainhosts;
    $marchent_zarinpal = config_get('pay', "merchant_zarinpal");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        "merchant_id" => $marchent_zarinpal,
        "currency" => "IRT",
        "amount" => $price,
        "callback_url" => "https://$domainhosts/payment/zarinpal.php",
        "description" => $order_id,
        "metadata" => array(
            "order_id" => $order_id
        )
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
require_once __DIR__ . '/payment/tetrapay_client.php';
function createPayVariza($price, $order_id)
{
    global $domainhosts;
    $api_token = trim((string) getPaySettingValue('variza_api_token', ''));
    if ($api_token === '' || $api_token === '0') {
        return ['error' => 'variza_api_token not set'];
    }
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => 'https://variza.ir/api/v1/pay',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_token,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => (int) $price,
            'return_url' => 'https://' . $domainhosts . '/payment/variza.php?order=' . $order_id,
            'title' => 'Mirza order ' . $order_id,
            'expires_in' => '1h',
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        $err = curl_error($curl);
        return ['error' => 'curl: ' . $err];
    }
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['error' => 'invalid json', 'raw' => $response, 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['error' => 'http ' . $httpCode, 'raw' => $response, 'decoded' => $decoded, 'http_code' => $httpCode];
    }
    return $decoded;
}
function createPayaqayepardakht($price, $order_id)
{
    global $domainhosts;
    $merchant_aqayepardakht = config_get('pay', "merchant_id_aqayepardakht");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://panel.aqayepardakht.ir/api/v2/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'pin' => $merchant_aqayepardakht,
        'amount' => $price,
        'callback' => $domainhosts . "/payment/aqayepardakht.php",
        'invoice_id' => $order_id,
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
function parseConfigs($input)
{
    $lines = explode("\n", $input);
    $configs = [];

    $currentName = null;
    $currentData = [];

    foreach ($lines as $line) {
        $line = trim($line);

        if (strpos($line, '#') === 0) {
            if ($currentName && $currentData) {
                $configs[] = [
                    'name' => $currentName,
                    'config' => implode("\n", $currentData)
                ];
            }
            $currentName = trim(substr($line, 1));
            $currentData = [];
        } else {
            if ($line !== '') {
                $currentData[] = $line;
            }
        }
    }
    if ($currentName && $currentData) {
        $configs[] = [
            'name' => $currentName,
            'config' => implode("\n", $currentData)
        ];
    }

    return $configs;
}

function mirzaRemoveInstallerPath($path)
{
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }

    $entries = @scandir($path);
    if ($entries === false) {
        return false;
    }

    $removed = true;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $removed = mirzaRemoveInstallerPath($path . '/' . $entry) && $removed;
    }

    return @rmdir($path) && $removed;
}

function mirzaInstallerNoticeTexts()
{
    global $textbotlang;
    $lang = is_array($textbotlang) && !empty($textbotlang) ? $textbotlang : null;
    if ($lang === null) {
        $lang = @include __DIR__ . '/lang/fa.php';
    }
    $notice = is_array($lang) ? ($lang['Admin']['installerNotice'] ?? null) : null;
    return [
        'user' => $notice['user'] ?? 'The bot is temporarily unavailable. Please try again later.',
        'admin' => $notice['admin'] ?? 'The install folder still exists on the server and the bot could not remove it. Delete it manually to bring the bot back.',
    ];
}

function mirzaShouldAlertInstallerAdmin($cooldown = 3600)
{
    $cacheDir = __DIR__ . '/storage/cache';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
        return true;
    }
    $marker = $cacheDir . '/installer_notice';
    $last = @file_get_contents($marker);
    if ($last !== false && (time() - intval($last)) < $cooldown) {
        return false;
    }
    @file_put_contents($marker, (string) time());
    return true;
}

function mirzaNotifyInstallerBlocked()
{
    global $from_id, $adminnumber;
    if (!function_exists('sendmessage')) {
        return;
    }
    $texts = mirzaInstallerNoticeTexts();
    $adminId = isset($adminnumber) ? trim((string) $adminnumber) : '';
    $userId = isset($from_id) ? trim((string) $from_id) : '';
    $userIsAdmin = $adminId !== '' && $userId === $adminId;
    if ($userId !== '' && !isTelegramChatIdEmpty($userId)) {
        sendmessage($userId, $userIsAdmin ? $texts['admin'] : $texts['user'], null, 'HTML');
    }
    if (!$userIsAdmin && $adminId !== '' && mirzaShouldAlertInstallerAdmin()) {
        sendmessage($adminId, $texts['admin'], null, 'HTML');
    }
}

function mirzaStopForInstaller($message)
{
    error_log($message);
    mirzaNotifyInstallerBlocked();
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $message;
    exit;
}

function mirzaEnsureInstallerRemoved()
{
    $installerDirectory = __DIR__ . '/install';
    if (!is_dir($installerDirectory)) {
        return;
    }

    if (!mirzaRemoveInstallerPath($installerDirectory)) {
        mirzaStopForInstaller('Mirza install folder still exists and could not be removed automatically; delete it manually to enable the bot.');
    }
}

function extend_product_keyboard(array $invoice, array $user, ?string $category, ?string $month, string $backCallback, ?string $overridePanel = null, string $selectPrefix = 'serviceextendselect_'): string
{
    global $pdo, $textbotlang;
    $targetPanel = ($overridePanel !== null && $overridePanel !== '') ? $overridePanel : (string) $invoice['Service_location'];
    $sql = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND COALESCE(NULLIF(one_buy_status, ''), '0') = '0'";
    $params = [':loc' => $targetPanel, ':agent' => $user['agent']];
    if ($category !== null) {
        $sql .= " AND category = :category";
        $params[':category'] = $category;
    }
    if ($month !== null && $month !== '') {
        $sql .= " AND Service_time = :monthe";
        $params[':monthe'] = $month;
    }
    $sql .= " ORDER BY display_order, id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $showPrice = config_get('shop', "statusshowprice");
    $kb = ['inline_keyboard' => []];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hidden = json_decode((string) $row['hide_panel'], true);
        if (is_array($hidden) && in_array($targetPanel, $hidden))
            continue;
        $price = $row['price_product'];
        if (intval($user['pricediscount'] ?? 0) != 0)
            $price = $price - ($price * $user['pricediscount']) / 100;
        $label = $row['name_product'];
        if ($showPrice != "offshowprice")
            $label .= " - " . number_format($price) . $textbotlang['common']['labels']['tomanUnit'];
        $kb['inline_keyboard'][] = [['text' => $label, 'callback_data' => $selectPrefix . $row['code_product']]];
    }
    if ($selectPrefix === 'serviceextendselect_' && $targetPanel === (string) $invoice['Service_location'] && ($invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService'])) {
        $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['selectCurrentService'], 'callback_data' => "serviceextendselect_pre"]];
    }
    $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $backCallback]];
    return json_encode($kb, JSON_UNESCAPED_UNICODE);
}

/**
 * Build a panel selector keyboard listing all active panels for renewal (user or admin).
 */
function extend_panels_keyboard(array $invoice, string $panelPrefix, string $backCallback, bool $isAdmin = false): string
{
    global $pdo, $textbotlang;
    $stmt = $pdo->query("SELECT id, name_panel, code_panel, status_extend FROM marzban_panel WHERE status = 'active' ORDER BY id ASC");
    $panels = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $kb = ['inline_keyboard' => []];
    $curPanel = (string) ($invoice['Service_location'] ?? '');
    foreach ($panels as $p) {
        if (!$isAdmin && ($p['status_extend'] ?? '') === 'off_extend') {
            continue;
        }
        $pName = (string) $p['name_panel'];
        $isCur = ($pName === $curPanel);
        $label = ($isCur ? '✅ ' : '🌐 ') . $pName . ($isCur ? ' (پنل فعلی)' : ' (انتقال به این پنل)');
        $kb['inline_keyboard'][] = [[
            'text' => $label,
            'callback_data' => $panelPrefix . $p['code_panel'],
            'style' => $isCur ? 'success' : 'primary',
        ]];
    }
    if ($isAdmin) {
        $kb['inline_keyboard'][] = [[
            'text' => '✏️ تمدید با حجم و زمان دلخواه (پنل فعلی)',
            'callback_data' => 'admextcustom_' . $invoice['id_invoice'],
            'style' => 'primary',
        ]];
    } else {
        $kb['inline_keyboard'][] = [[
            'text' => $textbotlang['keyboard']['renewCurrentPlan'],
            'callback_data' => 'exntedagei',
            'style' => 'success',
        ]];
    }
    $kb['inline_keyboard'][] = [[
        'text' => $textbotlang['keyboard']['backToPreviousMenu'],
        'callback_data' => $backCallback,
    ]];
    return json_encode($kb, JSON_UNESCAPED_UNICODE);
}

/**
 * Execute renewal on the same panel OR migrate account to a new panel when targetPanel differs.
 * Returns ['status' => bool, 'migrated' => bool, 'username' => string, 'subscription_url' => string, ...].
 */
function execute_service_renewal(PDO $pdo, $ManagePanel, array $nameloc, array $prodcut, array $targetPanel, ?array $userRow = null): array
{
    $oldPanelName = (string) ($nameloc['Service_location'] ?? '');
    $newPanelName = (string) ($targetPanel['name_panel'] ?? $oldPanelName);
    $oldUsername = (string) ($nameloc['username'] ?? '');
    $volGb = (float) ($prodcut['Volume_constraint'] ?? 0);
    $days = (int) ($prodcut['Service_time'] ?? 0);
    $codeProduct = (string) ($prodcut['code_product'] ?? 'custom_volume');

    if ($newPanelName === $oldPanelName) {
        $ext = $ManagePanel->extend($targetPanel['Methodextend'], $volGb, $days, $oldUsername, $codeProduct, $targetPanel['code_panel']);
        if (!is_array($ext) || empty($ext['status'])) {
            return ['status' => false, 'migrated' => false, 'msg' => $ext['msg'] ?? 'extend_failed'];
        }
        $du = $ManagePanel->DataUser($newPanelName, $oldUsername);
        $subUrl = is_array($du) ? (string) ($du['subscription_url'] ?? '') : '';
        return [
            'status' => true,
            'migrated' => false,
            'username' => $oldUsername,
            'subscription_url' => $subUrl,
            'extend' => $ext,
        ];
    }

    // Cross-panel renewal: create account on destination panel, migrate invoice, remove old account.
    $dataLimitBytes = $volGb > 0 ? (int) round($volGb * 1073741824) : 0;
    $expireTs = $days > 0 ? (time() + ($days * 86400)) : 0;
    $datac = [
        'expire' => $expireTs,
        'data_limit' => $dataLimitBytes,
        'from_id' => (string) ($nameloc['id_user'] ?? ''),
        'username' => (string) ($userRow['username'] ?? ''),
        'type' => 'buy',
    ];
    $newUsername = $oldUsername;
    $createCode = $codeProduct === 'custom_volume' ? 'usertest' : $codeProduct;
    $created = $ManagePanel->createUser($newPanelName, $createCode, $newUsername, $datac);
    if (!is_array($created) || empty($created['username'])) {
        $newUsername = $oldUsername . '_' . random_int(10, 99);
        $created = $ManagePanel->createUser($newPanelName, $createCode, $newUsername, $datac);
    }
    if (!is_array($created) || empty($created['username'])) {
        return ['status' => false, 'migrated' => true, 'msg' => $created['msg'] ?? 'cross_panel_create_failed'];
    }
    $finalUsername = (string) $created['username'];
    try {
        $ManagePanel->RemoveUser($oldPanelName, $oldUsername);
    } catch (Throwable $e) {
    }
    $upd = $pdo->prepare("UPDATE invoice SET Service_location = ?, username = ?, name_product = ?, Volume = ?, Service_time = ?, price_product = ?, Status = 'active' WHERE id_invoice = ?");
    $upd->execute([
        $newPanelName,
        $finalUsername,
        (string) ($prodcut['name_product'] ?? $nameloc['name_product']),
        $volGb,
        $days,
        (string) ($prodcut['price_product'] ?? $nameloc['price_product']),
        (string) $nameloc['id_invoice'],
    ]);
    if (!empty($targetPanel['inboundid'])) {
        update("invoice", "inboundid", $targetPanel['inboundid'], "id_invoice", $nameloc['id_invoice']);
    }
    $subUrl = (string) ($created['subscription_url'] ?? '');
    if ($subUrl === '' && !empty($created['configs']) && is_array($created['configs'])) {
        $subUrl = implode("\n", $created['configs']);
    }
    return [
        'status' => true,
        'migrated' => true,
        'old_panel' => $oldPanelName,
        'new_panel' => $newPanelName,
        'username' => $finalUsername,
        'subscription_url' => $subUrl,
        'configs' => $created['configs'] ?? [],
        'wireguard' => $created['wireguard'] ?? [],
        'extend' => $created,
    ];
}

/**
 * Categorized inline keyboard for admin user management (avoids 24-row clutter).
 */
function buildAdminUserManageKeyboard(string $id_user, array $uRow, array $adminrulecheck, array $setting, array $textbotlang, string $tab = 'main'): string
{
    $rows = [];
    if ($tab === 'finance') {
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['addBalanceUser'], 'callback_data' => "addbalanceuser_" . $id_user, 'style' => 'success'],
            ['text' => $textbotlang['Admin']['manageUser']['lowBalanceUser'], 'callback_data' => "lowbalanceuser_" . $id_user, 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['discountPercent'], 'callback_data' => "Percentlow_" . $id_user, 'style' => 'primary'],
            ['text' => $textbotlang['Admin']['manageUser']['viewPaymentUser'], 'callback_data' => "viewpaymentuser_" . $id_user, 'style' => 'primary'],
        ];
        if (($adminrulecheck['rule'] ?? '') === "administrator") {
            $rows[] = [
                ['text' => $textbotlang['keyboard']['zeroBalance'], 'callback_data' => "zerobalance-" . $id_user, 'style' => 'danger'],
            ];
        }
        $rows[] = [['text' => '🔙 بازگشت به مدیریت کاربر', 'callback_data' => "umcat_main_" . $id_user]];
    } elseif ($tab === 'service') {
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['viewOrderUser'], 'callback_data' => "vieworderuser_" . $id_user, 'style' => 'primary'],
            ['text' => $textbotlang['keyboard']['addOrder'], 'callback_data' => "addordermanualـ" . $id_user, 'style' => 'success'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['testAccountLimit'], 'callback_data' => "limitusertest_" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['deactivateAccount'], 'callback_data' => "disableconfig-" . $id_user, 'style' => 'danger'],
            ['text' => $textbotlang['keyboard']['activateAccount'], 'callback_data' => "activeconfig-" . $id_user, 'style' => 'success'],
        ];
        if (intval($setting['statuslimitchangeloc'] ?? 0) == 1) {
            $rows[] = [
                ['text' => $textbotlang['keyboard']['changeLocationLimit'], 'callback_data' => "changeloclimitbyuser_" . $id_user, 'style' => 'primary'],
            ];
        }
        $rows[] = [['text' => '🔙 بازگشت به مدیریت کاربر', 'callback_data' => "umcat_main_" . $id_user]];
    } elseif ($tab === 'card') {
        $rows[] = [
            ['text' => $textbotlang['keyboard']['activateCard'], 'callback_data' => "showcarduser-" . $id_user, 'style' => 'success'],
            ['text' => $textbotlang['keyboard']['deactivateCard'], 'callback_data' => "carduserhide-" . $id_user, 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['addAutoWhitelist'], 'callback_data' => "autowl_" . $id_user, 'style' => 'success'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['addAutoBlacklist'], 'callback_data' => "autobl_" . $id_user, 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['authenticateUser'], 'callback_data' => "verify_" . $id_user, 'style' => 'success'],
            ['text' => $textbotlang['keyboard']['unauthUser'], 'callback_data' => "unverify-" . $id_user, 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['confirmNumber'], 'callback_data' => "confirmnumber_" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [['text' => '🔙 بازگشت به مدیریت کاربر', 'callback_data' => "umcat_main_" . $id_user]];
    } elseif ($tab === 'agent') {
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['addagent'], 'callback_data' => "addagent_" . $id_user, 'style' => 'success'],
            ['text' => $textbotlang['Admin']['manageUser']['removeagent'], 'callback_data' => "removeagent_" . $id_user, 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['userAffiliates'], 'callback_data' => "affiliates-" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['removeFromAffiliate'], 'callback_data' => "removeaffiliate-" . $id_user, 'style' => 'danger'],
            ['text' => $textbotlang['keyboard']['deleteUserAffiliates'], 'callback_data' => "removeaffiliateuser-" . $id_user, 'style' => 'danger'],
        ];
        if (($uRow['agent'] ?? 'f') === "n2") {
            $rows[] = [['text' => $textbotlang['keyboard']['agentPurchaseCap'], 'callback_data' => "maxbuyagent_" . $id_user]];
        }
        if (($uRow['agent'] ?? 'f') !== "f") {
            $rows[] = [
                ['text' => $textbotlang['keyboard']['activateSalesBot'], 'callback_data' => "createbot_" . $id_user, 'style' => 'success'],
                ['text' => $textbotlang['keyboard']['deleteSalesBot'], 'callback_data' => "removebotsell_" . $id_user, 'style' => 'danger'],
            ];
            $rows[] = [
                ['text' => $textbotlang['keyboard']['baseVolumePrice'], 'callback_data' => "setvolumesrc_" . $id_user],
                ['text' => $textbotlang['keyboard']['baseTimePrice'], 'callback_data' => "settimepricesrc_" . $id_user],
            ];
            $rows[] = [
                ['text' => $textbotlang['keyboard']['hidePanelForAgent'], 'callback_data' => "hidepanel_" . $id_user],
                ['text' => $textbotlang['keyboard']['showHiddenPanels'], 'callback_data' => "removehide_" . $id_user],
            ];
            $rows[] = [
                ['text' => $textbotlang['keyboard']['agentExpireTime'], 'callback_data' => "expireset_" . $id_user],
            ];
        }
        $rows[] = [['text' => '🔙 بازگشت به مدیریت کاربر', 'callback_data' => "umcat_main_" . $id_user]];
    } elseif ($tab === 'security') {
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['banUserList'], 'callback_data' => "banuserlist_" . $id_user, 'style' => 'danger'],
            ['text' => $textbotlang['Admin']['manageUser']['unbanUserList'], 'callback_data' => "unbanuserr_" . $id_user, 'style' => 'success'],
        ];
        $rows[] = [
            ['text' => $textbotlang['keyboard']['verifyChannelMembership'], 'callback_data' => "confirmchannel-" . $id_user, 'style' => 'primary'],
            ['text' => $textbotlang['keyboard']['cronMessageStatus'], 'callback_data' => "statuscronuser-" . $id_user, 'style' => 'primary'],
        ];
        if (($adminrulecheck['rule'] ?? '') === "administrator") {
            $rows[] = [
                ['text' => $textbotlang['keyboard']['transferAccount'], 'callback_data' => "transferaccount_" . $id_user, 'style' => 'primary'],
            ];
        }
        $rows[] = [['text' => '🔙 بازگشت به مدیریت کاربر', 'callback_data' => "umcat_main_" . $id_user]];
    } else {
        // Main categorized overview
        $rows[] = [
            ['text' => $textbotlang['keyboard']['refreshInfoAlt'], 'callback_data' => "updateinfouser_" . $id_user, 'style' => 'primary'],
            ['text' => $textbotlang['keyboard']['sendMessageToUser'], 'callback_data' => "sendmessageuser_" . $id_user, 'style' => 'success'],
        ];
        $rows[] = [
            ['text' => $textbotlang['Admin']['manageUser']['viewOrderUser'], 'callback_data' => "vieworderuser_" . $id_user, 'style' => 'primary'],
            ['text' => $textbotlang['Admin']['manageUser']['viewPaymentUser'], 'callback_data' => "viewpaymentuser_" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '💰 مالی و کیف پول', 'callback_data' => "umcat_finance_" . $id_user, 'style' => 'success'],
            ['text' => '🛍 سرویس و تست', 'callback_data' => "umcat_service_" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '💳 کارت و احراز هویت', 'callback_data' => "umcat_card_" . $id_user, 'style' => 'primary'],
            ['text' => '👥 نمایندگی و زیرمجموعه', 'callback_data' => "umcat_agent_" . $id_user, 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '🔒 دسترسی و امنیت', 'callback_data' => "umcat_security_" . $id_user, 'style' => 'danger'],
        ];
    }
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
}
