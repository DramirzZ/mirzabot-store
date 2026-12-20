<?php
/**
 * User Subscription Portal (5 languages, Obsidian & Crimson adaptive dark/light)
 *
 * Rendered ONLY for browser requests (Accept: text/html) without ?format=base64|raw.
 * Zero external JS/CSS/font/QR CDNs so subscription links never leak to third parties.
 *
 * Expected variables from sub/index.php:
 * @var array  $nameloc
 * @var array  $DataUserOut
 * @var array  $links
 * @var int    $usedBytes
 * @var int    $totalBytes
 * @var int    $expireTs
 * @var string $token
 * @var array  $radarSnap
 * @var string $portalLang
 */
$portalLang = isset($portalLang) && in_array($portalLang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $portalLang : 'fa';
$isRtl = in_array($portalLang, ['fa', 'ar'], true);

$ptDict = [
    'title_prefix' => ['fa' => 'اشتراک', 'en' => 'Subscription', 'ar' => 'اشتراك', 'ru' => 'Подписка', 'zh' => '订阅'],
    'brand'        => ['fa' => 'پورتال اشتراک سرویس', 'en' => 'Subscription Portal', 'ar' => 'بوابة الاشتراك', 'ru' => 'Портал подписки', 'zh' => '订阅管理门户'],
    'radar_lbl'    => ['fa' => 'وضعیت شبکه کشور:', 'en' => 'Country Network:', 'ar' => 'حالة الشبكة:', 'ru' => 'Сеть (IR):', 'zh' => '国家网络状态：'],
    'active'       => ['fa' => 'فعال', 'en' => 'Active', 'ar' => 'نشط', 'ru' => 'Активен', 'zh' => '正常'],
    'expired'      => ['fa' => 'نیاز به بررسی / منقضی', 'en' => 'Expired / Check', 'ar' => 'منتهي / مراجعة', 'ru' => 'Истёк / Проверка', 'zh' => '已过期 / 待检查'],
    'used'         => ['fa' => 'مصرف‌شده', 'en' => 'Used', 'ar' => 'المستخدم', 'ru' => 'Использовано', 'zh' => '已用'],
    'volume'       => ['fa' => 'حجم مصرفی', 'en' => 'Traffic Usage', 'ar' => 'استهلاك البيانات', 'ru' => 'Трафик', 'zh' => '已用流量'],
    'unlimited'    => ['fa' => 'نامحدود', 'en' => 'Unlimited', 'ar' => 'غير محدود', 'ru' => 'Безлимит', 'zh' => '不限'],
    'remaining'    => ['fa' => 'زمان باقیمانده', 'en' => 'Time Remaining', 'ar' => 'الوقت المتبقي', 'ru' => 'Осталось', 'zh' => '剩余时间'],
    'expired_txt'  => ['fa' => 'منقضی شده', 'en' => 'Expired', 'ar' => 'منتهي الصلاحية', 'ru' => 'Истёк', 'zh' => '已过期'],
    'configs_cnt'  => ['fa' => 'تعداد کانفیگ', 'en' => 'Configs', 'ar' => 'الإعدادات', 'ru' => 'Конфиги', 'zh' => '节点数量'],
    'sub_url'      => ['fa' => 'لینک اشتراک (Subscription URL)', 'en' => 'Subscription URL', 'ar' => 'رابط الاشتراك', 'ru' => 'Ссылка подписки', 'zh' => '订阅链接 (Subscription URL)'],
    'copy_link'    => ['fa' => 'کپی لینک', 'en' => 'Copy Link', 'ar' => 'نسخ الرابط', 'ru' => 'Копировать', 'zh' => '复制链接'],
    'copied_link'  => ['fa' => 'لینک اشتراک کپی شد', 'en' => 'Subscription link copied', 'ar' => 'تم نسخ رابط الاشتراك', 'ru' => 'Ссылка скопирована', 'zh' => '订阅链接已复制'],
    'base64_btn'   => ['fa' => 'خروجی Base64', 'en' => 'Base64 Output', 'ar' => 'تنسيق Base64', 'ru' => 'Вывод Base64', 'zh' => 'Base64 输出'],
    'privacy_note' => ['fa' => 'برای حفظ حریم خصوصی، هیچ سرویس QR شخص‌ثالثی استفاده نشده است؛ لینک اشتراک را مستقیم با دکمه‌های زیر در اپلیکیشن خود وارد کنید.', 'en' => 'For privacy, no third-party QR services are used. Import directly into your client app below.', 'ar' => 'للحفاظ على الخصوصية، لا توجد خدمات QR خارجية. أضف الرابط مباشرة إلى تطبيقك أدناه.', 'ru' => 'Для приватности сторонние QR-сервисы не используются. Импортируйте подписку напрямую кнопками ниже.', 'zh' => '为保护隐私，本页不使用任何第三方二维码服务；请直接使用下方按钮一键导入客户端。'],
    'quick_add'    => ['fa' => 'افزودن سریع به اپلیکیشن', 'en' => 'Quick Import to App', 'ar' => 'إضافة سريعة للتطبيق', 'ru' => 'Быстрый импорт в клиент', 'zh' => '快速导入客户端'],
    'active_cfgs'  => ['fa' => 'کانفیگ‌های فعال', 'en' => 'Active Configs', 'ar' => 'الإعدادات النشطة', 'ru' => 'Активные конфиги', 'zh' => '可用节点配置'],
    'copy_all'     => ['fa' => 'کپی همه کانفیگ‌ها', 'en' => 'Copy All Configs', 'ar' => 'نسخ الكل', 'ru' => 'Копировать все', 'zh' => '复制全部配置'],
    'copied_all'   => ['fa' => 'تمام کانفیگ‌ها کپی شدند', 'en' => 'All configs copied', 'ar' => 'تم نسخ جميع الإعدادات', 'ru' => 'Все конфиги скопированы', 'zh' => '全部配置已复制'],
    'no_configs'   => ['fa' => 'کانفیگ فعالی برای نمایش وجود ندارد.', 'en' => 'No active configs available.', 'ar' => 'لا توجد إعدادات نشطة حالياً.', 'ru' => 'Нет активных конфигов.', 'zh' => '暂无可用配置。'],
    'footer'       => ['fa' => 'با باز کردن این لینک در کلاینت‌های Xray / v2rayNG / Hiddify / Sing-box، خروجی استاندارد اشتراک ارسال می‌شود.', 'en' => 'Opening this URL inside Xray / v2rayNG / Hiddify / Sing-box automatically returns the standard subscription payload.', 'ar' => 'فتح هذا الرابط في Xray / v2rayNG / Hiddify / Sing-box يعيد بيانات الاشتراك القياسية تلقائياً.', 'ru' => 'При открытии ссылки в Xray / v2rayNG / Hiddify / Sing-box автоматически отдаётся стандартная подписка.', 'zh' => '在 Xray / v2rayNG / Hiddify / Sing-box 中打开此链接将自动返回标准订阅内容。'],
    'official_badge'=> ['fa' => 'کانال و پشتیبانی رسمی تأییدشده (ضدفیشینگ)', 'en' => 'Verified Official Channel & Support (Anti-Phishing)', 'ar' => 'القناة والدعم الرسمي المعتمد (مضاد للتصيد)', 'ru' => 'Проверенный официальный канал и поддержка', 'zh' => '官方认证频道与客服（防钓鱼验证）'],
    'official_warn' => ['fa' => 'فقط از کانال و پشتیبانی رسمی بالا خرید و ارتباط برقرار کنید.', 'en' => 'Only trust messages and renewals from the verified handles above.', 'ar' => 'تواصل واشترِ فقط عبر الحسابات الرسمية الموثقة أعلاه.', 'ru' => 'Доверяйте только официальным контактам выше.', 'zh' => '请仅认准上方官方认证渠道，谨防仿冒诈骗。'],
    'self_reset'    => ['fa' => 'ریست لینک اشتراک / قطع دستگاه‌های قبلی', 'en' => 'Reset Subscription Link / Revoke Old Devices', 'ar' => 'إعادة تعيين رابط الاشتراك وفصل الأجهزة القديمة', 'ru' => 'Сбросить ссылку подписки и старые устройства', 'zh' => '重置订阅链接 / 断开旧设备'],
    'reset_ok'      => ['fa' => 'لینک اشتراک با موفقیت ریست شد. لطفاً کانفیگ جدید را در اپلیکیشن خود به‌روزرسانی کنید.', 'en' => 'Subscription link rotated successfully. Please refresh your client app.', 'ar' => 'تم تجديد رابط الاشتراك بنجاح. يرجى تحديث التطبيق.', 'ru' => 'Ссылка подписки успешно сброшена. Обновите подписку в клиенте.', 'zh' => '订阅链接已成功重置，请在客户端刷新订阅。'],
    'reset_cool'    => ['fa' => 'محدودیت زمانی فعال است. لطفاً پس از این تعداد دقیقه دوباره تلاش کنید:', 'en' => 'Cooldown active. Please wait minutes before resetting again:', 'ar' => 'الانتظار المؤقت نشط. يرجى الانتظار (دقيقة):', 'ru' => 'Ограничение частоты активно. Подождите (минут):', 'zh' => '冷却时间生效中，请稍候（分钟）：'],
];
$pt = static fn(string $k): string => $ptDict[$k][$portalLang] ?? $ptDict[$k]['en'] ?? $k;

$username = htmlspecialchars((string) ($nameloc['username'] ?? 'User'), ENT_QUOTES, 'UTF-8');
$statusRaw = strtolower((string) ($DataUserOut['status'] ?? $nameloc['Status'] ?? 'active'));
$isActive = in_array($statusRaw, ['active', 'true', '1', 'on_hold'], true);
$statusLabel = $isActive ? $pt('active') : $pt('expired');
$statusColor = $isActive ? '#22C55E' : '#FB375F';

$usedGB = $usedBytes / (1024 * 1024 * 1024);
$totalGB = $totalBytes > 0 ? ($totalBytes / (1024 * 1024 * 1024)) : 0;
$pct = $totalBytes > 0 ? min(100, round(($usedBytes / $totalBytes) * 100, 1)) : 0;
$circumference = 2 * M_PI * 52;
$dashOffset = round($circumference * (1 - ($pct / 100)), 2);

$remainingText = $pt('unlimited');
if ($expireTs > 0) {
    $diffSec = $expireTs - time();
    if ($diffSec <= 0) {
        $remainingText = $pt('expired_txt');
    } else {
        $days = intdiv($diffSec, 86400);
        $hours = intdiv($diffSec % 86400, 3600);
        $remainingText = match ($portalLang) {
            'fa' => $days > 0 ? "{$days} روز و {$hours} ساعت" : "{$hours} ساعت",
            'ar' => $days > 0 ? "{$days} يوم و {$hours} ساعة" : "{$hours} ساعة",
            'ru' => $days > 0 ? "{$days} дн. {$hours} ч." : "{$hours} ч.",
            'zh' => $days > 0 ? "{$days} 天 {$hours} 小时" : "{$hours} 小时",
            default => $days > 0 ? "{$days}d {$hours}h" : "{$hours}h",
        };
    }
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
$scheme = $isHttps ? 'https' : 'http';
$configuredHost = isset($domainhosts) ? trim(preg_replace('#^https?://#i', '', (string) $domainhosts), " /\t\r\n") : '';
$rawHost = $configuredHost !== '' ? $configuredHost : (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $rawHost) ?: 'localhost';
if ($configuredHost !== '') {
    $scheme = 'https';
}
$subUrl = $scheme . '://' . $host . '/sub/' . rawurlencode($token);
$subUrlRaw = $subUrl . '?format=base64';
$encSubUrl = rawurlencode($subUrl);

$radarStatus = (string) ($radarSnap['status'] ?? 'unknown');
$radarLabel = (string) ($radarSnap['label'] ?? $radarSnap['label_fa'] ?? '');
$radarColor = match ($radarStatus) {
    'normal' => '#22C55E',
    'degraded' => '#F59E0B',
    'major_outage' => '#FB375F',
    default => '#3B82F6',
};
$allLinksText = implode("\n", $links);
?><!DOCTYPE html>
<html lang="<?= htmlspecialchars($portalLang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= htmlspecialchars($pt('title_prefix'), ENT_QUOTES, 'UTF-8') ?> <?= $username ?></title>
<style>
@font-face{font-family:'VazirmatnLocal';src:url('../panel/fonts/Vazirmatn-Regular.woff2') format('woff2');font-weight:400;font-display:swap}
@font-face{font-family:'VazirmatnLocal';src:url('../panel/fonts/Vazirmatn-Medium.woff2') format('woff2');font-weight:500 600;font-display:swap}
@font-face{font-family:'VazirmatnLocal';src:url('../panel/fonts/Vazirmatn-ExtraBold.woff2') format('woff2');font-weight:700 800;font-display:swap}

:root{
  --bg:#060609;--surface:#0E0F14;--surface-2:#161822;--ink:#F8FAFC;--muted:#8B8E9F;
  --hairline:rgba(255,255,255,.09);--ac:#E11D48;--ok:#22C55E;--no:#FB375F;
  --ease:cubic-bezier(0.22,1,0.36,1);
}
@media (prefers-color-scheme:light){
  :root{
    --bg:#F4F2EE;--surface:#FFFFFF;--surface-2:#ECE8E1;--ink:#141418;--muted:#5C5C68;
    --hairline:rgba(20,20,24,.11);
  }
}
*{box-sizing:border-box}
body{
  margin:0;background:var(--bg);color:var(--ink);
  font-family:'VazirmatnLocal',system-ui,-apple-system,Tahoma,sans-serif;
  line-height:1.6;-webkit-font-smoothing:antialiased;
}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-variant-numeric:tabular-nums}
.shell{max-width:760px;margin:0 auto;padding:24px 16px 48px}
@keyframes rise{from{opacity:0;transform:translateY(14px) scale(.99)}to{opacity:1;transform:none}}
@keyframes pulse{0%{box-shadow:0 0 0 0 color-mix(in srgb,var(--dot) 55%,transparent)}70%{box-shadow:0 0 0 9px transparent}100%{box-shadow:0 0 0 0 transparent}}
@keyframes ringDraw{from{stroke-dashoffset:<?= round($circumference, 2) ?>}to{stroke-dashoffset:<?= $dashOffset ?>}}

.topbar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:18px;animation:rise 420ms var(--ease) both}
.brand{font-weight:800;font-size:1.05rem;letter-spacing:-.01em}
.top-tools{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.radar-pill{
  display:inline-flex;align-items:center;gap:8px;padding:5px 12px;border-radius:999px;
  border:1px solid var(--hairline);background:var(--surface);font-size:.76rem;font-weight:600;
}
.lang-pills{display:inline-flex;gap:4px}
.lang-pills a{
  font-size:.72rem;font-weight:700;padding:4px 8px;border-radius:999px;text-decoration:none;
  border:1px solid var(--hairline);color:var(--muted);background:var(--surface);
}
.lang-pills a.active{border-color:var(--ac);color:#fff;background:var(--ac)}
.dot{width:8px;height:8px;border-radius:999px;background:var(--dot);animation:pulse 2.2s infinite ease-out}

.card{
  background:var(--surface);border:1px solid var(--hairline);border-radius:16px;
  padding:20px;margin-bottom:14px;animation:rise 480ms var(--ease) both;
}
.hero{display:grid;grid-template-columns:136px 1fr;gap:20px;align-items:center}
@media(max-width:520px){.hero{grid-template-columns:1fr;text-align:center;justify-items:center}}

.ring-wrap{position:relative;width:128px;height:128px}
.ring-svg{width:128px;height:128px;transform:rotate(-90deg)}
.ring-track{fill:none;stroke:var(--hairline);stroke-width:10}
.ring-fill{
  fill:none;stroke:<?= $statusColor ?>;stroke-width:10;stroke-linecap:round;
  stroke-dasharray:<?= round($circumference, 2) ?>;
  stroke-dashoffset:<?= $dashOffset ?>;
  animation:ringDraw 900ms var(--ease) both;
}
.ring-label{
  position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;
}
.ring-pct{font-size:1.35rem;font-weight:800}
.ring-sub{font-size:.7rem;color:var(--muted)}

.user-title{margin:0 0 6px;font-size:1.25rem;font-weight:800;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.badge{font-size:.72rem;font-weight:700;padding:2px 9px;border-radius:999px;border:1px solid <?= $statusColor ?>;color:<?= $statusColor ?>}
.meta-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-top:12px}
.meta-box{background:var(--bg);border:1px solid var(--hairline);border-radius:10px;padding:10px 12px}
.meta-k{font-size:.72rem;color:var(--muted)}
.meta-v{font-size:.94rem;font-weight:700;margin-top:2px}

h2{margin:0 0 10px;font-size:.96rem;font-weight:700}
.sub-row{display:flex;gap:8px;flex-wrap:wrap;align-items:stretch}
.sub-input{
  flex:1;min-width:220px;padding:10px 12px;border-radius:10px;border:1px solid var(--hairline);
  background:var(--bg);color:var(--ink);font-size:.82rem;direction:ltr;text-align:left;
}
.btn{
  cursor:pointer;border:1px solid var(--hairline);background:var(--surface-2);color:var(--ink);
  font-family:inherit;font-size:.84rem;font-weight:700;padding:9px 14px;border-radius:10px;
  text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;
  transition:transform 140ms var(--ease),border-color 180ms ease,background 180ms ease;
}
.btn:hover{transform:translateY(-1px);border-color:var(--ac)}
.btn:active{transform:translateY(1px) scale(.985)}
.btn-primary{background:linear-gradient(135deg,#FF2A5B 0%,#BE123C 100%);color:#fff;border-color:transparent}

.apps{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.config-box{
  background:var(--bg);border:1px solid var(--hairline);border-radius:10px;padding:10px 12px;
  font-size:.76rem;max-height:160px;overflow:auto;direction:ltr;text-align:left;word-break:break-all;white-space:pre-wrap;
}
.toast{
  position:fixed;bottom:18px;left:50%;transform:translateX(-50%) translateY(24px);opacity:0;
  background:var(--ac);color:#fff;padding:8px 16px;border-radius:999px;font-size:.82rem;font-weight:700;
  pointer-events:none;transition:all 220ms var(--ease);
}
.toast.show{opacity:1;transform:translateX(-50%) translateY(0)}
.foot{text-align:center;color:var(--muted);font-size:.75rem;margin-top:16px}
@media(prefers-reduced-motion:reduce){
  .topbar,.card,.dot,.ring-fill{animation:none!important}
  .btn,.toast{transition:none!important}
}
</style>
</head>
<body>
<main class="shell">
  <header class="topbar">
    <div class="brand"><?= htmlspecialchars($pt('brand'), ENT_QUOTES, 'UTF-8') ?></div>
    <div class="top-tools">
      <div class="radar-pill" style="--dot:<?= htmlspecialchars($radarColor, ENT_QUOTES, 'UTF-8') ?>">
        <span class="dot"></span>
        <span><?= htmlspecialchars($pt('radar_lbl'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($radarLabel, ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="lang-pills">
        <?php foreach (['fa' => 'FA', 'en' => 'EN', 'ar' => 'AR', 'ru' => 'RU', 'zh' => '中文'] as $lc => $ll): ?>
          <a href="?lang=<?= $lc ?>" class="<?= $portalLang === $lc ? 'active' : '' ?>"><?= $ll ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </header>

  <section class="card hero" style="animation-delay:40ms">
    <div class="ring-wrap">
      <svg viewBox="0 0 120 120" class="ring-svg" aria-hidden="true">
        <circle cx="60" cy="60" r="52" class="ring-track"/>
        <circle cx="60" cy="60" r="52" class="ring-fill"/>
      </svg>
      <div class="ring-label">
        <span class="ring-pct mono"><?= $totalGB > 0 ? $pct . '%' : '∞' ?></span>
        <span class="ring-sub"><?= htmlspecialchars($pt('used'), ENT_QUOTES, 'UTF-8') ?></span>
      </div>
    </div>
    <div style="width:100%">
      <h1 class="user-title">
        <span class="mono"><?= $username ?></span>
        <span class="badge"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
      </h1>
      <div class="meta-grid">
        <div class="meta-box">
          <div class="meta-k"><?= htmlspecialchars($pt('volume'), ENT_QUOTES, 'UTF-8') ?></div>
          <div class="meta-v mono"><?= number_format($usedGB, 2) ?><?= $totalGB > 0 ? ' / ' . number_format($totalGB, 2) . ' GB' : ' GB (' . htmlspecialchars($pt('unlimited'), ENT_QUOTES, 'UTF-8') . ')' ?></div>
        </div>
        <div class="meta-box">
          <div class="meta-k"><?= htmlspecialchars($pt('remaining'), ENT_QUOTES, 'UTF-8') ?></div>
          <div class="meta-v"><?= htmlspecialchars($remainingText, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="meta-box">
          <div class="meta-k"><?= htmlspecialchars($pt('configs_cnt'), ENT_QUOTES, 'UTF-8') ?></div>
          <div class="meta-v mono"><?= count($links) ?></div>
        </div>
      </div>
    </div>
  </section>

  <section class="card" style="animation-delay:95ms">
    <h2><?= htmlspecialchars($pt('sub_url'), ENT_QUOTES, 'UTF-8') ?></h2>
    <div class="sub-row">
      <input type="text" class="sub-input mono" id="subUrl" value="<?= htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8') ?>" readonly>
      <button type="button" class="btn btn-primary" onclick="copyText('subUrl', <?= htmlspecialchars(json_encode($pt('copied_link'), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)"><?= htmlspecialchars($pt('copy_link'), ENT_QUOTES, 'UTF-8') ?></button>
      <a href="<?= htmlspecialchars($subUrlRaw, ENT_QUOTES, 'UTF-8') ?>" class="btn"><?= htmlspecialchars($pt('base64_btn'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
    <p style="margin:10px 0 0;font-size:.76rem;color:var(--muted)">
      <?= htmlspecialchars($pt('privacy_note'), ENT_QUOTES, 'UTF-8') ?>
    </p>
    <?php if (!empty($resetSig)): ?>
      <div style="margin-top:12px;padding-top:12px;border-top:1px solid var(--hairline);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
        <?php if (is_array($resetNotice ?? null)): ?>
          <div style="font-size:.8rem;color:<?= !empty($resetNotice['ok']) ? 'var(--ok)' : 'var(--no)' ?>">
            <?php if (!empty($resetNotice['ok'])): ?>
              <?= htmlspecialchars($pt('reset_ok'), ENT_QUOTES, 'UTF-8') ?>
            <?php elseif (($resetNotice['error'] ?? '') === 'cooldown'): ?>
              <?= htmlspecialchars($pt('reset_cool'), ENT_QUOTES, 'UTF-8') ?> <strong class="mono"><?= (int) ($resetNotice['wait_minutes'] ?? 1) ?></strong>
            <?php else: ?>
              <?= htmlspecialchars((string) ($resetNotice['error'] ?? 'Error'), ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <span></span>
        <?php endif; ?>
        <form method="POST" style="margin:0">
          <input type="hidden" name="action" value="self_reset">
          <input type="hidden" name="sig" value="<?= htmlspecialchars((string) $resetSig, ENT_QUOTES, 'UTF-8') ?>">
          <button type="submit" class="btn" style="font-size:.78rem"><?= htmlspecialchars($pt('self_reset'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>
      </div>
    <?php endif; ?>
  </section>

  <?php if (!empty($officialInfo['channel_url']) || !empty($officialInfo['support_url'])): ?>
  <section class="card" style="animation-delay:120ms;border-color:rgba(34,197,94,.28)">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
      <div>
        <div style="font-size:.84rem;font-weight:700;color:var(--ok)">✓ <?= htmlspecialchars($pt('official_badge'), ENT_QUOTES, 'UTF-8') ?></div>
        <div style="font-size:.75rem;color:var(--muted);margin-top:2px"><?= htmlspecialchars($pt('official_warn'), ENT_QUOTES, 'UTF-8') ?></div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <?php if (!empty($officialInfo['channel_url'])): ?>
          <a href="<?= htmlspecialchars($officialInfo['channel_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="btn"><?= htmlspecialchars($officialInfo['channel_label'], ENT_QUOTES, 'UTF-8') ?></a>
        <?php endif; ?>
        <?php if (!empty($officialInfo['support_url'])): ?>
          <a href="<?= htmlspecialchars($officialInfo['support_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary"><?= htmlspecialchars($officialInfo['support_label'], ENT_QUOTES, 'UTF-8') ?></a>
        <?php endif; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <section class="card" style="animation-delay:145ms">
    <h2><?= htmlspecialchars($pt('quick_add'), ENT_QUOTES, 'UTF-8') ?></h2>
    <div class="apps">
      <a class="btn btn-primary" href="v2rayng://install-sub?url=<?= $encSubUrl ?>&amp;name=<?= rawurlencode($nameloc['username'] ?? 'sub') ?>">v2rayNG</a>
      <a class="btn" href="hiddify://import/<?= $encSubUrl ?>#<?= rawurlencode($nameloc['username'] ?? 'sub') ?>">Hiddify</a>
      <a class="btn" href="streisand://import/<?= $encSubUrl ?>">Streisand</a>
      <a class="btn" href="shadowrocket://add/sub://<?= rtrim(strtr(base64_encode($subUrl), '+/', '-_'), '=') ?>">Shadowrocket</a>
      <a class="btn" href="sn://subscription?url=<?= $encSubUrl ?>&amp;name=<?= rawurlencode($nameloc['username'] ?? 'sub') ?>">NekoBox</a>
      <a class="btn" href="clash://install-config?url=<?= $encSubUrl ?>">Clash</a>
    </div>
  </section>

  <section class="card" style="animation-delay:190ms">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap">
      <h2 style="margin:0"><?= htmlspecialchars($pt('active_cfgs'), ENT_QUOTES, 'UTF-8') ?></h2>
      <button type="button" class="btn" onclick="copyText('allConfigs', <?= htmlspecialchars(json_encode($pt('copied_all'), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)"><?= htmlspecialchars($pt('copy_all'), ENT_QUOTES, 'UTF-8') ?></button>
    </div>
    <div class="config-box mono" id="allConfigs"><?= htmlspecialchars($allLinksText !== '' ? $allLinksText : $pt('no_configs'), ENT_QUOTES, 'UTF-8') ?></div>
  </section>

  <div class="foot"><?= htmlspecialchars($pt('footer'), ENT_QUOTES, 'UTF-8') ?></div>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script>
function showToast(msg){
  var t=document.getElementById('toast');
  t.textContent=msg;t.classList.add('show');
  setTimeout(function(){t.classList.remove('show');},1900);
}
function copyText(id,msg){
  var el=document.getElementById(id);
  var txt=(el.value!==undefined?el.value:el.textContent)||'';
  if(navigator.clipboard&&navigator.clipboard.writeText){
    navigator.clipboard.writeText(txt).then(function(){showToast(msg);},function(){fallbackCopy(txt,msg);});
  }else{fallbackCopy(txt,msg);}
}
function fallbackCopy(txt,msg){
  var ta=document.createElement('textarea');ta.value=txt;ta.style.position='fixed';ta.style.opacity='0';
  document.body.appendChild(ta);ta.select();try{document.execCommand('copy');showToast(msg);}catch(e){}
  document.body.removeChild(ta);
}
</script>
</body>
</html>
