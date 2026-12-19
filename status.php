<?php
/**
 * Public 5-Language Live Service Status Page (Minimal & Privacy-Safe)
 * - Zero internal panel names or panel software types exposed
 * - Zero exact online user counts, percentages, or raw latency numbers
 * - Qualitative relative connectivity bands only
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/function.php';
require_once __DIR__ . '/core/OpsService.php';

$lang = strtolower(trim((string) ($_GET['lang'] ?? 'fa')));
if (!in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true)) {
    $lang = 'fa';
}
$isRtl = in_array($lang, ['fa', 'ar'], true);

$dict = [
    'title'         => ['fa' => 'وضعیت اتصال سرویس', 'en' => 'Service Connection Status', 'ar' => 'حالة اتصال الخدمة', 'ru' => 'Статус подключения', 'zh' => '服务连接状态'],
    'svc_heading'   => ['fa' => 'وضعیت اتصال اشتراک‌ها', 'en' => 'Subscription Connectivity', 'ar' => 'حالة اتصال الاشتراكات', 'ru' => 'Состояние подписок', 'zh' => '订阅连接状态'],
    'net_heading'   => ['fa' => 'وضعیت اینترنت کشور', 'en' => 'National Internet Status', 'ar' => 'حالة الإنترنت المحلية', 'ru' => 'Состояние сети', 'zh' => '本地网络状态'],
    'hist_heading'  => ['fa' => 'پایداری ۳۰ روز اخیر', 'en' => 'Last 30 Days Stability', 'ar' => 'الاستقرار خلال آخر 30 يوماً', 'ru' => 'Стабильность за 30 дней', 'zh' => '过去 30 天稳定性'],
    'band_good'     => ['fa' => 'وضعیت اتصال اشتراک مناسب و پایدار است', 'en' => 'Subscription connection is healthy and stable', 'ar' => 'حالة اتصال الاشتراك مستقرة ومناسبة', 'ru' => 'Подключение стабильно и работает штатно', 'zh' => '订阅连接状态良好且稳定'],
    'band_fluct'    => ['fa' => 'اتصال در برخی اپراتورها با نوسان همراه است', 'en' => 'Connection is experiencing minor fluctuations on some ISPs', 'ar' => 'يوجد تذبذب بسيط في الاتصال لدى بعض المزودين', 'ru' => 'Наблюдаются колебания у некоторых провайдеров', 'zh' => '部分运营商线路存在轻微波动'],
    'band_down'     => ['fa' => 'اختلال شدید — اتصال موقتاً قطع یا ناپایدار است', 'en' => 'Severe disruption — connection is temporarily down or unstable', 'ar' => 'انقطاع أو اضطراب شديد مؤقت في الاتصال', 'ru' => 'Серьёзный сбой — соединение временно недоступно', 'zh' => '严重中断 — 连接暂时不可用或极不稳定'],
    'band_unknown'  => ['fa' => 'در حال بررسی وضعیت اتصال', 'en' => 'Checking connection status', 'ar' => 'جارٍ فحص حالة الاتصال', 'ru' => 'Проверка статуса соединения', 'zh' => '正在检测连接状态'],
    'net_good'      => ['fa' => 'وضعیت اینترنت عادی و پایدار است', 'en' => 'Internet conditions are normal', 'ar' => 'حالة الإنترنت طبيعية ومستقرة', 'ru' => 'Сеть работает в обычном режиме', 'zh' => '网络整体运行正常'],
    'net_fluct'     => ['fa' => 'افت کیفیت و نوسان در شبکه کشور مشاهده می‌شود', 'en' => 'Partial network degradation detected', 'ar' => 'تم رصد تراجع جزئي في جودة الشبكة', 'ru' => 'Зафиксировано снижение качества сети', 'zh' => '检测到局部网络波动'],
    'net_down'      => ['fa' => 'اختلال گسترده در اینترنت کشور گزارش شده است', 'en' => 'Widespread internet disruption detected', 'ar' => 'تم رصد انقطاع واسع في الإنترنت', 'ru' => 'Зафиксирован масштабный сбой интернета', 'zh' => '检测到大规模网络中断'],
    'footer'        => ['fa' => 'به‌روزرسانی خودکار وضعیت شبکه', 'en' => 'Automatic status refresh', 'ar' => 'تحديث تلقائي للحالة', 'ru' => 'Автоматическое обновление статуса', 'zh' => '状态自动刷新'],
];
$t = static fn(string $k): string => $dict[$k][$lang] ?? $dict[$k]['en'] ?? $k;

// Compute aggregated qualitative status internally (never expose panel names, counts, or percentages)
$panels = [];
try {
    $panels = ops_get_status_summary($pdo, 30);
} catch (Throwable $e) {
}

$upCount = 0;
$degCount = 0;
$downCount = 0;
$aggBars = [];

foreach ($panels as $p) {
    $st = (string) ($p['status'] ?? 'unknown');
    if ($st === 'up') {
        $upCount++;
    } elseif ($st === 'degraded') {
        $degCount++;
    } elseif ($st === 'down') {
        $downCount++;
    }
    foreach (($p['bars'] ?? []) as $idx => $b) {
        $bs = (string) ($b['state'] ?? 'empty');
        if (!isset($aggBars[$idx])) {
            $aggBars[$idx] = 'empty';
        }
        // Worst-case aggregation per day without exposing individual panels
        if ($bs === 'down') {
            $aggBars[$idx] = 'down';
        } elseif ($bs === 'degraded' && $aggBars[$idx] !== 'down') {
            $aggBars[$idx] = 'degraded';
        } elseif ($bs === 'up' && $aggBars[$idx] === 'empty') {
            $aggBars[$idx] = 'up';
        }
    }
}
if (empty($aggBars)) {
    $aggBars = array_fill(0, 30, 'empty');
}

$totalPanels = $upCount + $degCount + $downCount;
if ($totalPanels === 0) {
    $svcBand = 'unknown';
} elseif ($downCount === $totalPanels || ($upCount === 0 && $downCount > 0)) {
    $svcBand = 'down';
} elseif ($downCount > 0 || $degCount > 0) {
    $svcBand = 'fluct';
} else {
    $svcBand = 'good';
}

// Relative connectivity cross-check (no numbers ever shown to user)
$radarStatus = 'unknown';
if (is_file(__DIR__ . '/panels/OutageRadar.php')) {
    try {
        require_once __DIR__ . '/panels/OutageRadar.php';
        $r = radar_cross_reference($pdo, 'IR', $lang);
        $radarStatus = (string) ($r['status'] ?? 'unknown');
    } catch (Throwable $e) {
    }
}

$netBand = match ($radarStatus) {
    'normal'       => 'good',
    'degraded'     => 'fluct',
    'major_outage' => 'down',
    default        => 'unknown',
};

// If country internet is in major outage, reflect instability clearly in overall band
if ($svcBand === 'good' && $netBand === 'down') {
    $svcBand = 'fluct';
}

$bandColor = static fn(string $b): string => match ($b) {
    'good'  => '#22C55E',
    'fluct' => '#F59E0B',
    'down'  => '#F43F5E',
    default => '#64748B',
};

$svcText = match ($svcBand) {
    'good'  => $t('band_good'),
    'fluct' => $t('band_fluct'),
    'down'  => $t('band_down'),
    default => $t('band_unknown'),
};
$netText = match ($netBand) {
    'good'  => $t('net_good'),
    'fluct' => $t('net_fluct'),
    'down'  => $t('net_down'),
    default => $t('band_unknown'),
};
?><!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="refresh" content="120">
<meta name="robots" content="noindex,nofollow">
<title><?= htmlspecialchars($t('title'), ENT_QUOTES, 'UTF-8') ?></title>
<style>
@font-face{font-family:'VazirmatnLocal';src:url('/panel/fonts/Vazirmatn-Regular.woff2') format('woff2');font-weight:400;font-display:swap}
@font-face{font-family:'VazirmatnLocal';src:url('/panel/fonts/Vazirmatn-ExtraBold.woff2') format('woff2');font-weight:700 800;font-display:swap}
:root{--bg:#090A0D;--sf:#111318;--sf2:#171A21;--bd:rgba(255,255,255,.08);--ink:#F3F4F6;--mute:#8E95A5;--ok:#22C55E;--warn:#F59E0B;--no:#F43F5E;--ac:#E11D48}
@media(prefers-color-scheme:light){:root{--bg:#F7F8FA;--sf:#FFF;--sf2:#F1F3F6;--bd:rgba(15,23,42,.09);--ink:#0F172A;--mute:#64748B}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:'VazirmatnLocal',system-ui,-apple-system,sans-serif;line-height:1.65}
.wrap{max-width:680px;margin:0 auto;padding:32px 16px 48px}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:22px}
.langs{display:flex;gap:4px}
.langs a{padding:4px 9px;border-radius:999px;font-size:.74rem;font-weight:700;text-decoration:none;border:1px solid var(--bd);color:var(--mute);background:var(--sf)}
.langs a.active{background:var(--ac);border-color:var(--ac);color:#fff}
.card{background:var(--sf);border:1px solid var(--bd);border-radius:16px;padding:20px 22px;margin-bottom:14px}
.lbl{font-size:.78rem;color:var(--mute);margin-bottom:8px;font-weight:700}
.status-row{display:flex;align-items:center;gap:12px;font-size:1.02rem;font-weight:800}
.dot{display:inline-block;width:12px;height:12px;border-radius:50%;flex-shrink:0}
.bars{display:grid;grid-template-columns:repeat(30,1fr);gap:4px;height:26px;margin-top:10px}
.bar{border-radius:4px;background:var(--sf2)}
.bar.up{background:var(--ok)}.bar.degraded{background:var(--warn)}.bar.down{background:var(--no)}
.foot{text-align:center;font-size:.75rem;color:var(--mute);margin-top:24px}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1 style="margin:0;font-size:1.25rem;font-weight:800"><?= htmlspecialchars($t('title'), ENT_QUOTES, 'UTF-8') ?></h1>
    <div class="langs">
      <?php foreach (['fa','en','ar','ru','zh'] as $lc): ?>
        <a href="?lang=<?= $lc ?>" class="<?= $lang === $lc ? 'active' : '' ?>"><?= strtoupper($lc) ?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card">
    <div class="lbl"><?= htmlspecialchars($t('svc_heading'), ENT_QUOTES, 'UTF-8') ?></div>
    <div class="status-row">
      <span class="dot" style="background:<?= $bandColor($svcBand) ?>"></span>
      <span><?= htmlspecialchars($svcText, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
  </div>

  <div class="card">
    <div class="lbl"><?= htmlspecialchars($t('net_heading'), ENT_QUOTES, 'UTF-8') ?></div>
    <div class="status-row">
      <span class="dot" style="background:<?= $bandColor($netBand) ?>"></span>
      <span><?= htmlspecialchars($netText, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
  </div>

  <div class="card">
    <div class="lbl"><?= htmlspecialchars($t('hist_heading'), ENT_QUOTES, 'UTF-8') ?></div>
    <div class="bars" aria-label="30-day stability">
      <?php foreach ($aggBars as $st): ?>
        <span class="bar <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>"></span>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="foot"><?= htmlspecialchars($t('footer'), ENT_QUOTES, 'UTF-8') ?></div>
</div>
</body>
</html>
