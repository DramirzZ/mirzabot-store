<?php ?>
    <footer class="panel-footer" dir="ltr"><span><?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></span></footer>
  </main>
</div>

<nav class="bottom-nav">
  <div class="bottom-nav-row">
    <a href="index.php" class="bnav-item <?= ($activeNav ?? '') === 'dashboard' ? 'active' : '' ?>"><?= icon('dashboard', 20) ?><span><?= htmlspecialchars(panelShopT('nav_dashboard'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="users.php" class="bnav-item <?= ($activeNav ?? '') === 'users' ? 'active' : '' ?>"><?= icon('users', 20) ?><span><?= htmlspecialchars(panelShopT('nav_users'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="bot_control.php" class="bnav-item <?= ($activeNav ?? '') === 'bot_control' ? 'active' : '' ?>"><?= icon('settings', 20) ?><span><?= htmlspecialchars(panelShopT('nav_bot_control'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="payment.php" class="bnav-item <?= ($activeNav ?? '') === 'payment' ? 'active' : '' ?>"><?= icon('card', 20) ?><span><?= htmlspecialchars(panelShopT('nav_payments'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="settings.php" class="bnav-item <?= ($activeNav ?? '') === 'settings' ? 'active' : '' ?>"><?= icon('layers', 20) ?><span><?= htmlspecialchars(panelShopT('nav_settings'), ENT_QUOTES, 'UTF-8') ?></span></a>
  </div>
</nav>
</div>

<script src="js/app.js?v=<?= filemtime(__DIR__ . '/../js/app.js') ?>"></script>
<script src="js/ux_polish.js?v=<?= filemtime(__DIR__ . '/../js/ux_polish.js') ?>"></script>
<script src="js/motion.js?v=<?= filemtime(__DIR__ . '/../js/motion.js') ?>"></script>
</body>
</html>
