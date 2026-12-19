<?php
/**
 * Country Internet Disruption Radar
 *
 * Verified public APIs:
 * 1. IODA (Georgia Tech): https://api.ioda.inetintel.cc.gatech.edu/v2/signals/raw/country/{CC} (keyless)
 * 2. OONI: https://api.ooni.io/api/v1/aggregation?probe_cc={CC}&... (keyless)
 * 3. Cloudflare Radar API v4: https://api.cloudflare.com/client/v4/radar/annotations/outages (requires MIRZA_CF_RADAR_TOKEN)
 * 4. Optional custom feed: MIRZA_CUSTOM_RADAR_URL (JSON returning status/score/note)
 *
 * ArvanCloud Radar and NetBlocks do not expose official open unauthenticated REST APIs;
 * they are surfaced transparently as reference links rather than fabricated endpoints.
 */

function radar_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $migration = __DIR__ . '/../db/migrations/023_outage_radar.php';
    if (is_file($migration)) {
        $fn = require $migration;
        if (is_callable($fn)) {
            $fn($pdo, null);
        }
    }
    $done = true;
}

function radar_is_safe_public_url(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
    $ips = @gethostbynamel($host);
    if (!is_array($ips) || empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
    }
    return true;
}

function radar_http_get_json(string $url, array $headers = [], int $timeoutSec = 8, bool $followRedirects = true): array
{
    $allowInsecure = in_array(strtolower(trim((string) (getenv('MIRZA_ALLOW_INSECURE_SSL') ?: '0'))), ['1', 'true', 'on', 'yes'], true);
    $ch = curl_init();
    $defaultHeaders = [
        'Accept: application/json',
        'User-Agent: StoreBot-OutageRadar/1.0 (+https://github.com/DramirzZ/mirzabot-store)',
    ];
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $followRedirects,
        CURLOPT_MAXREDIRS => $followRedirects ? 3 : 0,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => max(3, min(15, $timeoutSec)),
        CURLOPT_SSL_VERIFYPEER => !$allowInsecure,
        CURLOPT_SSL_VERIFYHOST => $allowInsecure ? 0 : 2,
        CURLOPT_HTTPHEADER => array_merge($defaultHeaders, $headers),
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => curl_error($ch) ?: 'Network error'];
    }
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $decoded = json_decode((string) $body, true);
    if ($http < 200 || $http >= 300 || !is_array($decoded)) {
        return ['ok' => false, 'status' => $http, 'data' => null, 'error' => $http >= 400 ? "HTTP {$http}" : 'Invalid JSON'];
    }
    return ['ok' => true, 'status' => $http, 'data' => $decoded, 'error' => null];
}

function radar_median(array $vals): ?float
{
    $clean = array_values(array_filter($vals, static fn($v) => $v !== null && is_numeric($v)));
    $n = count($clean);
    if ($n === 0) {
        return null;
    }
    sort($clean, SORT_NUMERIC);
    $mid = intdiv($n, 2);
    return ($n % 2 === 0) ? (($clean[$mid - 1] + $clean[$mid]) / 2.0) : (float) $clean[$mid];
}

function radar_status_label(string $status, string $lang = 'fa'): string
{
    static $map = [
        'normal' => [
            'fa' => 'پایدار / عادی',
            'en' => 'Normal',
            'ar' => 'مستقر / طبيعي',
            'ru' => 'Норма / Стабильно',
            'zh' => '正常 / 稳定',
        ],
        'degraded' => [
            'fa' => 'اختلال یا افت کیفیت',
            'en' => 'Degraded',
            'ar' => 'تراجع في الجودة / اضطراب',
            'ru' => 'Снижение качества / Сбои',
            'zh' => '质量下降 / 局部中断',
        ],
        'major_outage' => [
            'fa' => 'اختلال گسترده',
            'en' => 'Major Outage',
            'ar' => 'انقطاع واسع',
            'ru' => 'Крупный сбой',
            'zh' => '大规模中断',
        ],
        'token_required' => [
            'fa' => 'نیاز به توکن',
            'en' => 'Token Required',
            'ar' => 'يتطلب رمز API',
            'ru' => 'Нужен токен',
            'zh' => '需要令牌',
        ],
        'reference_only' => [
            'fa' => 'لینک مرجع رسمی',
            'en' => 'Reference Only',
            'ar' => 'مرجع رسمي',
            'ru' => 'Официальная ссылка',
            'zh' => '官方参考链接',
        ],
        'unknown' => [
            'fa' => 'نامشخص (عدم دسترسی موقت)',
            'en' => 'Unknown',
            'ar' => 'غير معروف',
            'ru' => 'Неизвестно',
            'zh' => '未知',
        ],
    ];
    $l = in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $lang : 'en';
    return $map[$status][$l] ?? $map['unknown'][$l];
}

function radar_localized_detail(string $sourceKey, array $summary, string $lang = 'fa'): string
{
    $l = in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $lang : 'en';
    $code = (string) ($summary['detail_code'] ?? '');
    if ($sourceKey === 'ioda') {
        $ratio = $summary['worst_ratio_pct'] ?? null;
        if ($ratio !== null) {
            return match ($l) {
                'fa' => "شاخص نسبت به میانه ۷ روزه: {$ratio}%",
                'ar' => "المؤشر مقارنة بوسيط 7 أيام: {$ratio}%",
                'ru' => "Отношение к 7-дневной медиане: {$ratio}%",
                'zh' => "相对7日中位值比率：{$ratio}%",
                default => "Ratio vs 7-day median: {$ratio}%",
            };
        }
        if ($code === 'fetch_error') {
            return match ($l) {
                'fa' => 'عدم دریافت پاسخ از API عمومی IODA',
                'ar' => 'تعذر الاتصال بواجهة IODA العامة',
                'ru' => 'Нет ответа от публичного API IODA',
                'zh' => '无法从 IODA 公共 API 获取响应',
                default => 'No response from public IODA API',
            };
        }
        return match ($l) {
            'fa' => 'داده کافی در بازه ۷ روزه موجود نبود',
            'ar' => 'لا توجد بيانات كافية خلال 7 أيام',
            'ru' => 'Недостаточно данных за последние 7 дней',
            'zh' => '过去7天数据点不足',
            default => 'Insufficient data points over the last 7 days',
        };
    }

    if ($sourceKey === 'ooni') {
        $pct = $summary['interference_pct'] ?? null;
        $cnt = (int) ($summary['measurement_count'] ?? 0);
        if ($pct !== null && $cnt > 0) {
            return match ($l) {
                'fa' => "نسبت ناهنجاری/خطا در آخرین روز: {$pct}% (از {$cnt} تست)",
                'ar' => "نسبة الشذوذ/الأخطاء في آخر يوم: {$pct}% (من {$cnt} قياس)",
                'ru' => "Доля аномалий/ошибок за последний день: {$pct}% (из {$cnt} тестов)",
                'zh' => "最近一天异常/失败占比：{$pct}%（共 {$cnt} 次测试）",
                default => "Latest-day anomaly/failure ratio: {$pct}% ({$cnt} measurements)",
            };
        }
        if ($code === 'fetch_error') {
            return match ($l) {
                'fa' => 'عدم دریافت پاسخ از API عمومی OONI',
                'ar' => 'تعذر الاتصال بواجهة OONI العامة',
                'ru' => 'Нет ответа от публичного API OONI',
                'zh' => '无法从 OONI 公共 API 获取响应',
                default => 'No response from public OONI API',
            };
        }
        return match ($l) {
            'fa' => 'اندازه‌گیری تازه‌ای در ۷ روز اخیر ثبت نشده است',
            'ar' => 'لا توجد قياسات حديثة خلال 7 أيام',
            'ru' => 'Нет свежих измерений за 7 дней',
            'zh' => '过去7天暂无最新测量记录',
            default => 'No recent measurements over the last 7 days',
        };
    }

    if ($sourceKey === 'cloudflare') {
        if ($code === 'token_required') {
            return match ($l) {
                'fa' => 'برای فعال‌سازی، متغیر محیطی MIRZA_CF_RADAR_TOKEN را با توکن Radar API تنظیم کنید.',
                'ar' => 'لتفعيل هذه الخدمة، اضبط متغير البيئة MIRZA_CF_RADAR_TOKEN برمز Radar API.',
                'ru' => 'Для активации задайте переменную окружения MIRZA_CF_RADAR_TOKEN.',
                'zh' => '如需启用，请配置环境变量 MIRZA_CF_RADAR_TOKEN。',
                default => 'Set environment variable MIRZA_CF_RADAR_TOKEN to enable Cloudflare Radar v4.',
            };
        }
        if ($code === 'fetch_error') {
            return match ($l) {
                'fa' => 'خطا در دریافت داده از Cloudflare Radar API',
                'ar' => 'خطأ في جلب البيانات من Cloudflare Radar API',
                'ru' => 'Ошибка получения данных от Cloudflare Radar API',
                'zh' => '获取 Cloudflare Radar API 数据失败',
                default => 'Failed to fetch data from Cloudflare Radar API',
            };
        }
        $active = (int) ($summary['active_outages'] ?? 0);
        if ($active > 0) {
            return match ($l) {
                'fa' => "{$active} اختلال فعال/تازه در Cloudflare Radar ثبت شده است.",
                'ar' => "تم تسجيل {$active} انقطاع نشط/حديث في Cloudflare Radar.",
                'ru' => "Зафиксировано активных/недавних сбоев в Cloudflare Radar: {$active}.",
                'zh' => "Cloudflare Radar 检测到 {$active} 起活跃/近期中断。",
                default => "{$active} active/recent outage annotation(s) reported by Cloudflare Radar.",
            };
        }
        return match ($l) {
            'fa' => 'اختلال فعالی در ۷ روز گذشته گزارش نشده است.',
            'ar' => 'لم يتم الإبلاغ عن انقطاعات نشطة خلال آخر 7 أيام.',
            'ru' => 'Активных сбоев за последние 7 дней не зафиксировано.',
            'zh' => '过去7天未报告活跃中断事件。',
            default => 'No active outages reported over the last 7 days.',
        };
    }

    if ($sourceKey === 'custom_feed') {
        if ($code === 'reference_only') {
            return match ($l) {
                'fa' => 'API عمومی بدون احراز هویت رسمی ارائه نمی‌دهند؛ به‌عنوان لینک مرجع یا از طریق MIRZA_CUSTOM_RADAR_URL قابل اتصال هستند.',
                'ar' => 'لا توفر واجهة برمجة عامة بدون مصادقة؛ متاحة كروابط مرجعية أو عبر MIRZA_CUSTOM_RADAR_URL.',
                'ru' => 'Публичного API без авторизации нет; доступны официальные ссылки или свой фид MIRZA_CUSTOM_RADAR_URL.',
                'zh' => '未提供官方免鉴权公开 API；可作为官方参考链接查看，或通过 MIRZA_CUSTOM_RADAR_URL 接入自定义源。',
                default => 'No official unauthenticated public REST API; surfaced as reference links or via MIRZA_CUSTOM_RADAR_URL.',
            };
        }
        if ($code === 'fetch_error') {
            return match ($l) {
                'fa' => 'خطا در دریافت فید سفارشی',
                'ar' => 'خطأ في جلب المصدر المخصص',
                'ru' => 'Ошибка загрузки пользовательского фида',
                'zh' => '获取自定义雷达源失败',
                default => 'Failed to fetch custom radar feed',
            };
        }
    }

    return (string) ($summary['detail'] ?? '');
}

/**
 * Fetch & score IODA (Georgia Tech) raw country signals (bgp + ping-slash24).
 */
function radar_fetch_ioda(string $cc = 'IR'): array
{
    $until = time();
    $from = $until - (7 * 86400);
    $url = 'https://api.ioda.inetintel.cc.gatech.edu/v2/signals/raw/country/' . rawurlencode(strtoupper($cc))
        . '?from=' . $from . '&until=' . $until . '&datasource=bgp&datasource=ping-slash24';
    $res = radar_http_get_json($url, [], 9);
    if (!$res['ok']) {
        return [
            'source_key' => 'ioda',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'IODA (Georgia Tech)', 'detail_code' => 'fetch_error', 'detail' => 'عدم دریافت پاسخ از API عمومی IODA'],
            'series' => [],
            'error_msg' => substr((string) $res['error'], 0, 250),
        ];
    }

    $groups = $res['data']['data'] ?? [];
    $metrics = [];
    $worstRatio = null;
    $timeline = [];

    foreach ($groups as $rowList) {
        if (!is_array($rowList)) {
            continue;
        }
        foreach ($rowList as $entry) {
            if (!is_array($entry) || empty($entry['datasource']) || empty($entry['values']) || !is_array($entry['values'])) {
                continue;
            }
            $ds = (string) $entry['datasource'];
            $values = $entry['values'];
            $nonNull = array_values(array_filter($values, static fn($v) => $v !== null && is_numeric($v)));
            if (count($nonNull) < 12) {
                $metrics[$ds] = ['ratio_pct' => null, 'note' => 'insufficient_points'];
                continue;
            }
            $baseline = radar_median($nonNull);
            $last3 = array_slice($nonNull, -3);
            $recent = radar_median($last3);
            $ratio = ($baseline !== null && $baseline > 0 && $recent !== null) ? round(($recent / $baseline) * 100, 1) : null;
            $metrics[$ds] = ['ratio_pct' => $ratio, 'recent' => round((float) $recent, 1), 'baseline' => round((float) $baseline, 1)];
            if ($ratio !== null && ($worstRatio === null || $ratio < $worstRatio)) {
                $worstRatio = $ratio;
            }
            if (empty($timeline)) {
                $step = max(1, (int) ($entry['step'] ?? 300));
                $startTs = (int) ($entry['from'] ?? $from);
                $tail = array_slice($values, -48);
                $tailOffset = max(0, count($values) - count($tail));
                foreach ($tail as $idx => $val) {
                    $timeline[] = [
                        'ts' => $startTs + (($tailOffset + $idx) * $step),
                        'v' => $val !== null && is_numeric($val) ? round((float) $val, 1) : null,
                    ];
                }
            }
        }
    }

    if ($worstRatio === null) {
        $status = 'unknown';
        $score = null;
    } elseif ($worstRatio < 50) {
        $status = 'major_outage';
        $score = (int) max(0, min(100, round($worstRatio)));
    } elseif ($worstRatio < 90) {
        $status = 'degraded';
        $score = (int) max(0, min(100, round($worstRatio)));
    } else {
        $status = 'normal';
        $score = (int) max(0, min(100, round(min(100, $worstRatio))));
    }

    return [
        'source_key' => 'ioda',
        'status' => $status,
        'score' => $score,
        'summary' => [
            'label' => 'IODA (Georgia Tech)',
            'detail_code' => $worstRatio !== null ? 'ok' : 'insufficient',
            'worst_ratio_pct' => $worstRatio,
            'datasources' => $metrics,
            'detail' => $worstRatio !== null ? "شاخص نسبت به میانه ۷ روزه: {$worstRatio}%" : 'داده کافی در بازه ۷ روزه موجود نبود',
        ],
        'series' => $timeline,
        'error_msg' => null,
    ];
}

/**
 * Fetch & score OONI public aggregation API (anomaly/confirmed ratio for probe_cc).
 */
function radar_fetch_ooni(string $cc = 'IR'): array
{
    $until = gmdate('Y-m-d');
    $since = gmdate('Y-m-d', time() - (7 * 86400));
    $url = 'https://api.ooni.io/api/v1/aggregation?probe_cc=' . rawurlencode(strtoupper($cc))
        . '&since=' . $since . '&until=' . $until . '&axis_x=measurement_start_day';
    $res = radar_http_get_json($url, [], 9);
    if (!$res['ok']) {
        return [
            'source_key' => 'ooni',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'OONI Measurements', 'detail_code' => 'fetch_error', 'detail' => 'عدم دریافت پاسخ از API عمومی OONI'],
            'series' => [],
            'error_msg' => substr((string) $res['error'], 0, 250),
        ];
    }

    $rows = $res['data']['result'] ?? [];
    if (!is_array($rows) || empty($rows)) {
        return [
            'source_key' => 'ooni',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'OONI Measurements', 'detail_code' => 'empty', 'detail' => 'اندازه‌گیری تازه‌ای در ۷ روز اخیر ثبت نشده است'],
            'series' => [],
            'error_msg' => null,
        ];
    }

    $timeline = [];
    $latest = end($rows);
    foreach ($rows as $r) {
        $total = max(0, (int) ($r['measurement_count'] ?? 0));
        $anom = max(0, (int) ($r['anomaly_count'] ?? 0));
        $conf = max(0, (int) ($r['confirmed_count'] ?? 0));
        $fail = max(0, (int) ($r['failure_count'] ?? 0));
        $badPct = $total > 0 ? round((($anom + $conf + $fail) / $total) * 100, 1) : 0.0;
        $timeline[] = [
            'day' => (string) ($r['measurement_start_day'] ?? ''),
            'total' => $total,
            'bad_pct' => $badPct,
        ];
    }

    $lTotal = max(0, (int) ($latest['measurement_count'] ?? 0));
    $lBad = max(0, (int) ($latest['anomaly_count'] ?? 0)) + max(0, (int) ($latest['confirmed_count'] ?? 0)) + max(0, (int) ($latest['failure_count'] ?? 0));
    $lBadPct = $lTotal > 0 ? round(($lBad / $lTotal) * 100, 1) : null;

    if ($lBadPct === null || $lTotal < 10) {
        $status = 'unknown';
        $score = null;
    } elseif ($lBadPct >= 60) {
        $status = 'major_outage';
        $score = (int) max(0, round(100 - $lBadPct));
    } elseif ($lBadPct >= 30) {
        $status = 'degraded';
        $score = (int) max(0, round(100 - $lBadPct));
    } else {
        $status = 'normal';
        $score = (int) max(0, min(100, round(100 - $lBadPct)));
    }

    return [
        'source_key' => 'ooni',
        'status' => $status,
        'score' => $score,
        'summary' => [
            'label' => 'OONI Measurements',
            'detail_code' => $lBadPct !== null ? 'ok' : 'empty',
            'latest_day' => (string) ($latest['measurement_start_day'] ?? ''),
            'measurement_count' => $lTotal,
            'interference_pct' => $lBadPct,
            'detail' => $lBadPct !== null ? "نسبت ناهنجاری/خطا در آخرین روز: {$lBadPct}% (از {$lTotal} تست)" : 'تعداد نمونه کافی نبود',
        ],
        'series' => $timeline,
        'error_msg' => null,
    ];
}

/**
 * Fetch Cloudflare Radar v4 outages (optional MIRZA_CF_RADAR_TOKEN).
 */
function radar_fetch_cloudflare(string $cc = 'IR'): array
{
    $token = trim((string) (getenv('MIRZA_CF_RADAR_TOKEN') ?: ''));
    if ($token === '') {
        return [
            'source_key' => 'cloudflare',
            'status' => 'token_required',
            'score' => null,
            'summary' => [
                'label' => 'Cloudflare Radar v4',
                'detail_code' => 'token_required',
                'detail' => 'برای فعال‌سازی، متغیر محیطی MIRZA_CF_RADAR_TOKEN را با توکن Radar API تنظیم کنید.',
            ],
            'series' => [],
            'error_msg' => null,
        ];
    }

    $url = 'https://api.cloudflare.com/client/v4/radar/annotations/outages?location=' . rawurlencode(strtoupper($cc)) . '&dateRange=7d&limit=10';
    $res = radar_http_get_json($url, ['Authorization: Bearer ' . $token], 9);
    if (!$res['ok']) {
        return [
            'source_key' => 'cloudflare',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'Cloudflare Radar v4', 'detail_code' => 'fetch_error', 'detail' => 'خطا در دریافت داده از Cloudflare Radar API'],
            'series' => [],
            'error_msg' => substr((string) $res['error'], 0, 250),
        ];
    }

    $annotations = $res['data']['result']['annotations'] ?? [];
    $activeOutages = 0;
    $events = [];
    foreach ($annotations as $a) {
        if (!is_array($a)) {
            continue;
        }
        $endDate = $a['endDate'] ?? null;
        if (empty($endDate) || strtotime((string) $endDate) > time() - 3600) {
            $activeOutages++;
        }
        $events[] = [
            'start' => (string) ($a['startDate'] ?? ''),
            'end' => (string) ($endDate ?? ''),
            'scope' => (string) ($a['scope'] ?? ''),
            'cause' => (string) ($a['outage']['outageCause'] ?? ''),
            'type' => (string) ($a['outage']['outageType'] ?? ''),
        ];
    }

    $status = $activeOutages >= 2 ? 'major_outage' : ($activeOutages === 1 ? 'degraded' : 'normal');
    $score = $status === 'major_outage' ? 30 : ($status === 'degraded' ? 68 : 96);

    return [
        'source_key' => 'cloudflare',
        'status' => $status,
        'score' => $score,
        'summary' => [
            'label' => 'Cloudflare Radar v4',
            'detail_code' => 'ok',
            'active_outages' => $activeOutages,
            'recent_events' => count($events),
            'detail' => $activeOutages > 0 ? "{$activeOutages} اختلال فعال/تازه در Cloudflare Radar ثبت شده است." : 'اختلال فعالی در ۷ روز گذشته گزارش نشده است.',
        ],
        'series' => $events,
        'error_msg' => null,
    ];
}

/**
 * Optional custom JSON webhook/feed (MIRZA_CUSTOM_RADAR_URL) or honest reference status.
 */
function radar_fetch_custom(): array
{
    $url = trim((string) (getenv('MIRZA_CUSTOM_RADAR_URL') ?: ''));
    if ($url === '') {
        return [
            'source_key' => 'custom_feed',
            'status' => 'reference_only',
            'score' => null,
            'summary' => [
                'label' => 'ArvanCloud Radar / NetBlocks',
                'detail_code' => 'reference_only',
                'detail' => 'API عمومی بدون احراز هویت رسمی ارائه نمی‌دهند؛ به‌عنوان لینک مرجع یا از طریق MIRZA_CUSTOM_RADAR_URL قابل اتصال هستند.',
                'links' => [
                    ['name' => 'ArvanCloud Radar', 'url' => 'https://radar.arvancloud.ir/'],
                    ['name' => 'NetBlocks', 'url' => 'https://netblocks.org/'],
                ],
            ],
            'series' => [],
            'error_msg' => null,
        ];
    }

    if (!radar_is_safe_public_url($url)) {
        return [
            'source_key' => 'custom_feed',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'Custom Radar Feed', 'detail_code' => 'fetch_error', 'detail' => 'خطا در دریافت فید سفارشی'],
            'series' => [],
            'error_msg' => 'Blocked unsafe custom radar URL',
        ];
    }

    $res = radar_http_get_json($url, [], 7, false);
    if (!$res['ok']) {
        return [
            'source_key' => 'custom_feed',
            'status' => 'unknown',
            'score' => null,
            'summary' => ['label' => 'Custom Radar Feed', 'detail_code' => 'fetch_error', 'detail' => 'خطا در دریافت فید سفارشی'],
            'series' => [],
            'error_msg' => substr((string) $res['error'], 0, 250),
        ];
    }

    $st = strtolower((string) ($res['data']['status'] ?? 'unknown'));
    if (!in_array($st, ['normal', 'degraded', 'major_outage'], true)) {
        $st = 'unknown';
    }
    $sc = isset($res['data']['score']) && is_numeric($res['data']['score']) ? max(0, min(100, (int) $res['data']['score'])) : null;

    return [
        'source_key' => 'custom_feed',
        'status' => $st,
        'score' => $sc,
        'summary' => [
            'label' => 'Custom Radar Feed',
            'detail_code' => 'custom',
            'detail' => substr((string) ($res['data']['note'] ?? 'Custom radar feed OK'), 0, 220),
        ],
        'series' => [],
        'error_msg' => null,
    ];
}

function radar_refresh_all(PDO $pdo, string $cc = 'IR', int $ttlMinutes = 15): array
{
    radar_ensure_schema($pdo);
    $ttlMinutes = max(5, min(180, (int) $ttlMinutes));
    $sources = [
        radar_fetch_ioda($cc),
        radar_fetch_ooni($cc),
        radar_fetch_cloudflare($cc),
        radar_fetch_custom(),
    ];

    $stmt = $pdo->prepare("
        INSERT INTO outage_radar_cache
            (country_code, source_key, status, score, summary_json, series_json, error_msg, fetched_at, expires_at)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$ttlMinutes} MINUTE))
        ON DUPLICATE KEY UPDATE
            status = VALUES(status),
            score = VALUES(score),
            summary_json = VALUES(summary_json),
            series_json = VALUES(series_json),
            error_msg = VALUES(error_msg),
            fetched_at = UTC_TIMESTAMP(),
            expires_at = VALUES(expires_at)
    ");

    foreach ($sources as $s) {
        $stmt->execute([
            strtoupper(substr($cc, 0, 2)),
            $s['source_key'],
            $s['status'],
            $s['score'],
            json_encode($s['summary'], JSON_UNESCAPED_UNICODE),
            json_encode($s['series'], JSON_UNESCAPED_UNICODE),
            $s['error_msg'],
        ]);
    }

    return radar_get_snapshot($pdo, $cc, false);
}

/**
 * Compute composite country status from cached rows (or trigger refresh if stale/missing).
 */
function radar_get_snapshot(PDO $pdo, string $cc = 'IR', bool $autoRefresh = true): array
{
    radar_ensure_schema($pdo);
    $cc = strtoupper(substr($cc, 0, 2));
    $stmt = $pdo->prepare("
        SELECT *, (expires_at <= UTC_TIMESTAMP()) AS is_expired
        FROM outage_radar_cache
        WHERE country_code = ?
        ORDER BY FIELD(source_key,'ioda','ooni','cloudflare','custom_feed')
    ");
    $stmt->execute([$cc]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $needsRefresh = empty($rows);
    if (!$needsRefresh) {
        foreach ($rows as $r) {
            if (!empty($r['is_expired'])) {
                $needsRefresh = true;
                break;
            }
        }
    }
    if ($autoRefresh && $needsRefresh) {
        return radar_refresh_all($pdo, $cc, 15);
    }

    $sources = [];
    $scores = [];
    $hasMajor = false;
    $hasDegraded = false;
    $latestFetch = null;

    foreach ($rows as $r) {
        $decodedSummary = json_decode((string) $r['summary_json'], true) ?: [];
        $decodedSeries = json_decode((string) $r['series_json'], true) ?: [];
        $st = (string) $r['status'];
        if ($st === 'major_outage') {
            $hasMajor = true;
        } elseif ($st === 'degraded') {
            $hasDegraded = true;
        }
        if ($r['score'] !== null && is_numeric($r['score'])) {
            $scores[] = (int) $r['score'];
        }
        if ($latestFetch === null || strcmp((string) $r['fetched_at'], $latestFetch) > 0) {
            $latestFetch = (string) $r['fetched_at'];
        }
        $sources[$r['source_key']] = [
            'source_key' => $r['source_key'],
            'status' => $st,
            'score' => $r['score'] !== null ? (int) $r['score'] : null,
            'summary' => $decodedSummary,
            'series' => $decodedSeries,
            'error_msg' => $r['error_msg'],
            'fetched_at' => $r['fetched_at'],
            'expires_at' => $r['expires_at'],
        ];
    }

    $overall = 'unknown';
    if ($hasMajor) {
        $overall = 'major_outage';
    } elseif ($hasDegraded) {
        $overall = 'degraded';
    } elseif (!empty($scores)) {
        $overall = 'normal';
    }
    $avgScore = !empty($scores) ? (int) round(array_sum($scores) / count($scores)) : null;

    return [
        'country_code' => $cc,
        'overall_status' => $overall,
        'overall_label_fa' => radar_status_label($overall, 'fa'),
        'overall_label_en' => radar_status_label($overall, 'en'),
        'score' => $avgScore,
        'fetched_at' => $latestFetch,
        'sources' => $sources,
    ];
}

/**
 * Format UTC timestamp stored by radar_refresh_all() in Asia/Tehran (for fa) or UTC (for other langs).
 */
function radar_format_tehran(?string $ts, string $lang = 'fa'): string
{
    if (!$ts) {
        return '—';
    }
    try {
        $dt = new DateTime($ts, new DateTimeZone('UTC'));
        if ($lang === 'fa') {
            $dt->setTimezone(new DateTimeZone('Asia/Tehran'));
            return $dt->format('Y/m/d H:i') . ' IRST';
        }
        return $dt->format('Y-m-d H:i') . ' UTC';
    } catch (Throwable $e) {
        return (string) $ts;
    }
}

/**
 * Cross-reference helper for panel/user_diagnostics.php & sub/portal.php (cache-only, zero blocking HTTP calls).
 */
function radar_cross_reference(PDO $pdo, string $cc = 'IR', string $lang = 'fa'): array
{
    try {
        $snap = radar_get_snapshot($pdo, $cc, false);
        return [
            'status' => $snap['overall_status'],
            'label_fa' => radar_status_label($snap['overall_status'], 'fa'),
            'label' => radar_status_label($snap['overall_status'], $lang),
            'score' => $snap['score'],
            'fetched_at' => $snap['fetched_at'],
            'is_disrupted' => in_array($snap['overall_status'], ['degraded', 'major_outage'], true),
        ];
    } catch (Throwable $e) {
        return [
            'status' => 'unknown',
            'label_fa' => radar_status_label('unknown', 'fa'),
            'label' => radar_status_label('unknown', $lang),
            'score' => null,
            'fetched_at' => null,
            'is_disrupted' => false,
        ];
    }
}
