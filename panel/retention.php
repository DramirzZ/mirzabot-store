<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/RetentionService.php';
require_once __DIR__ . '/../core/BillingService.php';
require_auth();

$validTabs = ['settings', 'proration', 'merge', 'analytics'];
$tab = (string) ($_GET['tab'] ?? 'settings');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'settings';
}

$prorationPreview = null;
$selectedInvId = (string) ($_POST['invoice_id'] ?? $_GET['invoice_id'] ?? '');
$selectedPlanCode = (string) ($_POST['product_code'] ?? $_GET['product_code'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_rules') {
            config_set('setting', 'auto_renew_enabled', !empty($_POST['auto_renew_enabled']) ? '1' : '0');
            config_set('setting', 'abandoned_cart_enabled', !empty($_POST['abandoned_cart_enabled']) ? '1' : '0');
            config_set('setting', 'savings_badge_enabled', !empty($_POST['savings_badge_enabled']) ? '1' : '0');
            config_set('setting', 'auto_renew_lead_hours', (string) max(1, min(72, (int) ($_POST['auto_renew_lead_hours'] ?? 6))));
            config_set('setting', 'grace_period_hours', (string) max(0, min(168, (int) ($_POST['grace_period_hours'] ?? 48))));
            config_set('setting', 'self_reset_cooldown_hours', (string) max(1, min(720, (int) ($_POST['self_reset_cooldown_hours'] ?? 24))));
            config_set('setting', 'official_channel_url', trim((string) ($_POST['official_channel_url'] ?? '')));
            config_set('setting', 'paysupport_text', trim((string) ($_POST['paysupport_text'] ?? '')));
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: retention.php?tab=settings');
            exit;
        }

        if ($action === 'toggle_inv_autorenew') {
            $invId = trim((string) ($_POST['id_invoice'] ?? ''));
            $uid = trim((string) ($_POST['id_user'] ?? ''));
            $next = !empty($_POST['enable']);
            if ($invId !== '' && $uid !== '') {
                retention_toggle_auto_renew($pdo, $invId, $uid, $next);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: retention.php?tab=proration');
            exit;
        }

        if ($action === 'calc_proration' || $action === 'apply_proration') {
            $inv = db_fetch($pdo, "SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1", [$selectedInvId]);
            $newPlan = db_fetch($pdo, "SELECT * FROM product WHERE code_product = ? LIMIT 1", [$selectedPlanCode]);
            if ($inv && $newPlan) {
                $oldPlan = db_fetch($pdo, "SELECT * FROM product WHERE name_product = ? LIMIT 1", [$inv['name_product']]) ?: [];
                $panelData = [];
                try {
                    require_once __DIR__ . '/../panels.php';
                    $mp = new ManagePanel();
                    $du = $mp->DataUser((string) $inv['Service_location'], (string) $inv['username']);
                    if (is_array($du)) {
                        $panelData = $du;
                    }
                } catch (Throwable $e) {
                }

                if ($action === 'calc_proration') {
                    $prorationPreview = retention_calculate_proration($inv, $panelData, $oldPlan, $newPlan);
                } else {
                    $res = retention_apply_plan_change(
                        $pdo,
                        $selectedInvId,
                        $selectedPlanCode,
                        $panelData,
                        static function (array $invoiceRow, array $targetPlan): array {
                            require_once __DIR__ . '/../panels.php';
                            $mp = new ManagePanel();
                            $panel = select('marzban_panel', '*', 'name_panel', (string) $invoiceRow['Service_location'], 'select');
                            if (!is_array($panel) || empty($panel['code_panel'])) {
                                return ['ok' => false, 'error' => 'panel_not_found'];
                            }
                            $ext = $mp->extend(
                                (string) ($panel['Method_extend'] ?? 'Reset volume and time'),
                                (float) ($targetPlan['Volume_constraint'] ?? 0),
                                max(1, (int) ($targetPlan['Service_time'] ?? 30)),
                                (string) $invoiceRow['username'],
                                (string) $targetPlan['code_product'],
                                (string) $panel['code_panel']
                            );
                            return !empty($ext['status']) ? ['ok' => true] : ['ok' => false, 'error' => (string) ($ext['msg'] ?? 'panel_error')];
                        },
                        (string) ($_SESSION['admin_user'] ?? 'admin')
                    );
                    if (!empty($res['ok'])) {
                        flash('success', panelShopT('bc_saved_ok'));
                        header('Location: retention.php?tab=proration');
                        exit;
                    }
                    flash('error', (string) ($res['error'] ?? 'proration_failed'));
                    $prorationPreview = $res['calc'] ?? null;
                }
            }
        }

        if ($action === 'merge_accounts') {
            $src = trim((string) ($_POST['source_id'] ?? ''));
            $dst = trim((string) ($_POST['target_id'] ?? ''));
            $res = retention_merge_accounts($pdo, $src, $dst, (string) ($_SESSION['admin_user'] ?? 'admin'));
            if (!empty($res['ok'])) {
                flash('success', "Merged OK — Balance: " . number_format((int) $res['balance']) . ", Invoices: {$res['invoices']}, Orders: {$res['orders']}");
            } else {
                flash('error', (string) ($res['error'] ?? 'merge_failed'));
            }
            header('Location: retention.php?tab=merge');
            exit;
        }

        if ($action === 'release_split') {
            $ordId = trim((string) ($_POST['id_order'] ?? ''));
            if ($ordId !== '' && billing_release_split_reservation($pdo, $ordId)) {
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: retention.php?tab=analytics');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: retention.php?tab=' . urlencode($tab));
        exit;
    }
}

$activeInvoices = $plansList = $renewLogs = [];
if ($tab === 'proration') {
    try { $activeInvoices = db_fetchAll($pdo, "SELECT id_invoice, id_user, username, name_product, Service_location, price_product, auto_renew, grace_until FROM invoice WHERE Status IN ('active','sendedwarn') ORDER BY time_sell DESC LIMIT 60"); } catch (Throwable $e) {}
    try { $plansList = db_fetchAll($pdo, "SELECT code_product, name_product, price_product, Volume_constraint, Service_time, Location FROM product ORDER BY price_product ASC LIMIT 120"); } catch (Throwable $e) {}
    try { $renewLogs = db_fetchAll($pdo, "SELECT * FROM auto_renew_logs ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
}

$mergeCodes = [];
if ($tab === 'merge') {
    try { $mergeCodes = db_fetchAll($pdo, "SELECT * FROM account_merge_codes ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
}

$channelStats = $waitlistRows = $fxLocks = $pendingSplits = [];
if ($tab === 'analytics') {
    $channelStats = retention_channel_stats($pdo, 30);
    try { $waitlistRows = db_fetchAll($pdo, "SELECT gateway_key, COUNT(*) AS waiting_cnt, MIN(created_at) AS oldest FROM gateway_waitlist WHERE notified_at = 0 GROUP BY gateway_key"); } catch (Throwable $e) {}
    try { $fxLocks = db_fetchAll($pdo, "SELECT * FROM fx_rate_locks WHERE expires_at > ? ORDER BY id DESC LIMIT 25", [time()]); } catch (Throwable $e) {}
    try { $pendingSplits = db_fetchAll($pdo, "SELECT id_order, id_user, price, wallet_reserved, Payment_Method, time FROM payment_report WHERE payment_Status = 'waiting' AND wallet_reserved > 0 ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
}

$pageTitle = panelShopT('rt_title');
$pageLede = panelShopT('rt_lede');
$activeNav = 'retention';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <a href="?tab=settings" class="bc-tab <?= $tab === 'settings' ? 'active' : '' ?>"><?= icon('settings', 14) ?><span><?= htmlspecialchars(panelShopT('rt_tab_settings'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=proration" class="bc-tab <?= $tab === 'proration' ? 'active' : '' ?>"><?= icon('layers', 14) ?><span><?= htmlspecialchars(panelShopT('rt_tab_proration'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=merge" class="bc-tab <?= $tab === 'merge' ? 'active' : '' ?>"><?= icon('users', 14) ?><span><?= htmlspecialchars(panelShopT('rt_tab_merge'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=analytics" class="bc-tab <?= $tab === 'analytics' ? 'active' : '' ?>"><?= icon('chart', 14) ?><span><?= htmlspecialchars(panelShopT('rt_tab_analytics'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<?php if ($tab === 'settings'): ?>
    <div class="card">
        <div class="card-body">
            <form method="POST" class="ui-stack">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_rules">

                <div class="sw-grid">
                    <label class="sw-row">
                        <span class="sw-meta"><span class="sw-title"><?= htmlspecialchars(panelShopT('rt_sw_autorenew'), ENT_QUOTES, 'UTF-8') ?></span><span class="sw-key">auto_renew_enabled</span></span>
                        <span class="sw-ctrl"><input type="checkbox" name="auto_renew_enabled" value="1" <?= retention_setting_bool('auto_renew_enabled', true) ? 'checked' : '' ?>><span class="sw-track"></span></span>
                    </label>
                    <label class="sw-row">
                        <span class="sw-meta"><span class="sw-title"><?= htmlspecialchars(panelShopT('rt_sw_abandoned'), ENT_QUOTES, 'UTF-8') ?></span><span class="sw-key">abandoned_cart_enabled</span></span>
                        <span class="sw-ctrl"><input type="checkbox" name="abandoned_cart_enabled" value="1" <?= retention_setting_bool('abandoned_cart_enabled', true) ? 'checked' : '' ?>><span class="sw-track"></span></span>
                    </label>
                    <label class="sw-row">
                        <span class="sw-meta"><span class="sw-title"><?= htmlspecialchars(panelShopT('rt_sw_savings'), ENT_QUOTES, 'UTF-8') ?></span><span class="sw-key">savings_badge_enabled</span></span>
                        <span class="sw-ctrl"><input type="checkbox" name="savings_badge_enabled" value="1" <?= retention_setting_bool('savings_badge_enabled', true) ? 'checked' : '' ?>><span class="sw-track"></span></span>
                    </label>
                </div>

                <div class="bc-grid">
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_lead_hours'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="auto_renew_lead_hours" min="1" max="72" class="input mono" dir="ltr" value="<?= retention_setting_int('auto_renew_lead_hours', 6, 1, 72) ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_grace_hours'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="grace_period_hours" min="0" max="168" class="input mono" dir="ltr" value="<?= retention_setting_int('grace_period_hours', 48, 0, 168) ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_reset_cool'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="self_reset_cooldown_hours" min="1" max="720" class="input mono" dir="ltr" value="<?= retention_setting_int('self_reset_cooldown_hours', 24, 1, 720) ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_official_ch'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="official_channel_url" class="input mono" dir="ltr" placeholder="@myofficialchannel" value="<?= htmlspecialchars((string) (config_get('setting', 'official_channel_url', '') ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('rt_paysupport'), ENT_QUOTES, 'UTF-8') ?></label>
                    <textarea name="paysupport_text" rows="3" class="textarea"><?= htmlspecialchars((string) (config_get('setting', 'paysupport_text', '') ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

                <div>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>

<?php elseif ($tab === 'proration'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_prorate_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="field" style="flex:1;min-width:220px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('rt_select_inv'), ENT_QUOTES, 'UTF-8') ?></label>
                        <select name="invoice_id" class="select" required>
                            <?php foreach ($activeInvoices as $inv): ?>
                                <option value="<?= htmlspecialchars((string) $inv['id_invoice'], ENT_QUOTES, 'UTF-8') ?>" <?= $selectedInvId === (string) $inv['id_invoice'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string) $inv['username'] . ' · ' . $inv['name_product'] . ' (' . $inv['Service_location'] . ')', ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" style="flex:1;min-width:220px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('rt_select_plan'), ENT_QUOTES, 'UTF-8') ?></label>
                        <select name="product_code" class="select" required>
                            <?php foreach ($plansList as $pl): ?>
                                <option value="<?= htmlspecialchars((string) $pl['code_product'], ENT_QUOTES, 'UTF-8') ?>" <?= $selectedPlanCode === (string) $pl['code_product'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string) $pl['name_product'] . ' · ' . number_format((int) $pl['price_product']) . ' (' . $pl['Location'] . ')', ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" name="action" value="calc_proration" class="btn btn-ghost"><?= htmlspecialchars(panelShopT('rt_calc_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="submit" name="action" value="apply_proration" class="btn btn-primary"><?= htmlspecialchars(panelShopT('rt_apply_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>

                <?php if (is_array($prorationPreview)): ?>
                    <div class="stats" style="margin-top:16px;margin-bottom:0">
                        <div class="stat"><div class="stat-label">Old Price</div><div class="stat-num mono"><?= number_format((int) $prorationPreview['old_price']) ?></div></div>
                        <div class="stat ok"><div class="stat-label">Proration Credit (<?= round(((float) $prorationPreview['effective_ratio']) * 100, 1) ?>%)</div><div class="stat-num mono"><?= number_format((int) $prorationPreview['credit']) ?></div></div>
                        <div class="stat"><div class="stat-label">Target Price</div><div class="stat-num mono"><?= number_format((int) $prorationPreview['new_price']) ?></div></div>
                        <div class="stat warn"><div class="stat-label">Net Payable</div><div class="stat-num mono"><?= number_format((int) $prorationPreview['net_payable']) ?></div></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_sw_autorenew'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Username</th><th>Plan</th><th>Panel</th><th>Auto-Renew</th><th>Grace Until</th><th></th></tr></thead>
                    <tbody>
                        <?php if (empty($activeInvoices)): ?>
                            <tr><td colspan="6" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach (array_slice($activeInvoices, 0, 25) as $inv): $arOn = !empty($inv['auto_renew']); ?>
                            <tr>
                                <td class="mono"><strong><?= htmlspecialchars((string) $inv['username'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td><?= htmlspecialchars((string) $inv['name_product'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge"><?= htmlspecialchars((string) $inv['Service_location'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><span class="badge <?= $arOn ? 'badge-ok' : '' ?>"><?= $arOn ? htmlspecialchars(panelShopT('ui_enabled'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('ui_disabled'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td class="mono"><?= (int) $inv['grace_until'] > time() ? date('Y-m-d H:i', (int) $inv['grace_until']) : '—' ?></td>
                                <td>
                                    <form method="POST" style="margin:0">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="toggle_inv_autorenew">
                                        <input type="hidden" name="id_invoice" value="<?= htmlspecialchars((string) $inv['id_invoice'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="id_user" value="<?= htmlspecialchars((string) $inv['id_user'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="enable" value="<?= $arOn ? '0' : '1' ?>">
                                        <button type="submit" class="btn btn-ghost btn-sm"><?= $arOn ? htmlspecialchars(panelShopT('ui_disabled'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('ui_enabled'), ENT_QUOTES, 'UTF-8') ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'merge'): ?>
    <div class="two-col">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_merge_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" class="ui-stack">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="merge_accounts">
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_src_user'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="source_id" class="input mono" dir="ltr" required>
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('rt_dst_user'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="target_id" class="input mono" dir="ltr" required>
                    </div>
                    <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('rt_merge_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Merge OTP History</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Source</th><th>Code</th><th>Target</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php if (empty($mergeCodes)): ?>
                            <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($mergeCodes as $mc): ?>
                            <tr>
                                <td class="mono"><?= htmlspecialchars((string) $mc['source_user_id'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $mc['code'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) ($mc['target_user_id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge"><?= htmlspecialchars((string) $mc['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'analytics'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_ch_stats_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <div class="stats" style="margin-bottom:0">
                    <?php foreach ($channelStats as $chName => $st): ?>
                        <div class="stat">
                            <div class="stat-label mono"><?= strtoupper(htmlspecialchars($chName, ENT_QUOTES, 'UTF-8')) ?></div>
                            <div class="stat-num mono"><?= number_format((int) $st['orders']) ?></div>
                            <div class="stat-meta mono"><?= number_format((int) $st['revenue']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_waitlist_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Gateway</th><th>Waiting Users</th><th>Oldest</th></tr></thead>
                        <tbody>
                            <?php if (empty($waitlistRows)): ?>
                                <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($waitlistRows as $wl): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $wl['gateway_key'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td class="mono"><?= (int) $wl['waiting_cnt'] ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) $wl['oldest'], ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_fx_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Order Ref</th><th>Currency</th><th>Rate</th><th>Expires</th></tr></thead>
                        <tbody>
                            <?php if (empty($fxLocks)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($fxLocks as $fx): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $fx['order_ref'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) $fx['currency'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= number_format((float) $fx['rate_toman']) ?></td>
                                    <td class="mono"><?= date('H:i:s', (int) $fx['expires_at']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('rt_splits_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Order</th><th>User</th><th>Wallet Reserved</th><th>Gateway Due</th><th>Time</th><th></th></tr></thead>
                    <tbody>
                        <?php if (empty($pendingSplits)): ?>
                            <tr><td colspan="6" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($pendingSplits as $sp): ?>
                            <tr>
                                <td class="mono"><?= htmlspecialchars((string) $sp['id_order'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $sp['id_user'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= number_format((int) $sp['wallet_reserved']) ?></td>
                                <td class="mono"><?= number_format((int) $sp['price']) ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $sp['time'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form method="POST" style="margin:0">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="release_split">
                                        <input type="hidden" name="id_order" value="<?= htmlspecialchars((string) $sp['id_order'], ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)">Refund</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
