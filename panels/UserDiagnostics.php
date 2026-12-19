<?php
/**
 * User Diagnostics & Refund Decision Helper
 *
 * Privacy guardrails:
 * - Subscription telemetry stores only parsed client app/version, OS class, optional ISP label,
 *   and aggregate fetch counts/timestamps (never raw IPs or full User-Agent headers).
 * - Xray diagnostic parsing is strictly opt-in, admin-triggered, strips URL paths/query strings/
 *   subdomains, aggregates into coarse traffic categories and handshake/rejected ratios only,
 *   and persists summaries only with a short TTL (default 48h).
 */

function diag_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $migration = __DIR__ . '/../db/migrations/022_user_diagnostics.php';
    if (is_file($migration)) {
        $fn = require $migration;
        if (is_callable($fn)) {
            $fn($pdo, null);
        }
    }
    $done = true;
}

/**
 * Normalize database marzban_panel.type values to canonical capability matrix keys.
 */
function diag_normalize_driver_key(string $rawType): string
{
    $k = strtolower(trim($rawType));
    return match ($k) {
        'pasarguard' => 'marzban',
        'x-ui_single', 'xuisingle' => 'x-ui_single',
        'mirza_agent', 'mirzaagent' => 'mirza_agent',
        'rebecca', 'rebeca' => 'rebecca',
        'wg_mate', 'wgmate' => 'wg_mate',
        'manual_sale', 'manualsale' => 'manualsale',
        default => $k,
    };
}

/**
 * Honest matrix of native panel telemetry support across all panel drivers.
 */
function diag_native_capabilities(): array
{
    return [
        'guard' => ['label' => 'Guard', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'marzban' => ['label' => 'Marzban / PasarGuard', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'marzneshin' => ['label' => 'Marzneshin', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'mirza_agent' => ['label' => 'Reseller Agent', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'nexora' => ['label' => 'Nexora', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'rebecca' => ['label' => 'Rebecca', 'level' => 'full', 'online_at' => true, 'sub_updated_at' => true, 'sub_last_user_agent' => true],
        'hiddify' => ['label' => 'Hiddify', 'level' => 'partial', 'online_at' => true, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'ibsng' => ['label' => 'IBSng', 'level' => 'partial', 'online_at' => true, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'wg_mate' => ['label' => 'WGMate', 'level' => 'partial', 'online_at' => true, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'x-ui_single' => ['label' => '3x-ui Single', 'level' => 'partial', 'online_at' => true, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'manualsale' => ['label' => 'ManualSale', 'level' => 'none', 'online_at' => false, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'mikrotik' => ['label' => 'MikroTik', 'level' => 'none', 'online_at' => false, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
        'wgdashboard' => ['label' => 'WGDashboard', 'level' => 'none', 'online_at' => false, 'sub_updated_at' => false, 'sub_last_user_agent' => false],
    ];
}

/**
 * Parse a User-Agent header into privacy-minimized client & OS metadata.
 */
function diag_parse_user_agent(string $ua): array
{
    $uaClean = trim($ua);
    $lower = strtolower($uaClean);

    $clients = [
        ['name' => 'Happ', 'regex' => '/happ\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.0.0'],
        ['name' => 'V2RayTun', 'regex' => '/v2raytun\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.0.0'],
        ['name' => 'v2rayNG', 'regex' => '/v2rayng\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.8.29'],
        ['name' => 'v2rayN', 'regex' => '/v2rayn\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '6.40'],
        ['name' => 'Hiddify', 'regex' => '/hiddify(?:next|app)?\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.0.0'],
        ['name' => 'Streisand', 'regex' => '/streisand\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.5.0'],
        ['name' => 'Shadowrocket', 'regex' => '/shadowrocket\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.2.0'],
        ['name' => 'V2Box', 'regex' => '/v2box\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.5.0'],
        ['name' => 'NekoBox', 'regex' => '/nekobox\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.3.0'],
        ['name' => 'NekoRay', 'regex' => '/nekoray\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '3.26'],
        ['name' => 'Karing', 'regex' => '/karing\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.0.30'],
        ['name' => 'FlClash', 'regex' => '/flclash\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '0.8.0'],
        ['name' => 'Clash', 'regex' => '/(?:clash|mihomo)(?:verge|meta|\.meta)?\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.18.0'],
        ['name' => 'Sing-box', 'regex' => '/sing-box\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.9.0'],
        ['name' => 'Foxray', 'regex' => '/foxray\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.0.0'],
        ['name' => 'Stash', 'regex' => '/stash\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '2.0.0'],
        ['name' => 'Loon', 'regex' => '/loon\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '3.0.0'],
        ['name' => 'Quantumult', 'regex' => '/quantumult(?:\s*x)?\/?([0-9]+(?:\.[0-9]+){0,3})?/i', 'min_version' => '1.4.0'],
        ['name' => 'Browser', 'regex' => '/(?:mozilla|chrome|safari|firefox|edg)\/?([0-9]+(?:\.[0-9]+)?)?/i', 'min_version' => null],
    ];

    $app = 'unknown';
    $version = '';
    $updateStatus = 'unknown';

    foreach ($clients as $c) {
        if (preg_match($c['regex'], $uaClean, $m)) {
            $app = $c['name'];
            $version = isset($m[1]) ? substr(trim($m[1]), 0, 32) : '';
            if ($c['min_version'] !== null && $version !== '') {
                $updateStatus = version_compare($version, $c['min_version'], '>=') ? 'current' : 'outdated';
            }
            break;
        }
    }

    $os = 'unknown';
    if (str_contains($lower, 'android')) {
        $os = 'android';
    } elseif (str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ios') || str_contains($lower, 'darwin') || str_contains($lower, 'cfnetwork')) {
        $os = 'ios';
    } elseif (str_contains($lower, 'windows')) {
        $os = 'windows';
    } elseif (str_contains($lower, 'mac os') || str_contains($lower, 'macintosh')) {
        $os = 'macos';
    } elseif (str_contains($lower, 'linux')) {
        $os = 'linux';
    }

    return [
        'client_app' => $app,
        'client_version' => $version,
        'client_update_status' => $updateStatus,
        'os_class' => $os,
    ];
}

/**
 * Optional ISP/operator label populated only if an explicit GeoIP/ASN header env var is configured.
 */
function diag_resolve_isp_label(): ?string
{
    $headerEnv = trim((string) (getenv('MIRZA_GEOIP_ISP_HEADER') ?: ''));
    if ($headerEnv === '') {
        return null;
    }
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerEnv));
    $val = trim((string) ($_SERVER[$serverKey] ?? ''));
    if ($val === '') {
        return null;
    }
    return mb_substr(preg_replace('/[^\p{L}\p{N}\s._-]/u', '', $val), 0, 96) ?: null;
}

/**
 * Record privacy-minimized subscription fetch telemetry (never throws outward when wrapped).
 */
function diag_record_sub_fetch(PDO $pdo, array $invoice, string $userAgent, ?string $ispLabel = null): void
{
    $username = trim((string) ($invoice['username'] ?? ''));
    if ($username === '') {
        return;
    }
    diag_ensure_schema($pdo);
    $parsed = diag_parse_user_agent($userAgent);
    $idInvoice = substr(trim((string) ($invoice['id_invoice'] ?? '')), 0, 128);
    $panelName = substr(trim((string) ($invoice['Service_location'] ?? '')), 0, 128);
    $isp = $ispLabel !== null ? $ispLabel : diag_resolve_isp_label();

    $stmt = $pdo->prepare("
        INSERT INTO sub_fetch_telemetry
            (username, id_invoice, panel_name, client_app, client_version, client_update_status, os_class, isp_label, fetch_count, first_fetch_at, last_fetch_at)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE
            fetch_count = fetch_count + 1,
            last_fetch_at = UTC_TIMESTAMP(),
            id_invoice = VALUES(id_invoice),
            client_update_status = VALUES(client_update_status),
            isp_label = COALESCE(VALUES(isp_label), isp_label)
    ");
    $stmt->execute([
        substr($username, 0, 191),
        $idInvoice,
        $panelName,
        $parsed['client_app'],
        $parsed['client_version'],
        $parsed['client_update_status'],
        $parsed['os_class'],
        $isp,
    ]);
}

function diag_get_user_telemetry(PDO $pdo, string $username): array
{
    try {
        diag_ensure_schema($pdo);
        $stmt = $pdo->prepare("
            SELECT client_app, client_version, client_update_status, os_class, isp_label,
                   fetch_count, first_fetch_at, last_fetch_at, panel_name
            FROM sub_fetch_telemetry
            WHERE username = ?
            ORDER BY last_fetch_at DESC
            LIMIT 20
        ");
        $stmt->execute([$username]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('diag_get_user_telemetry skipped: ' . $e->getMessage());
        return [];
    }
}

function diag_get_latest_xray_summary(PDO $pdo, string $username): ?array
{
    try {
        diag_ensure_schema($pdo);
        diag_purge_expired($pdo);
        $stmt = $pdo->prepare("
            SELECT source_mode, categories_json, connectivity_json, sample_lines, created_by, created_at, expires_at
            FROM xray_diag_summaries
            WHERE username = ? AND expires_at > UTC_TIMESTAMP()
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['categories'] = json_decode((string) $row['categories_json'], true) ?: [];
        $row['connectivity'] = json_decode((string) $row['connectivity_json'], true) ?: [];
        return $row;
    } catch (Throwable $e) {
        error_log('diag_get_latest_xray_summary skipped: ' . $e->getMessage());
        return null;
    }
}

/**
 * Format panel timestamps (ISO-8601 UTC, Unix epoch/ms, or 'online') cleanly.
 */
function diag_format_timestamp($raw, string $lang = 'fa'): string
{
    if ($raw === null || $raw === '' || $raw === 'offline') {
        return '—';
    }
    if (is_string($raw) && strtolower(trim($raw)) === 'online') {
        return match ($lang) {
            'fa' => 'هم‌اکنون آنلاین',
            'ar' => 'متصل الآن',
            'ru' => 'Сейчас онлайн',
            'zh' => '当前在线',
            default => 'Online now',
        };
    }
    try {
        if (is_numeric($raw)) {
            $ts = (int) ((float) $raw > 9999999999 ? ((float) $raw / 1000) : (float) $raw);
            $dt = (new DateTimeImmutable('@' . $ts));
        } else {
            $dt = new DateTimeImmutable((string) $raw, new DateTimeZone('UTC'));
        }
        if ($lang === 'fa') {
            $dt = $dt->setTimezone(new DateTimeZone('Asia/Tehran'));
            return $dt->format('Y/m/d H:i') . ' IRST';
        }
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';
    } catch (Throwable $e) {
        return (string) $raw;
    }
}

/**
 * Evaluate connection & usage verdict + refund eligibility recommendation (5 languages).
 */
function diag_evaluate_verdict(array $panelData, array $telemetry, ?array $invoice = null, ?array $xraySummary = null, string $lang = 'fa'): array
{
    $l = in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $lang : 'en';
    $hasPanelData = !empty($panelData) && (($panelData['status'] ?? '') !== 'Unsuccessful');

    if (!$hasPanelData && $invoice === null && empty($telemetry)) {
        $notFoundLbl = [
            'fa' => 'کاربر یافت نشد',
            'en' => 'User Not Found',
            'ar' => 'المستخدم غير موجود',
            'ru' => 'Пользователь не найден',
            'zh' => '未找到用户',
        ];
        $notFoundReason = match ($l) {
            'fa' => 'هیچ سرویس یا فاکتوری با این نام کاربری در دیتابیس ربات یا پنل‌های فعال پیدا نشد.',
            'ar' => 'لم يتم العثور على خدمة أو فاتورة بهذا الاسم في قاعدة البيانات أو اللوحات النشطة.',
            'ru' => 'Сервис с таким именем не найден ни в базе бота, ни на активных панелях.',
            'zh' => '在机器人数据库和所有活跃面板中均未找到该服务用户名。',
            default => 'No service or invoice with this username was found in the bot database or active panels.',
        };
        return [
            'verdict' => 'not_found',
            'verdict_label' => $notFoundLbl[$l],
            'verdict_fa' => $notFoundLbl['fa'],
            'verdict_en' => $notFoundLbl['en'],
            'refund' => 'not_found',
            'refund_label' => '—',
            'refund_fa' => '—',
            'refund_en' => 'N/A',
            'used_mb' => 0.0,
            'used_gb' => 0.0,
            'limit_gb' => 0.0,
            'usage_pct' => null,
            'remaining_days' => null,
            'total_fetches' => 0,
            'has_outdated_client' => false,
            'panel_client' => null,
            'reasons' => [$notFoundReason],
        ];
    }

    $usedBytes = max(0, (int) ($panelData['used_traffic'] ?? 0));
    $limitBytes = max(0, (int) ($panelData['data_limit'] ?? 0));
    $usedMB = $usedBytes / (1024 * 1024);
    $usedGB = $usedBytes / (1024 * 1024 * 1024);
    $limitGB = $limitBytes > 0 ? $limitBytes / (1024 * 1024 * 1024) : 0;
    $usagePct = $limitBytes > 0 ? min(100.0, round(($usedBytes / $limitBytes) * 100, 1)) : null;

    $expireTs = (int) ($panelData['expire'] ?? 0);
    $remainingDays = $expireTs > 0 ? (int) floor(($expireTs - time()) / 86400) : null;

    $panelUaRaw = trim((string) ($panelData['sub_last_user_agent'] ?? ''));
    $panelClient = $panelUaRaw !== '' ? diag_parse_user_agent($panelUaRaw) : null;

    $totalFetches = 0;
    $hasOutdatedClient = false;
    $hasNonBrowserClient = false;
    $hasBrowserOnly = false;

    foreach ($telemetry as $row) {
        $totalFetches += (int) ($row['fetch_count'] ?? 0);
        if (($row['client_update_status'] ?? '') === 'outdated') {
            $hasOutdatedClient = true;
        }
        $appName = (string) ($row['client_app'] ?? 'unknown');
        if ($appName === 'Browser') {
            $hasBrowserOnly = true;
        } elseif ($appName !== 'unknown') {
            $hasNonBrowserClient = true;
        }
    }

    if ($panelClient !== null) {
        if ($panelClient['client_update_status'] === 'outdated') {
            $hasOutdatedClient = true;
        }
        if ($panelClient['client_app'] === 'Browser') {
            $hasBrowserOnly = true;
        } elseif ($panelClient['client_app'] !== 'unknown') {
            $hasNonBrowserClient = true;
        }
        if ($totalFetches === 0) {
            $totalFetches = 1;
        }
    } elseif (!empty($panelData['sub_updated_at']) && $totalFetches === 0) {
        $totalFetches = 1;
    }

    $browserOnly = $hasBrowserOnly && !$hasNonBrowserClient;
    $onlineAt = $panelData['online_at'] ?? null;
    if ($onlineAt === 'offline') {
        $onlineAt = null;
    }
    $hasSubAgent = $panelUaRaw !== '' || !empty($panelData['sub_updated_at']) || !empty($telemetry);
    $rejectedRatio = null;
    if (is_array($xraySummary) && isset($xraySummary['connectivity']['rejected_pct'])) {
        $rejectedRatio = (float) $xraySummary['connectivity']['rejected_pct'];
    }

    $unlimitedLbl = match ($l) {
        'fa' => 'نامحدود',
        'ar' => 'غير محدود',
        'ru' => 'безлимит',
        'zh' => '不限流量',
        default => 'unlimited',
    };

    $verdictLabels = [
        'never_connected' => [
            'fa' => 'عدم اتصال / بدون دریافت اشتراک',
            'en' => 'Never Connected',
            'ar' => 'لم يتصل أبداً / لم يجلب الاشتراك',
            'ru' => 'Не подключался / подписка не загружалась',
            'zh' => '从未连接 / 未拉取订阅',
        ],
        'browser_only' => [
            'fa' => 'فقط در مرورگر باز شده (بدون ایمپورت در کلاینت VPN)',
            'en' => 'Opened in Browser Only (Not Imported)',
            'ar' => 'فُتح في المتصفح فقط (لم يُضف لتطبيق VPN)',
            'ru' => 'Открыто только в браузере (не импортировано в VPN)',
            'zh' => '仅在浏览器打开（尚未导入 VPN 客户端）',
        ],
        'struggled_to_connect' => [
            'fa' => 'تلاش برای اتصال با خطا / مصرف ناچیز',
            'en' => 'Struggled to Connect',
            'ar' => 'محاولة اتصال فاشلة / استهلاك ضئيل',
            'ru' => 'Проблемы с подключением / минимальный трафик',
            'zh' => '连接困难 / 流量极低',
        ],
        'light_usage' => [
            'fa' => 'مصرف سبک / نیاز به بررسی دستی',
            'en' => 'Light Usage',
            'ar' => 'استهلاك خفيف / يحتاج مراجعة يدوية',
            'ru' => 'Низкое потребление / ручная проверка',
            'zh' => '轻度使用 / 需人工复核',
        ],
        'used_normally' => [
            'fa' => 'مصرف عادی و فعال',
            'en' => 'Used Normally',
            'ar' => 'استخدام طبيعي ونشط',
            'ru' => 'Обычное активное использование',
            'zh' => '正常活跃使用',
        ],
    ];

    $refundLabels = [
        'eligible' => [
            'fa' => 'واجد شرایط بازگشت وجه',
            'en' => 'Eligible for Refund',
            'ar' => 'مؤهل لاسترداد المبلغ',
            'ru' => 'Подходит для возврата',
            'zh' => '符合退款条件',
        ],
        'eligible_recommended' => [
            'fa' => 'واجد شرایط بازگشت وجه (پیشنهادی)',
            'en' => 'Eligible (Recommended)',
            'ar' => 'مؤهل للاسترداد (موصى به)',
            'ru' => 'Подходит (рекомендуется)',
            'zh' => '符合条件（建议退款）',
        ],
        'manual_review' => [
            'fa' => 'نیاز به بررسی دستی',
            'en' => 'Manual Review',
            'ar' => 'يحتاج مراجعة يدوية',
            'ru' => 'Требуется ручная проверка',
            'zh' => '需人工审核',
        ],
        'likely_ineligible' => [
            'fa' => 'احتمالاً غیرواجد شرایط بازگشت وجه',
            'en' => 'Likely Ineligible',
            'ar' => 'غير مؤهل غالباً للاسترداد',
            'ru' => 'Скорее не подходит для возврата',
            'zh' => '大概率不符合退款条件',
        ],
    ];

    $reasons = [];
    if ($usedMB < 5 && !$hasSubAgent && empty($onlineAt)) {
        $verdict = 'never_connected';
        $refund = 'eligible';
        $refundKey = 'eligible';
        $reasons[] = match ($l) {
            'fa' => 'کمتر از ۵ مگابایت مصرف و بدون سابقه آنلاین یا دریافت لینک اشتراک.',
            'ar' => 'استهلاك أقل من 5 ميجابايت دون سجل اتصال أو جلب لرابط الاشتراك.',
            'ru' => 'Менее 5 МБ трафика, без истории онлайна и загрузок подписки.',
            'zh' => '已用流量低于 5 MB，且无在线或拉取订阅记录。',
            default => 'Less than 5 MB used with no online history or subscription fetch.',
        };
    } elseif ($usedMB < 5 && $browserOnly && empty($onlineAt)) {
        $verdict = 'browser_only';
        $refund = 'eligible';
        $refundKey = 'eligible_recommended';
        $reasons[] = match ($l) {
            'fa' => 'کاربر لینک اشتراک را فقط در مرورگر باز کرده و هنوز آن را داخل اپلیکیشن VPN وارد نکرده است (مصرف زیر ۵ مگابایت).',
            'ar' => 'فتح المستخدم رابط الاشتراك في المتصفح فقط ولم يُضفه بعد إلى تطبيق VPN (الاستهلاك أقل من 5 ميجابايت).',
            'ru' => 'Пользователь открыл ссылку только в браузере и ещё не импортировал её в VPN-клиент (трафик < 5 МБ).',
            'zh' => '用户仅在浏览器打开了订阅链接，尚未导入 VPN 客户端（已用流量低于 5 MB）。',
            default => 'User only opened the subscription URL in a web browser and has not imported it into a VPN app yet (< 5 MB used).',
        };
    } elseif ($usedMB < 50 && ($totalFetches >= 1 || ($rejectedRatio !== null && $rejectedRatio >= 35))) {
        $verdict = 'struggled_to_connect';
        $refund = 'eligible';
        $refundKey = 'eligible_recommended';
        $reasons[] = match ($l) {
            'fa' => sprintf('مصرف بسیار کم (%.1f مگابایت) همراه با %d بار دریافت اشتراک.', $usedMB, $totalFetches),
            'ar' => sprintf('استهلاك منخفض جداً (%.1f ميجابايت) مع %d محاولة جلب للاشتراك.', $usedMB, $totalFetches),
            'ru' => sprintf('Очень низкий трафик (%.1f МБ) при %d загрузках подписки.', $usedMB, $totalFetches),
            'zh' => sprintf('流量极低（%.1f MB），但已拉取订阅 %d 次。', $usedMB, $totalFetches),
            default => sprintf('Very low usage (%.1f MB) combined with %d subscription fetch(es).', $usedMB, $totalFetches),
        };
        if ($hasOutdatedClient) {
            $reasons[] = match ($l) {
                'fa' => 'نسخه قدیمی کلاینت شناسایی شده — پیشنهاد می‌شود قبل از ریفاند آپدیت کلاینت بررسی شود.',
                'ar' => 'تم اكتشاف إصدار قديم من التطبيق — يُنصح بتحديثه قبل الاسترداد.',
                'ru' => 'Обнаружена устаревшая версия клиента — проверьте обновление перед возвратом.',
                'zh' => '检测到旧版客户端 — 建议在退款前先引导用户升级客户端。',
                default => 'Outdated client version detected — check client update before issuing a refund.',
            };
        }
        if ($rejectedRatio !== null && $rejectedRatio >= 35) {
            $reasons[] = match ($l) {
                'fa' => sprintf('نسبت بالای درخواست‌های ردشده در گزارش تشخیصی (%.1f%%).', $rejectedRatio),
                'ar' => sprintf('نسبة مرتفعة من الطلبات المرفوضة في تقرير التشخيص (%.1f%%).', $rejectedRatio),
                'ru' => sprintf('Высокая доля отклонённых соединений в диагностике (%.1f%%).', $rejectedRatio),
                'zh' => sprintf('诊断摘要中连接被拒比例偏高（%.1f%%）。', $rejectedRatio),
                default => sprintf('High rejected connection ratio in diagnostic summary (%.1f%%).', $rejectedRatio),
            };
        }
    } elseif ($usedMB < 500 && ($usagePct === null || $usagePct < 10)) {
        $verdict = 'light_usage';
        $refund = 'manual_review';
        $refundKey = 'manual_review';
        $pctText = $usagePct !== null ? "{$usagePct}%" : $unlimitedLbl;
        $reasons[] = match ($l) {
            'fa' => sprintf('مصرف ثبت‌شده: %.2f گیگابایت (%s).', $usedGB, $pctText),
            'ar' => sprintf('الاستهلاك المسجل: %.2f جيجابايت (%s).', $usedGB, $pctText),
            'ru' => sprintf('Зафиксированный трафик: %.2f ГБ (%s).', $usedGB, $pctText),
            'zh' => sprintf('已记录流量：%.2f GB（%s）。', $usedGB, $pctText),
            default => sprintf('Recorded traffic: %.2f GB (%s).', $usedGB, $pctText),
        };
    } else {
        $verdict = 'used_normally';
        $refund = 'likely_ineligible';
        $refundKey = 'likely_ineligible';
        $pctText = $usagePct !== null ? "{$usagePct}%" : $unlimitedLbl;
        $reasons[] = match ($l) {
            'fa' => sprintf('مصرف قابل‌توجه ثبت شده: %.2f گیگابایت (%s).', $usedGB, $pctText),
            'ar' => sprintf('استهلاك ملحوظ مسجل: %.2f جيجابايت (%s).', $usedGB, $pctText),
            'ru' => sprintf('Зафиксировано заметное потребление: %.2f ГБ (%s).', $usedGB, $pctText),
            'zh' => sprintf('已记录显著流量消耗：%.2f GB（%s）。', $usedGB, $pctText),
            default => sprintf('Significant usage recorded: %.2f GB (%s).', $usedGB, $pctText),
        };
    }

    if ($onlineAt) {
        $onlineText = diag_format_timestamp($onlineAt, $l);
        $reasons[] = match ($l) {
            'fa' => 'آخرین زمان آنلاین گزارش‌شده توسط پنل: ' . $onlineText,
            'ar' => 'آخر ظهور متصل أبلغت عنه اللوحة: ' . $onlineText,
            'ru' => 'Последний онлайн по данным панели: ' . $onlineText,
            'zh' => '面板报告的最后在线时间：' . $onlineText,
            default => 'Last online reported by panel: ' . $onlineText,
        };
    }

    if (!empty($panelData['sub_updated_at'])) {
        $subText = diag_format_timestamp($panelData['sub_updated_at'], $l);
        $reasons[] = match ($l) {
            'fa' => 'آخرین زمان دریافت اشتراک از پنل: ' . $subText,
            'ar' => 'آخر تحديث للاشتراك من اللوحة: ' . $subText,
            'ru' => 'Последнее обновление подписки в панели: ' . $subText,
            'zh' => '面板最后拉取订阅时间：' . $subText,
            default => 'Last subscription update on panel: ' . $subText,
        };
    }

    return [
        'verdict' => $verdict,
        'verdict_label' => $verdictLabels[$verdict][$l],
        'verdict_fa' => $verdictLabels[$verdict]['fa'],
        'verdict_en' => $verdictLabels[$verdict]['en'],
        'refund' => $refund,
        'refund_label' => $refundLabels[$refundKey][$l],
        'refund_fa' => $refundLabels[$refundKey]['fa'],
        'refund_en' => $refundLabels[$refundKey]['en'],
        'used_mb' => round($usedMB, 2),
        'used_gb' => round($usedGB, 2),
        'limit_gb' => round($limitGB, 2),
        'usage_pct' => $usagePct,
        'remaining_days' => $remainingDays,
        'total_fetches' => $totalFetches,
        'has_outdated_client' => $hasOutdatedClient,
        'panel_client' => $panelClient,
        'reasons' => $reasons,
    ];
}

/**
 * Controlled, privacy-safe Xray access-log parser.
 *
 * Strictly strips URL paths, query parameters, and subdomains.
 * Returns only coarse traffic category counts and accepted/rejected/timeout ratios.
 */
function diag_parse_xray_log(string $rawLog, ?string $usernameFilter = null): array
{
    $categories = [
        'messaging' => 0,
        'video_streaming' => 0,
        'social' => 0,
        'general_web' => 0,
        'cdn_keepalive' => 0,
        'other' => 0,
    ];
    $connectivity = [
        'accepted' => 0,
        'rejected' => 0,
        'timeout' => 0,
        'total' => 0,
        'accepted_pct' => 0.0,
        'rejected_pct' => 0.0,
        'timeout_pct' => 0.0,
    ];

    $filter = $usernameFilter !== null ? strtolower(trim($usernameFilter)) : '';
    $lines = preg_split('/\r\n|\r|\n/', $rawLog) ?: [];
    $processed = 0;

    foreach ($lines as $line) {
        if ($processed >= 5000) {
            break;
        }
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if ($filter !== '' && !str_contains(strtolower($line), $filter)) {
            continue;
        }
        $processed++;
        $lower = strtolower($line);

        if (str_contains($lower, 'rejected') || str_contains($lower, 'failed') || str_contains($lower, 'refused') || str_contains($lower, 'reset')) {
            $connectivity['rejected']++;
        } elseif (str_contains($lower, 'timeout') || str_contains($lower, 'deadline exceeded') || str_contains($lower, 'i/o timeout')) {
            $connectivity['timeout']++;
        } elseif (str_contains($lower, 'accepted')) {
            $connectivity['accepted']++;
        }

        $host = '';
        if (preg_match('/(?:tcp|udp):([a-z0-9.-]+):[0-9]+/i', $line, $m)) {
            $host = strtolower($m[1]);
        } elseif (preg_match('/https?:\/\/([a-z0-9.-]+)/i', $line, $m)) {
            $host = strtolower($m[1]);
        }
        $parts = $host !== '' ? explode('.', $host) : [];
        $rootDomain = count($parts) >= 2 ? $parts[count($parts) - 2] . '.' . $parts[count($parts) - 1] : $host;

        if ($rootDomain === '' || filter_var($rootDomain, FILTER_VALIDATE_IP)) {
            $categories['other']++;
        } elseif (preg_match('/(telegram|t\.me|whatsapp|signal|discord|viber|slack)\./i', $rootDomain . '.')) {
            $categories['messaging']++;
        } elseif (preg_match('/(youtube|youtu|googlevideo|netflix|twitch|vimeo|spotify|aparat)\./i', $rootDomain . '.')) {
            $categories['video_streaming']++;
        } elseif (preg_match('/(instagram|cdninstagram|facebook|fbcdn|twitter|x\.com|twimg|tiktok|reddit|linkedin|pinterest)\./i', $rootDomain . '.')) {
            $categories['social']++;
        } elseif (preg_match('/(cloudflare|gstatic|googleapis|akamaiedge|cloudfront|fastly|apple|icloud|msftconnecttest|connectivitycheck)\./i', $rootDomain . '.')) {
            $categories['cdn_keepalive']++;
        } else {
            $categories['general_web']++;
        }
    }

    $totalConn = $connectivity['accepted'] + $connectivity['rejected'] + $connectivity['timeout'];
    $connectivity['total'] = $totalConn;
    if ($totalConn > 0) {
        $connectivity['accepted_pct'] = round(($connectivity['accepted'] / $totalConn) * 100, 1);
        $connectivity['rejected_pct'] = round(($connectivity['rejected'] / $totalConn) * 100, 1);
        $connectivity['timeout_pct'] = round(($connectivity['timeout'] / $totalConn) * 100, 1);
    }

    return [
        'categories' => $categories,
        'connectivity' => $connectivity,
        'sample_lines' => $processed,
    ];
}

function diag_save_xray_summary(PDO $pdo, string $username, string $sourceMode, array $summary, string $adminUser, int $ttlHours = 48): void
{
    diag_ensure_schema($pdo);
    $ttlHours = max(1, min(168, (int) $ttlHours));
    $stmt = $pdo->prepare("
        INSERT INTO xray_diag_summaries (username, source_mode, categories_json, connectivity_json, sample_lines, created_by, created_at, expires_at)
        VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$ttlHours} HOUR))
    ");
    $stmt->execute([
        substr($username, 0, 191),
        $sourceMode === 'file' ? 'file' : 'paste',
        json_encode($summary['categories'] ?? [], JSON_UNESCAPED_UNICODE),
        json_encode($summary['connectivity'] ?? [], JSON_UNESCAPED_UNICODE),
        (int) ($summary['sample_lines'] ?? 0),
        substr($adminUser, 0, 128),
    ]);
}

function diag_purge_expired(PDO $pdo): int
{
    $stmt = $pdo->prepare("DELETE FROM xray_diag_summaries WHERE expires_at <= UTC_TIMESTAMP()");
    $stmt->execute();
    return $stmt->rowCount();
}

function diag_normalize_query(string $raw): string
{
    $q = trim($raw);
    if (str_starts_with($q, '@')) {
        $q = ltrim($q, '@');
    }
    return trim($q);
}

/**
 * Search local invoices across panel username, invoice token, Telegram ID, @username, and custom name.
 */
function diag_search_candidates(PDO $pdo, string $rawQuery, int $limit = 15): array
{
    $q = diag_normalize_query($rawQuery);
    if ($q === '') {
        return [];
    }
    $limit = max(1, min(50, $limit));
    $like = '%' . $q . '%';

    try {
        $stmt = $pdo->prepare("
            SELECT i.id_invoice, i.username AS panel_username, i.id_user, i.Service_location,
                   i.Status, i.name_product, i.price_product, i.time_sell,
                   u.username AS tg_username, u.namecustom AS tg_name
            FROM invoice i
            LEFT JOIN `user` u ON CAST(u.id AS CHAR) = CAST(i.id_user AS CHAR)
            WHERE LOWER(COALESCE(i.username, '')) LIKE LOWER(?)
               OR LOWER(COALESCE(i.id_invoice, '')) = LOWER(?)
               OR CAST(i.id_user AS CHAR) = ?
               OR CAST(i.id_user AS CHAR) LIKE ?
               OR LOWER(COALESCE(u.username, '')) LIKE LOWER(?)
               OR LOWER(COALESCE(u.namecustom, '')) LIKE LOWER(?)
            ORDER BY
                CASE
                    WHEN LOWER(COALESCE(i.username, '')) = LOWER(?) THEN 0
                    WHEN LOWER(COALESCE(i.id_invoice, '')) = LOWER(?) THEN 1
                    WHEN CAST(i.id_user AS CHAR) = ? THEN 2
                    WHEN LOWER(COALESCE(u.username, '')) = LOWER(?) THEN 3
                    ELSE 4
                END,
                CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT " . (int) $limit
        );
        $stmt->execute([$like, $q, $q, $like, $like, $like, $q, $q, $q, $q]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('diag_search_candidates invoice join error: ' . $e->getMessage());
        try {
            $stmt = $pdo->prepare("
                SELECT i.id_invoice, i.username AS panel_username, i.id_user, i.Service_location,
                       i.Status, i.name_product, i.price_product, i.time_sell,
                       NULL AS tg_username, NULL AS tg_name
                FROM invoice i
                WHERE LOWER(COALESCE(i.username, '')) LIKE LOWER(?)
                   OR LOWER(COALESCE(i.id_invoice, '')) = LOWER(?)
                   OR CAST(i.id_user AS CHAR) LIKE ?
                ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
                LIMIT " . (int) $limit
            );
            $stmt->execute([$like, $q, $like]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e2) {
            error_log('diag_search_candidates fallback error: ' . $e2->getMessage());
            return [];
        }
    }
}

function diag_recent_candidates(PDO $pdo, int $limit = 8): array
{
    $limit = max(1, min(30, $limit));
    try {
        $stmt = $pdo->query("
            SELECT i.id_invoice, i.username AS panel_username, i.id_user, i.Service_location,
                   i.Status, i.name_product, i.price_product, i.time_sell,
                   u.username AS tg_username, u.namecustom AS tg_name
            FROM invoice i
            LEFT JOIN `user` u ON CAST(u.id AS CHAR) = CAST(i.id_user AS CHAR)
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT " . (int) $limit
        );
        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        return [];
    }
}
