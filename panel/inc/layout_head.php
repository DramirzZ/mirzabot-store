<?php
require_once __DIR__ . '/icons.php';
$pageLede = $pageLede ?? '';
$activeNav = $activeNav ?? '';
$showPageHead = $showPageHead ?? true;
$currentUser = $_SESSION['admin_user'] ?? $textbotlang['panel']['layoutDefaultAdminName'];
$initials = mb_strtoupper(mb_substr($currentUser, 0, 1, 'UTF-8'), 'UTF-8');
$isRtl = in_array($panelLang, ['fa', 'ar'], true);
$railRadar = ['status' => 'unknown', 'label' => '', 'score' => null, 'is_disrupted' => false];
if (isset($pdo) && $pdo instanceof PDO && is_file(__DIR__ . '/../../panels/OutageRadar.php')) {
  try {
    require_once __DIR__ . '/../../panels/OutageRadar.php';
    $railRadar = radar_cross_reference($pdo, 'IR', $panelLang);
  } catch (Throwable $e) {
  }
}
$railDot = match ($railRadar['status'] ?? 'unknown') {
  'normal' => '#22C55E',
  'degraded' => '#F59E0B',
  'major_outage' => '#FB375F',
  default => '#3B82F6',
};
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>" data-lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#070709" id="mtc">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <title><?= $textbotlang['panel']['layoutBrandName'] ?></title>
  <link rel="stylesheet" href="css/<?= $isRtl ? 'style' : 'style-ltr' ?>.css?v=<?= filemtime(__DIR__ . '/../css/' . ($isRtl ? 'style' : 'style-ltr') . '.css') ?>">
  <link rel="stylesheet" href="css/modern.css?v=<?= filemtime(__DIR__ . '/../css/modern.css') ?>">
  <link rel="stylesheet" href="css/crimson.css?v=<?= filemtime(__DIR__ . '/../css/crimson.css') ?>">
  <script>
    (function () {
      var t = localStorage.getItem('panel-theme') || 'crimson';
      var bg = {
        crimson: '#070709', navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C',
        sunset: '#1A0D0D', slate: '#080808', light: '#F1F5F9',
        linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF'
      };

      var root = document.documentElement;
      root.style.backgroundColor = bg[t] || '#070709';
      root.setAttribute('data-theme', t);

      root.style.colorScheme = (t === 'light' || t === 'linen' || t === 'mint' || t === 'lavender') ? 'light' : 'dark';
      var mtc = document.getElementById('mtc');
      if (mtc && bg[t]) mtc.content = bg[t];
      if (localStorage.getItem('panel-sb-collapsed') === '1' && window.innerWidth > 768)
        root.classList.add('sb-pre-collapsed');
    }());
  </script>
  <script>
    window.PANEL_I18N = <?= json_encode(
      array_filter(
        $textbotlang['panel'] ?? [],
        fn($k) => preg_match('/^js[A-Z]/', $k) === 1,
        ARRAY_FILTER_USE_KEY
      ),
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?>;
    window.t = function (key, vars) {
      var s = (window.PANEL_I18N && window.PANEL_I18N[key]) || key;
      if (vars) {
        for (var k in vars) {
          if (Object.prototype.hasOwnProperty.call(vars, k)) {
            s = s.replace('{' + k + '}', vars[k]);
          }
        }
      }
      return s;
    };
  </script>
</head>

<body>

  <div id="load-bar"></div>
  <div id="toast-area"></div>

  <div class="cmd-veil" id="cmdVeil" onclick="if(event.target===this)closeCmdPalette()">
    <div class="cmd-box">
      <div class="cmd-input-wrap">
        <span style="color:var(--ac);font-weight:800">⌘</span>
        <input type="text" id="cmdInput" placeholder="<?= $panelLang === 'fa' ? 'جستجوی بخش‌ها (پنل‌ها، فروشگاه، درگاه، بکاپ، کاربران...)' : 'Jump to page (panels, shop, gateways, backup, users...)' ?>" autocomplete="off">
        <kbd style="font-size:.66rem;color:var(--dim);border:1px solid var(--bd);padding:2px 6px;border-radius:5px">ESC</kbd>
      </div>
      <div class="cmd-list" id="cmdList"></div>
    </div>
  </div>

  <div class="confirm-veil" id="confirm-veil">
    <div class="confirm-box">
      <div class="confirm-icon"><?= icon('block', 26) ?></div>
      <h4 id="confirm-title"><?= $textbotlang['panel']['layoutNavDashboard'] ?></h4>
      <p id="confirm-msg"><?= $textbotlang['panel']['layoutNavUsers'] ?></p>
      <div class="confirm-btns">
        <button class="btn btn-no" id="confirm-ok"><?= $textbotlang['panel']['layoutNavOrders'] ?></button>
        <button class="btn btn-ghost"
          onclick="closeConfirm()"><?= $textbotlang['panel']['layoutNavServices'] ?></button>
      </div>
    </div>
  </div>

  <div class="app">
    <div class="sidebar-backdrop" id="backdrop" onclick="closeSidebar()"></div>

    <aside class="sidebar" id="sidebar">
      <div class="sidebar-brand">
        <div class="brand-mark">S</div>
        <div class="brand-name"><?= $textbotlang['panel']['layoutNavProducts'] ?><span>
            <?= $textbotlang['panel']['layoutNavPayments'] ?></span></div>
      </div>
      <nav class="sidebar-nav">
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutNavKeyboard'] ?></div>
          <a href="index.php" class="nav-item <?= $activeNav === 'dashboard' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleDashboard'] ?>">
            <span class="nav-icon"><?= icon('dashboard') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutNavSettings'] ?></span>
          </a>
        </div>
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutNavLogout'] ?></div>
          <a href="users.php" class="nav-item <?= $activeNav === 'users' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleUsers'] ?>">
            <span class="nav-icon"><?= icon('users') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionMain'] ?></span>
          </a>
          <a href="invoice.php" class="nav-item <?= $activeNav === 'invoice' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleInvoice'] ?>">
            <span class="nav-icon"><?= icon('invoice') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionManagement'] ?></span>
          </a>
          <a href="service.php" class="nav-item <?= $activeNav === 'service' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleService'] ?>">
            <span class="nav-icon"><?= icon('server') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionFinancial'] ?></span>
          </a>
          <a href="panels.php" class="nav-item <?= $activeNav === 'panels' ? 'active' : '' ?>"
            title="<?= $panelLang === 'fa' ? 'پنل‌ها و وضعیت اتصال' : 'Panels & Status' ?>">
            <span class="nav-icon"><?= icon('server') ?></span><span
              class="nav-label"><?= $panelLang === 'fa' ? 'پنل‌ها و اتصال' : 'Panels & Status' ?></span>
          </a>
          <a href="product.php" class="nav-item <?= $activeNav === 'product' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleProduct'] ?>">
            <span class="nav-icon"><?= icon('package') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionSystem'] ?></span>
          </a>
          <a href="command_center.php" class="nav-item <?= $activeNav === 'command_center' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_command_center'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('chart') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_command_center'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="shop.php" class="nav-item <?= $activeNav === 'shop' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_shop_api'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('store') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_shop_api'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="shop_keys.php" class="nav-item <?= $activeNav === 'shop_keys' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_api_keys'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('key') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_api_keys'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="shop_coupons.php" class="nav-item <?= $activeNav === 'shop_coupons' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_coupons'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('chart') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_coupons'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="shop_vouchers.php" class="nav-item <?= $activeNav === 'shop_vouchers' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_vouchers'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('wallet') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_vouchers'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="outage_radar.php" class="nav-item <?= $activeNav === 'outage_radar' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_outage_radar'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('chart') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_outage_radar'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="user_diagnostics.php" class="nav-item <?= $activeNav === 'user_diagnostics' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_user_diagnostics'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('search') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_user_diagnostics'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="audit_log.php" class="nav-item <?= $activeNav === 'audit_log' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_audit_log'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('invoice') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_audit_log'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="category.php" class="nav-item <?= $activeNav === 'category' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['categoryPageTitle'] ?>">
            <span class="nav-icon"><?= icon('folder') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['categoryPageTitle'] ?></span>
          </a>
          <a href="payment.php" class="nav-item <?= $activeNav === 'payment' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitlePayment'] ?>">
            <span class="nav-icon"><?= icon('card') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutSearchBoxPlaceholder'] ?></span>
          </a>
          <a href="gateways.php" class="nav-item <?= $activeNav === 'gateways' ? 'active' : '' ?>"
            title="<?= $panelLang === 'fa' ? 'درگاه‌های پرداخت' : 'Payment Gateways' ?>">
            <span class="nav-icon"><?= icon('card') ?></span><span
              class="nav-label"><?= $panelLang === 'fa' ? 'درگاه‌های پرداخت' : 'Gateways' ?></span>
          </a>
          <a href="bot_control.php" class="nav-item <?= $activeNav === 'bot_control' ? 'active' : '' ?>"
            title="<?= htmlspecialchars(panelShopT('nav_bot_control'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="nav-icon"><?= icon('settings') ?></span><span
              class="nav-label"><?= htmlspecialchars(panelShopT('nav_bot_control'), ENT_QUOTES, 'UTF-8') ?></span>
          </a>
          <a href="keyboard.php" class="nav-item <?= $activeNav === 'keyboard' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleKeyboard'] ?>">
            <span class="nav-icon">
              <?= icon('settings') ?>
            </span><span class="nav-label"><?= $textbotlang['panel']['layoutThemeToggleLabel'] ?></span>
          </a>
          <a href="flow.php" class="nav-item <?= $activeNav === 'flow' ? 'active' : '' ?>"
            title="<?= $panelLang === 'fa' ? 'نقشه درختی فروشگاه و منوها' : 'Visual Store Flow' ?>">
            <span class="nav-icon"><?= icon('layers') ?></span><span class="nav-label"><?= $panelLang === 'fa' ? 'نقشه درختی فروشگاه' : 'Store Flow Tree' ?></span>
          </a>
          <a href="bottext.php" class="nav-item <?= $activeNav === 'bottext' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['bottextPageTitle'] ?>">
            <span class="nav-icon"><?= icon('edit') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['bottextPageTitle'] ?></span>
          </a>
        </div>
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutSidebarToggleLabel'] ?></div>
          <a href="backup.php" class="nav-item <?= $activeNav === 'backup' ? 'active' : '' ?>"
            title="<?= $panelLang === 'fa' ? 'بکاپ و ایمپورت' : 'Backup & Import' ?>">
            <span class="nav-icon"><?= icon('server') ?></span><span
              class="nav-label"><?= $panelLang === 'fa' ? 'بکاپ و ایمپورت' : 'Backup & Import' ?></span>
          </a>
          <a href="settings.php" class="nav-item <?= $activeNav === 'settings' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleSettings'] ?>">
            <span class="nav-icon"><?= icon('settings') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutProfileMenuLabel'] ?></span>
          </a>
          <a href="logout.php" class="nav-item" title="<?= $textbotlang['panel']['layoutPageTitleLogout'] ?>">
            <span class="nav-icon"><?= icon('logout') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutNotificationsLabel'] ?></span>
          </a>
        </div>
      </nav>
      <div class="sidebar-foot">
        <a href="outage_radar.php" class="rail-radar" title="<?= htmlspecialchars(panelShopT('nav_outage_radar'), ENT_QUOTES, 'UTF-8') ?>">
          <span class="pulse-dot" style="--dot-color:<?= htmlspecialchars($railDot, ENT_QUOTES, 'UTF-8') ?>"></span>
          <span class="rail-radar-meta">
            <span class="rail-radar-lbl"><?= htmlspecialchars((string) ($railRadar['label'] ?: panelShopT('nav_outage_radar')), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="rail-radar-sub mono">IR · <?= $railRadar['score'] !== null ? (int) $railRadar['score'] . '/100' : 'LIVE' ?></span>
          </span>
        </a>
        <div class="user-pill">
          <div class="user-mono"><?= htmlspecialchars($initials) ?></div>
          <div class="user-info">
            <div class="uname"><?= htmlspecialchars($currentUser) ?></div>
            <div class="urole"><?= $textbotlang['panel']['layoutMobileMenuLabel'] ?></div>
          </div>
        </div>
      </div>
    </aside>

    <div class="main">
      <header class="topbar">
        <div class="topbar-left">
          <button class="icon-btn menu-toggle" onclick="openSidebar()"><?= icon('menu', 18) ?></button>
          <button class="icon-btn sb-toggle" onclick="toggleSidebar()"><?= icon('menu', 17) ?></button>
          <div>
            <div class="topbar-title"><?= htmlspecialchars($pageTitle) ?></div>
            <div class="crumb"><span><?= $textbotlang['panel']['layoutPageTitleSuffix'] ?></span><span
                style="opacity:.4;margin:0 3px">/</span><span><?= htmlspecialchars($pageTitle) ?></span></div>
          </div>
        </div>
        <div class="topbar-tools">
          <button type="button" class="cmd-trigger" onclick="openCmdPalette()" title="جستجوی سریع (Ctrl+K)">
            <span>⌘</span>
            <span class="cmd-lbl"><?= $panelLang === 'fa' ? 'دسترسی سریع...' : 'Quick jump...' ?></span>
            <kbd>Ctrl K</kbd>
          </button>
          <?php include __DIR__ . '/lang_menu.php'; ?>
          <button type="button" class="icon-btn" onclick="window.toggleQuickTheme && window.toggleQuickTheme()" title="Theme (Dark / Light)"><?= icon('moon', 15) ?></button>
          <a href="settings.php" class="icon-btn"
            title="<?= $textbotlang['panel']['layoutPageTitleSettings'] ?>"><?= icon('settings', 16) ?></a>
          <a href="logout.php" class="icon-btn"
            title="<?= $textbotlang['panel']['layoutPageTitleLogout'] ?>"><?= icon('logout', 16) ?></a>
        </div>
      </header>
      <main class="content">
        <?php
        $s = get_flash('success');
        $e = get_flash('error');
        $w = get_flash('warning');
        if ($s): ?>
          <div class="notice notice-ok"><?= htmlspecialchars($s) ?></div><?php endif;
        if ($e): ?>
          <div class="notice notice-no"><?= htmlspecialchars($e) ?></div><?php endif;
        if ($w): ?>
          <div class="notice notice-warn"><?= htmlspecialchars($w) ?></div><?php endif;
        if ($showPageHead): ?>
          <div class="page-head fade-up">
            <h1><?= htmlspecialchars($pageTitle) ?></h1>
            <?php if ($pageLede): ?>
              <p><?= htmlspecialchars($pageLede) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>
