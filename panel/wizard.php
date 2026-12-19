<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$activePanels = 0;
$activeProducts = 0;
$healthProbes = 0;
try { $activePanels = db_count($pdo, "SELECT COUNT(*) FROM marzban_panel WHERE status = 'active'"); } catch (Throwable $e) {}
try { $activeProducts = db_count($pdo, "SELECT COUNT(*) FROM product"); } catch (Throwable $e) {}
try { $healthProbes = db_count($pdo, "SELECT COUNT(*) FROM service_health_history"); } catch (Throwable $e) {}

$hasGateway = (config_get('pay', 'Cartstatus', 'offcard') === 'oncard')
    || (config_get('pay', 'zarinpalstatus', 'offzarinpal') === 'onzarinpal')
    || (config_get('pay', 'statusaqayepardakht', 'offaqayepardakht') === 'onaqayepardakht')
    || (trim((string) config_get('pay', 'tetrapay_api_key', '')) !== '');

$hasReport = trim((string) config_get('setting', 'Channel_Report', '')) !== ''
    && trim((string) config_get('setting', 'Channel_Report', '')) !== '0';

$steps = [
    ['ok' => $activePanels > 0,   'title' => '1. Connect Active VPN Panel',         'detail' => "{$activePanels} active panel(s) configured", 'href' => 'panels.php'],
    ['ok' => $hasGateway,         'title' => '2. Enable Payment Gateway',           'detail' => $hasGateway ? 'At least one payment method enabled' : 'No active gateway yet', 'href' => 'gateways.php'],
    ['ok' => $hasReport,          'title' => '3. Configure Report Group & Channel', 'detail' => $hasReport ? 'Report channel ID configured' : 'Set Channel_Report & Official Channel', 'href' => 'bot_control.php?tab=core'],
    ['ok' => $activeProducts > 0, 'title' => '4. Add First VPN Plan / Product',     'detail' => "{$activeProducts} plan(s) available", 'href' => 'product.php'],
    ['ok' => $healthProbes > 0,   'title' => '5. Run Watchdog & Verify Status Page','detail' => $healthProbes > 0 ? "{$healthProbes} probe(s) recorded" : 'Run first watchdog probe', 'href' => 'operations.php?tab=status'],
];
$doneCount = count(array_filter($steps, static fn($s) => $s['ok']));

$pageTitle = panelShopT('wiz_title');
$pageLede = panelShopT('wiz_lede');
$activeNav = 'wizard';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="card" style="margin-bottom:16px">
    <div class="card-body" style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap">
        <div>
            <div style="font-size:1.05rem;font-weight:800"><?= $doneCount ?> / <?= count($steps) ?> Ready</div>
            <div style="font-size:.8rem;color:var(--mute)"><?= htmlspecialchars(panelShopT('wiz_lede'), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div style="width:220px;height:10px;border-radius:999px;background:var(--sf2);overflow:hidden;border:1px solid var(--bd)">
            <div style="height:100%;width:<?= (int) round(($doneCount / count($steps)) * 100) ?>%;background:var(--ok)"></div>
        </div>
    </div>
</div>

<div class="ui-stack">
    <?php foreach ($steps as $st): ?>
        <div class="card">
            <div class="card-body" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
                <div style="display:flex;align-items:center;gap:12px">
                    <span class="badge <?= $st['ok'] ? 'badge-ok' : 'badge-warn' ?>"><?= $st['ok'] ? 'OK' : 'TODO' ?></span>
                    <div>
                        <div style="font-weight:700;font-size:.9rem"><?= htmlspecialchars($st['title'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div style="font-size:.78rem;color:var(--mute)"><?= htmlspecialchars($st['detail'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
                <a href="<?= htmlspecialchars($st['href'], ENT_QUOTES, 'UTF-8') ?>" class="btn <?= $st['ok'] ? 'btn-ghost' : 'btn-primary' ?> btn-sm">Open</a>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
