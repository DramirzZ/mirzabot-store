<?php
require_once __DIR__ . '/icons.php';
$pageLede = $pageLede ?? '';
$pageTitle = $pageTitle ?? panelShopT('nav_dashboard');
$activeNav = $activeNav ?? '';
$showPageHead = $showPageHead ?? true;
$currentUser = $_SESSION['admin_user'] ?? panelShopT('role_admin');
$initials = mb_strtoupper(mb_substr($currentUser, 0, 1, 'UTF-8'), 'UTF-8');
$isRtl = in_array($panelLang, ['fa', 'ar'], true);

$railRadar = ['status' => 'unknown', 'label' => '', 'score' => null, 'is_disrupted' => false];
if (isset($pdo) && $pdo instanceof PDO && is_file(__DIR__ . '/../../panels/OutageRadar.php')) {
  $radarCacheKey = 'mirza_rail_radar_' . $panelLang;
  $radarCached = null;
  if (function_exists('apcu_fetch')) {
    $hit = false;
    $val = @apcu_fetch($radarCacheKey, $hit);
    if ($hit && is_array($val)) {
      $radarCached = $val;
    }
  }
  if ($radarCached === null && isset($_SESSION['rail_radar_cache'][$panelLang])) {
    $sessEntry = $_SESSION['rail_radar_cache'][$panelLang];
    if (is_array($sessEntry) && (time() - (int) ($sessEntry['ts'] ?? 0)) < 90 && is_array($sessEntry['data'] ?? null)) {
      $radarCached = $sessEntry['data'];
    }
  }
  if ($radarCached !== null) {
    $railRadar = $radarCached;
  } else {
    try {
      require_once __DIR__ . '/../../panels/OutageRadar.php';
      $railRadar = radar_cross_reference($pdo, 'IR', $panelLang);
      if (function_exists('apcu_store')) {
        @apcu_store($radarCacheKey, $railRadar, 90);
      }
      $_SESSION['rail_radar_cache'][$panelLang] = ['ts' => time(), 'data' => $railRadar];
    } catch (Throwable $e) {
      error_log('layout_head radar_cross_reference error: ' . $e->getMessage());
    }
  }
}
$railDot = match ($railRadar['status'] ?? 'unknown') {
  'normal' => '#22C55E',
  'degraded' => '#F59E0B',
  'major_outage' => '#F43F5E',
  default => '#38BDF8',
};

// 5 consolidated sidebar groups with contextual tabbed sub-views (all legacy URLs preserved)
$navGroups = [
  'grp_overview' => [
    ['id' => 'dashboard',  'href' => 'index.php',      'icon' => 'dashboard', 'key' => 'nav_dashboard',   'tabs' => [
      ['id' => 'dashboard',      'href' => 'index.php',          'key' => 'nav_dashboard'],
      ['id' => 'command_center', 'href' => 'command_center.php', 'key' => 'nav_command_center'],
      ['id' => 'outage_radar',   'href' => 'outage_radar.php',   'key' => 'nav_outage_radar'],
    ]],
    ['id' => 'operations', 'href' => 'operations.php', 'icon' => 'chart',     'key' => 'nav_operations',  'tabs' => [
      ['id' => 'operations', 'href' => 'operations.php', 'key' => 'nav_operations'],
      ['id' => 'wizard',     'href' => 'wizard.php',     'key' => 'nav_wizard'],
    ]],
  ],
  'grp_vpn' => [
    ['id' => 'users',   'href' => 'users.php',   'icon' => 'users',   'key' => 'nav_users',    'tabs' => [
      ['id' => 'users',            'href' => 'users.php',            'key' => 'nav_users'],
      ['id' => 'user_diagnostics', 'href' => 'user_diagnostics.php', 'key' => 'nav_user_diagnostics'],
      ['id' => 'retention',        'href' => 'retention.php',        'key' => 'nav_retention'],
      ['id' => 'growth',           'href' => 'growth.php',           'key' => 'nav_growth'],
    ]],
    ['id' => 'invoice', 'href' => 'invoice.php', 'icon' => 'invoice', 'key' => 'nav_invoices', 'tabs' => [
      ['id' => 'invoice', 'href' => 'invoice.php', 'key' => 'nav_invoices'],
      ['id' => 'service', 'href' => 'service.php', 'key' => 'nav_services'],
    ]],
    ['id' => 'panels',  'href' => 'panels.php',  'icon' => 'server',  'key' => 'nav_panels'],
    ['id' => 'product', 'href' => 'product.php', 'icon' => 'package', 'key' => 'nav_products', 'tabs' => [
      ['id' => 'product',  'href' => 'product.php',  'key' => 'nav_products'],
      ['id' => 'category', 'href' => 'category.php', 'key' => 'nav_categories'],
    ]],
  ],
  'grp_shop' => [
    ['id' => 'shop',        'href' => 'shop.php',        'icon' => 'store', 'key' => 'nav_shop_api',    'tabs' => [
      ['id' => 'shop',          'href' => 'shop.php',          'key' => 'nav_shop_api'],
      ['id' => 'shop_coupons',  'href' => 'shop_coupons.php',  'key' => 'nav_coupons'],
      ['id' => 'shop_vouchers', 'href' => 'shop_vouchers.php', 'key' => 'nav_vouchers'],
    ]],
    ['id' => 'b2b',         'href' => 'b2b.php',         'icon' => 'users', 'key' => 'nav_b2b',         'tabs' => [
      ['id' => 'b2b',       'href' => 'b2b.php',       'key' => 'nav_b2b'],
      ['id' => 'shop_keys', 'href' => 'shop_keys.php', 'key' => 'nav_api_keys'],
    ]],
    ['id' => 'smart_suite', 'href' => 'smart_suite.php', 'icon' => 'chart', 'key' => 'nav_smart_suite'],
  ],
  'grp_bot' => [
    ['id' => 'bot_control', 'href' => 'bot_control.php', 'icon' => 'settings', 'key' => 'nav_bot_control'],
    ['id' => 'flow',        'href' => 'flow.php',        'icon' => 'layers',   'key' => 'nav_flow',       'tabs' => [
      ['id' => 'flow',     'href' => 'flow.php',     'key' => 'nav_flow'],
      ['id' => 'keyboard', 'href' => 'keyboard.php', 'key' => 'nav_keyboard'],
      ['id' => 'bottext',  'href' => 'bottext.php',  'key' => 'nav_bottext'],
    ]],
  ],
  'grp_system' => [
    ['id' => 'payment',  'href' => 'payment.php',  'icon' => 'card',     'key' => 'nav_payments', 'tabs' => [
      ['id' => 'payment',  'href' => 'payment.php',  'key' => 'nav_payments'],
      ['id' => 'gateways', 'href' => 'gateways.php', 'key' => 'nav_gateways'],
    ]],
    ['id' => 'security', 'href' => 'security.php', 'icon' => 'key',      'key' => 'nav_security', 'tabs' => [
      ['id' => 'security',  'href' => 'security.php',  'key' => 'nav_security'],
      ['id' => 'audit_log', 'href' => 'audit_log.php', 'key' => 'nav_audit_log'],
    ]],
    ['id' => 'backup',   'href' => 'backup.php',   'icon' => 'server',   'key' => 'nav_backup'],
    ['id' => 'settings', 'href' => 'settings.php', 'icon' => 'settings', 'key' => 'nav_settings'],
  ],
];

$activeSubTabs = [];
$activeParentNav = $activeNav;
foreach ($navGroups as $_items) {
  foreach ($_items as $_it) {
    if (!empty($_it['tabs'])) {
      foreach ($_it['tabs'] as $_tb) {
        if ($_tb['id'] === $activeNav) {
          $activeParentNav = $_it['id'];
          $activeSubTabs = $_it['tabs'];
          break 3;
        }
      }
    }
  }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>" data-lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#090A0D" id="mtc">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="stylesheet" href="css/<?= $isRtl ? 'style' : 'style-ltr' ?>.css?v=<?= filemtime(__DIR__ . '/../css/' . ($isRtl ? 'style' : 'style-ltr') . '.css') ?>">
  <link rel="stylesheet" href="css/modern.css?v=<?= filemtime(__DIR__ . '/../css/modern.css') ?>">
  <link rel="stylesheet" href="css/crimson.css?v=<?= filemtime(__DIR__ . '/../css/crimson.css') ?>">
  <link rel="stylesheet" href="css/studio.css?v=<?= filemtime(__DIR__ . '/../css/studio.css') ?>">
  <link rel="stylesheet" href="css/motion.css?v=<?= filemtime(__DIR__ . '/../css/motion.css') ?>">
  <script>
    (function () {
      var t = localStorage.getItem('panel-theme') || 'crimson';
      var bg = {
        crimson: '#090A0D', navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C',
        sunset: '#1A0D0D', slate: '#080808', light: '#F7F8FA',
        linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF'
      };
      var root = document.documentElement;
      root.style.backgroundColor = bg[t] || '#090A0D';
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
            s = s.replaceAll('{' + k + '}', String(vars[k]));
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
        <input type="text" id="cmdInput" placeholder="<?= htmlspecialchars(panelShopT('ui_quick_jump_ph'), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
        <kbd style="font-size:.66rem;color:var(--dim);border:1px solid var(--bd);padding:2px 6px;border-radius:5px">ESC</kbd>
      </div>
      <div class="cmd-list" id="cmdList"></div>
    </div>
  </div>

  <div class="confirm-veil" id="confirm-veil">
    <div class="confirm-box">
      <div class="confirm-icon"><?= icon('block', 26) ?></div>
      <h4 id="confirm-title"><?= htmlspecialchars(panelShopT('ui_confirm_title'), ENT_QUOTES, 'UTF-8') ?></h4>
      <p id="confirm-msg"><?= htmlspecialchars(panelShopT('ui_confirm_msg'), ENT_QUOTES, 'UTF-8') ?></p>
      <div class="confirm-btns">
        <button class="btn btn-no" id="confirm-ok"><?= htmlspecialchars(panelShopT('ui_confirm_ok'), ENT_QUOTES, 'UTF-8') ?></button>
        <button class="btn btn-ghost" onclick="closeConfirm()"><?= htmlspecialchars(panelShopT('ui_cancel'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
    </div>
  </div>

  <div class="app">
    <div class="sidebar-backdrop" id="backdrop" onclick="closeSidebar()"></div>

    <aside class="sidebar" id="sidebar">
      <div class="sidebar-brand">
        <div class="brand-mark">S</div>
        <div class="brand-name">
          <?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?>
          <span><?= htmlspecialchars(panelShopT('brand_sub'), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>

      <nav class="sidebar-nav" aria-label="Primary">
        <?php foreach ($navGroups as $grpKey => $items): ?>
          <div class="nav-section">
            <div class="nav-heading"><?= htmlspecialchars(panelShopT($grpKey), ENT_QUOTES, 'UTF-8') ?></div>
            <?php foreach ($items as $item):
              $lbl = panelShopT($item['key']);
            ?>
              <a href="<?= $item['href'] ?>" class="nav-item <?= $activeParentNav === $item['id'] ? 'active' : '' ?>" title="<?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?>">
                <span class="nav-icon"><?= icon($item['icon'], 16) ?></span>
                <span class="nav-label"><?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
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
          <div class="user-mono"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></div>
          <div class="user-info">
            <div class="uname"><?= htmlspecialchars($currentUser, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="urole"><?= htmlspecialchars(panelShopT('role_admin'), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        </div>
      </div>
    </aside>

    <div class="main">
      <header class="topbar">
        <div class="topbar-left">
          <button type="button" class="icon-btn menu-toggle" onclick="openSidebar()" aria-label="Menu"><?= icon('menu', 17) ?></button>
          <button type="button" class="icon-btn sb-toggle" onclick="toggleSidebar()" aria-label="Sidebar"><?= icon('menu', 16) ?></button>
          <div style="min-width:0">
            <div class="topbar-title"><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="crumb">
              <span><?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></span>
              <span style="opacity:.4">/</span>
              <span><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
          </div>
        </div>
        <div class="topbar-tools">
          <button type="button" class="cmd-trigger" onclick="openCmdPalette()" title="<?= htmlspecialchars(panelShopT('ui_quick_jump'), ENT_QUOTES, 'UTF-8') ?> (Ctrl+K)">
            <span>⌘</span>
            <span class="cmd-lbl"><?= htmlspecialchars(panelShopT('ui_quick_jump'), ENT_QUOTES, 'UTF-8') ?></span>
            <kbd>Ctrl K</kbd>
          </button>
          <?php include __DIR__ . '/lang_menu.php'; ?>
          <button type="button" class="icon-btn" onclick="window.toggleQuickTheme && window.toggleQuickTheme()" title="<?= htmlspecialchars(panelShopT('ui_theme_toggle'), ENT_QUOTES, 'UTF-8') ?>"><?= icon('moon', 15) ?></button>
          <a href="bot_control.php" class="icon-btn" title="<?= htmlspecialchars(panelShopT('nav_bot_control'), ENT_QUOTES, 'UTF-8') ?>"><?= icon('settings', 16) ?></a>
          <a href="logout.php" class="icon-btn" title="<?= htmlspecialchars(panelShopT('nav_logout'), ENT_QUOTES, 'UTF-8') ?>"><?= icon('logout', 16) ?></a>
        </div>
      </header>
      <main class="content">
        <?php
        $s = get_flash('success');
        $e = get_flash('error');
        $w = get_flash('warning');
        if ($s): ?>
          <div class="notice notice-ok"><?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?></div><?php endif;
        if ($e): ?>
          <div class="notice notice-no"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></div><?php endif;
        if ($w): ?>
          <div class="notice notice-warn"><?= htmlspecialchars($w, ENT_QUOTES, 'UTF-8') ?></div><?php endif;
        if ($showPageHead): ?>
          <div class="page-head">
            <h1><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
            <?php if ($pageLede): ?>
              <p><?= htmlspecialchars($pageLede, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($activeSubTabs)): ?>
          <nav class="subview-tabs" aria-label="<?= htmlspecialchars(panelShopT('ui_section_views'), ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($activeSubTabs as $st): ?>
              <a href="<?= htmlspecialchars($st['href'], ENT_QUOTES, 'UTF-8') ?>" class="subview-tab <?= $activeNav === $st['id'] ? 'active' : '' ?>">
                <?= htmlspecialchars(panelShopT($st['key']), ENT_QUOTES, 'UTF-8') ?>
              </a>
            <?php endforeach; ?>
          </nav>
        <?php endif; ?>
