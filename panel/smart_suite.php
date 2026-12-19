<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/SlaGuarantee.php';
require_once __DIR__ . '/../core/NodeHealthGuard.php';
require_once __DIR__ . '/../core/BundleAdvisor.php';
require_once __DIR__ . '/../core/OpsService.php';
require_auth();

$validTabs = ['sla', 'health', 'bundles', 'simulator'];
$tab = (string) ($_GET['tab'] ?? 'sla');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'sla';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_sla_cfg') {
            config_set('setting', 'sla_enabled', !empty($_POST['sla_enabled']) ? '1' : '0');
            $mode = in_array($_POST['sla_mode'] ?? 'approval', ['approval', 'auto'], true) ? $_POST['sla_mode'] : 'approval';
            config_set('setting', 'sla_mode', $mode);
            config_set('setting', 'sla_threshold_hours', (string) max(1, min(72, (float) ($_POST['sla_threshold_hours'] ?? 4))));
            config_set('setting', 'sla_cooldown_hours', (string) max(24, min(720, (int) ($_POST['sla_cooldown_hours'] ?? 168))));
            config_set('setting', 'sla_bonus_days', (string) max(0, min(30, (int) ($_POST['sla_bonus_days'] ?? 1))));
            config_set('setting', 'sla_bonus_gb', (string) max(0, min(100, (float) ($_POST['sla_bonus_gb'] ?? 2))));
            $msg = trim((string) ($_POST['sla_apology_msg'] ?? ''));
            if ($msg !== '') {
                config_set('setting', 'sla_apology_msg', mb_substr($msg, 0, 600));
            }
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: smart_suite.php?tab=sla');
            exit;
        }

        if ($action === 'eval_sla_now') {
            $res = sla_evaluate($pdo);
            if (!empty($res['ok'])) {
                flash('success', "SLA Run #{$res['run_id']} queued ({$res['affected_count']} active services).");
            } else {
                flash('warning', 'SLA check: ' . (string) ($res['reason'] ?? 'no_trigger'));
            }
            header('Location: smart_suite.php?tab=sla');
            exit;
        }

        if ($action === 'approve_sla_run') {
            $runId = (int) ($_POST['run_id'] ?? 0);
            $applyFn = static function (array $inv, float $gb, int $days) use ($pdo): array {
                $pdo->prepare("UPDATE invoice SET Service_time = Service_time + ?, Volume = Volume + ? WHERE id_invoice = ? LIMIT 1")
                    ->execute([$days, $gb, (string) $inv['id_invoice']]);
                return ['ok' => true];
            };
            $res = sla_apply_run($pdo, $runId, $applyFn, null, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok']) ? "SLA #{$runId} applied to {$res['applied']} service(s)." : (string) ($res['error'] ?? 'failed'));
            header('Location: smart_suite.php?tab=sla');
            exit;
        }

        if ($action === 'dismiss_sla_run') {
            $runId = (int) ($_POST['run_id'] ?? 0);
            sla_dismiss_run($pdo, $runId, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: smart_suite.php?tab=sla');
            exit;
        }

        if ($action === 'save_auto_pause') {
            config_set('setting', 'auto_pause_down_panel', !empty($_POST['auto_pause_down_panel']) ? '1' : '0');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: smart_suite.php?tab=health');
            exit;
        }

        if ($action === 'probe_and_sync') {
            $probes = ops_probe_panels($pdo);
            $sync = node_health_sync_from_probes($pdo, $probes);
            flash('success', "Probed " . count($probes) . " panel(s) · Paused: {$sync['paused']} · Resumed: {$sync['resumed']}");
            header('Location: smart_suite.php?tab=health');
            exit;
        }

        if ($action === 'toggle_node_pause') {
            $pid = (int) ($_POST['panel_id'] ?? 0);
            $pname = trim((string) ($_POST['panel_name'] ?? ''));
            $pause = ((string) ($_POST['pause'] ?? '0')) === '1';
            if ($pid > 0) {
                node_health_manual_toggle($pdo, $pid, $pname, $pause);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: smart_suite.php?tab=health');
            exit;
        }

        if ($action === 'compute_bundles') {
            $win = max(1, min(90, (int) ($_POST['window_days'] ?? 7)));
            $disc = max(0, min(50, (int) ($_POST['discount_pct'] ?? 10)));
            $res = bundle_advisor_compute($pdo, $win, $disc);
            flash(!empty($res['ok']) ? 'success' : 'warning', !empty($res['ok']) ? ('Found ' . count($res['pairs']) . ' co-purchased pair(s).') : (string) ($res['error'] ?? 'no_data'));
            header('Location: smart_suite.php?tab=bundles');
            exit;
        }

        if ($action === 'publish_bundle') {
            $sid = (int) ($_POST['suggestion_id'] ?? 0);
            $customPrice = isset($_POST['custom_price']) && $_POST['custom_price'] !== '' ? (int) $_POST['custom_price'] : null;
            $res = bundle_advisor_publish($pdo, $sid, $customPrice, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok']) ? "Published Bundle #{$res['bundle_id']} ({$res['name']})" : (string) ($res['error'] ?? 'failed'));
            header('Location: smart_suite.php?tab=bundles');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: smart_suite.php?tab=' . urlencode($tab));
        exit;
    }
}

$slaCfg = sla_get_config();
$slaOutage = ['status' => 'unknown', 'is_disrupted' => false, 'outage_hours' => 0];
$slaRuns = [];
$panels = [];
$healthMap = ['by_id' => [], 'by_name' => []];
$suggestions = [];
$simPlans = [];

if ($tab === 'sla') {
    $slaOutage = sla_detect_outage($pdo);
    try { $slaRuns = db_fetchAll($pdo, "SELECT * FROM sla_credit_runs ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
} elseif ($tab === 'health') {
    try { $panels = db_fetchAll($pdo, "SELECT id, name_panel, type, status, url_panel FROM marzban_panel ORDER BY display_order ASC, id ASC"); } catch (Throwable $e) {}
    $healthMap = node_health_badge_map($pdo);
} elseif ($tab === 'bundles') {
    try { $suggestions = db_fetchAll($pdo, "SELECT * FROM bundle_suggestions ORDER BY co_count DESC, id DESC LIMIT 30"); } catch (Throwable $e) {}
} elseif ($tab === 'simulator') {
    try {
        $simPlans = db_fetchAll($pdo, "SELECT id, name_product, price_product, Volume_constraint, Service_time FROM product WHERE price_product > 0 ORDER BY price_product ASC LIMIT 20");
    } catch (Throwable $e) {}
}

$pageTitle = panelShopT('sm_title');
$pageLede = panelShopT('sm_lede');
$activeNav = 'smart_suite';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="tab-bar" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px">
  <a href="smart_suite.php?tab=sla" class="btn <?= $tab === 'sla' ? 'btn-primary' : 'btn-ghost' ?>"><?= htmlspecialchars(panelShopT('sm_tab_sla'), ENT_QUOTES, 'UTF-8') ?></a>
  <a href="smart_suite.php?tab=health" class="btn <?= $tab === 'health' ? 'btn-primary' : 'btn-ghost' ?>"><?= htmlspecialchars(panelShopT('sm_tab_health'), ENT_QUOTES, 'UTF-8') ?></a>
  <a href="smart_suite.php?tab=bundles" class="btn <?= $tab === 'bundles' ? 'btn-primary' : 'btn-ghost' ?>"><?= htmlspecialchars(panelShopT('sm_tab_bundles'), ENT_QUOTES, 'UTF-8') ?></a>
  <a href="smart_suite.php?tab=simulator" class="btn <?= $tab === 'simulator' ? 'btn-primary' : 'btn-ghost' ?>"><?= htmlspecialchars(panelShopT('sm_tab_sim'), ENT_QUOTES, 'UTF-8') ?></a>
</div>

<?php if ($tab === 'sla'): ?>
  <div class="card" style="margin-bottom:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:14px">
      <div>
        <h3 style="margin:0"><?= htmlspecialchars(panelShopT('sm_tab_sla'), ENT_QUOTES, 'UTF-8') ?></h3>
        <div style="font-size:.82rem;color:var(--dim);margin-top:4px">
          OutageRadar: <strong class="mono"><?= htmlspecialchars((string) $slaOutage['status'], ENT_QUOTES, 'UTF-8') ?></strong>
          · Duration: <strong class="mono"><?= (float) $slaOutage['outage_hours'] ?>h</strong>
        </div>
      </div>
      <form method="post" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="eval_sla_now">
        <button class="btn btn-ghost" type="submit"><?= htmlspecialchars(panelShopT('sm_sla_eval'), ENT_QUOTES, 'UTF-8') ?></button>
      </form>
    </div>

    <form method="post" class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_sla_cfg">
      <label class="fld" style="display:flex;align-items:center;gap:8px;padding-top:18px">
        <input type="checkbox" name="sla_enabled" value="1" <?= !empty($slaCfg['enabled']) ? 'checked' : '' ?>>
        <span>SLA Active</span>
      </label>
      <label class="fld">
        <span>Mode</span>
        <select name="sla_mode" class="inp">
          <option value="approval" <?= $slaCfg['mode'] === 'approval' ? 'selected' : '' ?>>1-Click Admin Approval</option>
          <option value="auto" <?= $slaCfg['mode'] === 'auto' ? 'selected' : '' ?>>Fully Automatic</option>
        </select>
      </label>
      <label class="fld">
        <span>Outage Threshold (Hours)</span>
        <input type="number" step="0.5" min="1" max="72" name="sla_threshold_hours" class="inp" value="<?= htmlspecialchars((string) $slaCfg['threshold_hours'], ENT_QUOTES, 'UTF-8') ?>">
      </label>
      <label class="fld">
        <span>Cooldown (Hours)</span>
        <input type="number" min="24" max="720" name="sla_cooldown_hours" class="inp" value="<?= (int) $slaCfg['cooldown_hours'] ?>">
      </label>
      <label class="fld">
        <span>Bonus Days</span>
        <input type="number" min="0" max="30" name="sla_bonus_days" class="inp" value="<?= (int) $slaCfg['bonus_days'] ?>">
      </label>
      <label class="fld">
        <span>Bonus GB</span>
        <input type="number" step="0.5" min="0" max="100" name="sla_bonus_gb" class="inp" value="<?= htmlspecialchars((string) $slaCfg['bonus_gb'], ENT_QUOTES, 'UTF-8') ?>">
      </label>
      <label class="fld" style="grid-column:1/-1">
        <span>Apology Message ({days}, {gb})</span>
        <input type="text" name="sla_apology_msg" class="inp" value="<?= htmlspecialchars((string) $slaCfg['apology_msg'], ENT_QUOTES, 'UTF-8') ?>">
      </label>
      <div style="grid-column:1/-1">
        <button class="btn btn-primary" type="submit"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
      </div>
    </form>
  </div>

  <div class="card">
    <h3 style="margin-top:0">SLA Runs</h3>
    <div style="overflow-x:auto">
      <table class="table">
        <thead><tr><th>#</th><th>Radar</th><th>Hours</th><th>Bonus</th><th>Affected</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php if (empty($slaRuns)): ?>
          <tr><td colspan="7" style="text-align:center;color:var(--dim)">—</td></tr>
        <?php else: foreach ($slaRuns as $r): ?>
          <tr>
            <td class="mono">#<?= (int) $r['id'] ?></td>
            <td><?= htmlspecialchars((string) $r['radar_status'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="mono"><?= htmlspecialchars((string) $r['outage_hours'], ENT_QUOTES, 'UTF-8') ?>h</td>
            <td class="mono">+<?= (int) $r['bonus_days'] ?>d / +<?= htmlspecialchars((string) $r['bonus_gb'], ENT_QUOTES, 'UTF-8') ?>GB</td>
            <td class="mono"><?= (int) $r['affected_count'] ?></td>
            <td><span class="badge"><?= htmlspecialchars((string) $r['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
            <td>
              <?php if ((string) $r['status'] === 'pending_approval'): ?>
                <form method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="approve_sla_run">
                  <input type="hidden" name="run_id" value="<?= (int) $r['id'] ?>">
                  <button class="btn btn-primary" type="submit" style="padding:4px 10px;font-size:.78rem">Approve &amp; Apply</button>
                </form>
                <form method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="dismiss_sla_run">
                  <input type="hidden" name="run_id" value="<?= (int) $r['id'] ?>">
                  <button class="btn btn-ghost" type="submit" style="padding:4px 10px;font-size:.78rem">Dismiss</button>
                </form>
              <?php else: ?>
                <span class="mono" style="color:var(--dim)"><?= htmlspecialchars((string) ($r['approved_by'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($tab === 'health'): ?>
  <div class="card" style="margin-bottom:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
      <form method="post" style="display:flex;align-items:center;gap:12px;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_auto_pause">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
          <input type="checkbox" name="auto_pause_down_panel" value="1" <?= node_health_auto_pause_enabled() ? 'checked' : '' ?>>
          <strong><?= htmlspecialchars(panelShopT('sm_autopause_lbl'), ENT_QUOTES, 'UTF-8') ?></strong>
        </label>
        <button class="btn btn-primary" type="submit"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
      </form>
      <form method="post" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="probe_and_sync">
        <button class="btn btn-ghost" type="submit"><?= htmlspecialchars(panelShopT('op_probe_now'), ENT_QUOTES, 'UTF-8') ?></button>
      </form>
    </div>
  </div>

  <div class="card">
    <h3 style="margin-top:0"><?= htmlspecialchars(panelShopT('sm_tab_health'), ENT_QUOTES, 'UTF-8') ?></h3>
    <div style="overflow-x:auto">
      <table class="table">
        <thead><tr><th>Panel</th><th>Type</th><th>Live Badge</th><th>Latency</th><th>Failures</th><th>Sales State</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($panels as $p):
          $pid = (int) $p['id'];
          $h = $healthMap['by_id'][$pid] ?? ['badge' => '⚪', 'status' => 'unknown', 'latency_ms' => 0, 'failures' => 0, 'is_paused' => false];
        ?>
          <tr>
            <td><strong><?= htmlspecialchars((string) $p['name_panel'], ENT_QUOTES, 'UTF-8') ?></strong></td>
            <td class="mono"><?= htmlspecialchars((string) $p['type'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= $h['badge'] ?> <span class="mono"><?= htmlspecialchars((string) $h['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
            <td class="mono"><?= (int) $h['latency_ms'] ?> ms</td>
            <td class="mono"><?= (int) $h['failures'] ?></td>
            <td>
              <?php if (!empty($h['is_paused'])): ?>
                <span class="badge" style="background:rgba(244,63,94,.16);color:#F43F5E">PAUSED</span>
              <?php else: ?>
                <span class="badge" style="background:rgba(34,197,94,.16);color:#22C55E">OPEN</span>
              <?php endif; ?>
            </td>
            <td>
              <form method="post" style="margin:0">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle_node_pause">
                <input type="hidden" name="panel_id" value="<?= $pid ?>">
                <input type="hidden" name="panel_name" value="<?= htmlspecialchars((string) $p['name_panel'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="pause" value="<?= !empty($h['is_paused']) ? '0' : '1' ?>">
                <button class="btn btn-ghost" type="submit" style="padding:4px 10px;font-size:.78rem"><?= !empty($h['is_paused']) ? 'Resume Sales' : 'Pause Sales' ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($tab === 'bundles'): ?>
  <div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= htmlspecialchars(panelShopT('sm_tab_bundles'), ENT_QUOTES, 'UTF-8') ?></h3>
    <form method="post" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="compute_bundles">
      <label class="fld">
        <span>Co-purchase Window (Days)</span>
        <input type="number" min="1" max="90" name="window_days" class="inp" value="7" style="width:120px">
      </label>
      <label class="fld">
        <span>Bundle Discount (%)</span>
        <input type="number" min="0" max="50" name="discount_pct" class="inp" value="10" style="width:120px">
      </label>
      <button class="btn btn-primary" type="submit"><?= htmlspecialchars(panelShopT('sm_bundle_run'), ENT_QUOTES, 'UTF-8') ?></button>
    </form>
  </div>

  <div class="card">
    <div style="overflow-x:auto">
      <table class="table">
        <thead><tr><th>Pair</th><th>Co-Buyers</th><th>Support %</th><th>Combined</th><th>Suggested Price</th><th>Action</th></tr></thead>
        <tbody>
        <?php if (empty($suggestions)): ?>
          <tr><td colspan="6" style="text-align:center;color:var(--dim)">—</td></tr>
        <?php else: foreach ($suggestions as $s): ?>
          <tr>
            <td><strong><?= htmlspecialchars((string) $s['item_a_name'], ENT_QUOTES, 'UTF-8') ?></strong> + <strong><?= htmlspecialchars((string) $s['item_b_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
            <td class="mono"><?= (int) $s['co_count'] ?></td>
            <td class="mono"><?= htmlspecialchars((string) $s['support_pct'], ENT_QUOTES, 'UTF-8') ?>%</td>
            <td class="mono"><?= number_format((int) $s['combined_price']) ?></td>
            <td class="mono"><?= number_format((int) $s['suggested_price']) ?></td>
            <td>
              <?php if (!empty($s['published_bundle_id'])): ?>
                <span class="badge">Bundle #<?= (int) $s['published_bundle_id'] ?></span>
              <?php else: ?>
                <form method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="publish_bundle">
                  <input type="hidden" name="suggestion_id" value="<?= (int) $s['id'] ?>">
                  <button class="btn btn-primary" type="submit" style="padding:4px 10px;font-size:.78rem"><?= htmlspecialchars(panelShopT('sm_bundle_pub'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($tab === 'simulator'): ?>
  <div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= htmlspecialchars(panelShopT('sm_tab_sim'), ENT_QUOTES, 'UTF-8') ?></h3>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px">
      <label class="fld">
        <span>Base Plan</span>
        <select id="simPlan" class="inp">
          <?php if (empty($simPlans)): ?>
            <option value="120000" data-gb="30">Sample 30GB — 120,000</option>
          <?php else: foreach ($simPlans as $sp): ?>
            <option value="<?= (int) $sp['price_product'] ?>" data-gb="<?= htmlspecialchars((string) $sp['Volume_constraint'], ENT_QUOTES, 'UTF-8') ?>">
              <?= htmlspecialchars((string) $sp['name_product'], ENT_QUOTES, 'UTF-8') ?> (<?= number_format((int) $sp['price_product']) ?>)
            </option>
          <?php endforeach; endif; ?>
        </select>
      </label>
      <label class="fld">
        <span>Monthly Sales (Units): <strong id="simUnitsLbl" class="mono">50</strong></span>
        <input id="simUnits" type="range" min="5" max="1000" step="5" value="50">
      </label>
      <label class="fld">
        <span>Wholesale Discount (%): <strong id="simDiscLbl" class="mono">25%</strong></span>
        <input id="simDisc" type="range" min="0" max="60" step="1" value="25">
      </label>
      <label class="fld">
        <span>Retail Markup (%): <strong id="simMarkLbl" class="mono">15%</strong></span>
        <input id="simMark" type="range" min="0" max="100" step="1" value="15">
      </label>
      <label class="fld">
        <span>Fixed Monthly Cost (Toman)</span>
        <input id="simFixed" type="number" min="0" step="50000" value="500000" class="inp">
      </label>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:16px">
    <div class="card"><div style="font-size:.78rem;color:var(--dim)">Wholesale Cost</div><div id="kpiCost" class="mono" style="font-size:1.3rem;font-weight:700;margin-top:6px">0</div></div>
    <div class="card"><div style="font-size:.78rem;color:var(--dim)">Gross Revenue</div><div id="kpiRev" class="mono" style="font-size:1.3rem;font-weight:700;margin-top:6px">0</div></div>
    <div class="card"><div style="font-size:.78rem;color:var(--dim)">Net Profit</div><div id="kpiNet" class="mono" style="font-size:1.3rem;font-weight:700;margin-top:6px;color:#22C55E">0</div></div>
    <div class="card"><div style="font-size:.78rem;color:var(--dim)">Margin / Break-even</div><div id="kpiMargin" class="mono" style="font-size:1.15rem;font-weight:700;margin-top:6px">0%</div></div>
  </div>

  <script>
    (function () {
      var fmt = function (n) { return Math.round(n).toLocaleString(); };
      function calc() {
        var base = parseFloat(document.getElementById('simPlan').value) || 0;
        var units = parseInt(document.getElementById('simUnits').value, 10) || 0;
        var disc = parseFloat(document.getElementById('simDisc').value) || 0;
        var mark = parseFloat(document.getElementById('simMark').value) || 0;
        var fixed = parseFloat(document.getElementById('simFixed').value) || 0;

        document.getElementById('simUnitsLbl').textContent = units;
        document.getElementById('simDiscLbl').textContent = disc + '%';
        document.getElementById('simMarkLbl').textContent = mark + '%';

        var buyUnit = base * (1 - disc / 100);
        var sellUnit = base * (1 + mark / 100);
        var totalCost = buyUnit * units + fixed;
        var totalRev = sellUnit * units;
        var net = totalRev - totalCost;
        var margin = totalRev > 0 ? (net / totalRev) * 100 : 0;
        var unitProfit = sellUnit - buyUnit;
        var breakeven = unitProfit > 0 ? Math.ceil(fixed / unitProfit) : 0;

        document.getElementById('kpiCost').textContent = fmt(totalCost) + ' T';
        document.getElementById('kpiRev').textContent = fmt(totalRev) + ' T';
        var netEl = document.getElementById('kpiNet');
        netEl.textContent = fmt(net) + ' T';
        netEl.style.color = net >= 0 ? '#22C55E' : '#F43F5E';
        document.getElementById('kpiMargin').textContent = margin.toFixed(1) + '% · BE: ' + breakeven + ' u';
      }
      ['simPlan', 'simUnits', 'simDisc', 'simMark', 'simFixed'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('input', calc);
        if (el) el.addEventListener('change', calc);
      });
      calc();
    }());
  </script>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
