<?php
/**
 * Public 5-Language Live Service Status Page (Zero External CDNs)
 * Displays 30-day uptime bars per active VPN panel + Country Outage Radar.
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
    'title'       => ['fa' => 'وضعیت زنده سرویس‌ها', 'en' => 'Live Service Status', 'ar' => 'حالة الخدمات المباشرة', 'ru' => 'Статус сервисов', 'zh' => '服务实时状态'],
    'all_ok'      => ['fa' => 'تمام سرورها در وضعیت پایدار هستند', 'en' => 'All Systems Operational', 'ar' => 'جميع الخوادم تعمل بشكل طبيعي', 'ru' => 'Все системы работают штатно', 'zh' => '所有系统运行正常'],
    'degraded'    => ['fa' => 'اختلال جزئی در برخی سرورها', 'en' => 'Partial System Degradation', 'ar' => 'تراجع جزئي في بعض الخوادم', 'ru' => 'Частичная деградация серверов', 'zh' => '部分节点存在波动'],
    'radar'       => ['fa' => 'رادار وضعیت اینترنت کشور', 'en' => 'Country Internet Radar', 'ar' => 'رادار شبكة الإنترنت', 'ru' => 'Радар интернета (IR)', 'zh' => '国家网络雷达'],
    'uptime_30d'  => ['fa' => 'آپتایم ۳۰ روزه', 'en' => '30-Day Uptime', 'ar' => 'التوفر (30 يوماً)', 'ru' => 'Аптайм 30 дн.', 'zh' => '30 天可用率'],
    'latency'     => ['fa' => 'پینگ میانگین', 'en' => 'Avg Latency', 'ar' => 'متوسط الاستجابة', 'ru' => 'Средний пинг', 'zh' => '平均延迟'],
    'up'          => ['fa' => 'آنلاین', 'en' => 'Operational', 'ar' => 'متصل', 'ru' => 'Онлайн', 'zh' => '正常'],
    'deg'         => ['fa' => 'کندی / ناپایدار', 'en' => 'Degraded', 'ar' => 'بطيء', 'ru' => 'Задержка', 'zh' => '波动'],
    'down'        => ['fa' => 'قطعی', 'en' => 'Outage', 'ar' => 'متوقف', 'ru' => 'Сбой', 'zh' => '中断'],
    'unknown'     => ['fa' => 'در انتظار پایش', 'en' => 'Pending Probe', 'ar' => 'قيد الفحص', 'ru' => 'Ожидание', 'zh' => '待检测'],
    'footer'      => ['fa' => 'به‌روزرسانی خودکار هر ۵ دقیقه · پایش End-to-End واقعی سرورها', 'en' => 'Auto-updated every 5 minutes · Real end-to-end health checks', 'ar' => 'تحديث تلقائي كل 5 دقائق', 'ru' => 'Автообновление каждые 5 минут', 'zh' => '每 5 分钟自动更新 · 真实端到端探测'],
];
$t = static fn(string $k): string => $dict[$k][$lang] ?? $dict[$k]['en'] ?? $k;

$panels = [];
try {
    $panels = ops_get_status_summary($pdo, 30);
} catch (Throwable $e) {
}

$radar = ['status' => 'unknown', 'label' => '', 'score' => null];
if (is_file(__DIR__ . '/panels/OutageRadar.php')) {
    try {
        require_once __DIR__ . '/panels/OutageRadar.php';
        $radar = radar_cross_reference($pdo, 'IR', $lang);
    } catch (Throwable $e) {
    }
}

$anyIssue = false;
foreach ($panels as $p) {
    if ($p['status'] === 'down' || $p['status'] === 'degraded') {
        $anyIssue = true;
        break;
    }
}
$radarColor = match ($radar['status'] ?? 'unknown') {
    'normal' => '#22C55E',
    'degraded' => '#F59E0B',
    'major_outage' => '#F43F5E',
    default => '#38BDF8',
};
?><!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="refresh" content="120">
<title><?= htmlspecialchars($t('title'), ENT_QUOTES, 'UTF-8') ?></title>
<style>
@font-face{font-family:'VazirmatnLocal';src:url('panel/fonts/Vazirmatn-Regular.woff2') format('woff2');font-weight:400;font-display:swap}
@font-face{font-family:'VazirmatnLocal';src:url('panel/fonts/Vazirmatn-ExtraBold.woff2') format('woff2');font-weight:700 800;font-display:swap}
:root{--bg:#090A0D;--sf:#111318;--sf2:#171A21;--bd:rgba(255,255,255,.08);--ink:#F3F4F6;--mute:#8E95A5;--ok:#22C55E;--warn:#F59E0B;--no:#F43F5E;--ac:#E11D48}
@media(prefers-color-scheme:light){:root{--bg:#F7F8FA;--sf:#FFF;--sf2:#F1F3F6;--bd:rgba(15,23,42,.09);--ink:#0F172A;--mute:#64748B}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:'VazirmatnLocal',system-ui,-apple-system,sans-serif;line-height:1.6}
.wrap{max-width:780px;margin:0 auto;padding:28px 16px 48px}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
.langs{display:flex;gap:4px}
.langs a{padding:4px 9px;border-radius:999px;font-size:.74rem;font-weight:700;text-decoration:none;border:1px solid var(--bd);color:var(--mute);background:var(--sf)}
.langs a.active{background:var(--ac);border-color:var(--ac);color:#fff}
.banner{padding:18px 20px;border-radius:14px;background:var(--sf);border:1px solid var(--bd);display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:16px}
.dot{display:inline-block;width:10px;height:10px;border-radius:50%;flex-shrink:0}
.card{background:var(--sf);border:1px solid var(--bd);border-radius:14px;padding:18px 20px;margin-bottom:12px}
.phead{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px}
.bars{display:grid;grid-template-columns:repeat(30,1fr);gap:3px;height:28px}
.bar{border-radius:3px;background:var(--sf2)}
.bar.up{background:var(--ok)}.bar.degraded{background:var(--warn)}.bar.down{background:var(--no)}
.mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-variant-numeric:tabular-nums}
.badge{padding:3px 9px;border-radius:6px;font-size:.74rem;font-weight:700;background:var(--sf2)}
.b-up{color:var(--ok)}.b-degraded{color:var(--warn)}.b-down{color:var(--no)}
.foot{text-align:center;font-size:.76rem;color:var(--mute);margin-top:22px}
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

  <div class="banner">
    <div style="display:flex;align-items:center;gap:10px;font-weight:800;font-size:1rem">
      <span class="dot" style="background:<?= $anyIssue ? 'var(--warn)' : 'var(--ok)' ?>"></span>
      <span><?= htmlspecialchars($anyIssue ? $t('degraded') : $t('all_ok'), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <div style="display:flex;align-items:center;gap:8px;font-size:.8rem;color:var(--mute)">
      <span class="dot" style="background:<?= htmlspecialchars($radarColor, ENT_QUOTES, 'UTF-8') ?>"></span>
      <span><?= htmlspecialchars($t('radar'), ENT_QUOTES, 'UTF-8') ?>: <strong style="color:var(--ink)"><?= htmlspecialchars((string) ($radar['label'] ?: 'LIVE'), ENT_QUOTES, 'UTF-8') ?></strong></span>
      <?php if ($radar['score'] !== null): ?><span class="mono">(<?= (int) $radar['score'] ?>/100)</span><?php endif; ?>
    </div>
  </div>

  <?php foreach ($panels as $p):
    $stKey = match ($p['status']) { 'up' => 'up', 'degraded' => 'deg', 'down' => 'down', default => 'unknown' };
  ?>
    <div class="card">
      <div class="phead">
        <div>
          <strong style="font-size:.96rem"><?= htmlspecialchars($p['panel_name'], ENT_QUOTES, 'UTF-8') ?></strong>
          <span class="badge mono" style="margin-inline-start:6px"><?= htmlspecialchars($p['type'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div style="display:flex;align-items:center;gap:10px;font-size:.78rem">
          <span style="color:var(--mute)"><?= htmlspecialchars($t('latency'), ENT_QUOTES, 'UTF-8') ?>: <strong class="mono"><?= (int) $p['avg_ms'] ?>ms</strong></span>
          <span style="color:var(--mute)"><?= htmlspecialchars($t('uptime_30d'), ENT_QUOTES, 'UTF-8') ?>: <strong class="mono"><?= number_format((float) $p['uptime_pct'], 2) ?>%</strong></span>
          <span class="badge b-<?= htmlspecialchars($p['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($t($stKey), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>
      <div class="bars" aria-label="30-day uptime history">
        <?php foreach ($p['bars'] as $b): ?>
          <span class="bar <?= htmlspecialchars($b['state'], ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($b['day'] . ': ' . $b['state'], ENT_QUOTES, 'UTF-8') ?>"></span>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>

  <div class="foot"><?= htmlspecialchars($t('footer'), ENT_QUOTES, 'UTF-8') ?></div>
</div>
</body>
</html>
