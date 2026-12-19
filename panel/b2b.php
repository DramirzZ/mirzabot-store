<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/TenantContext.php';
require_once __DIR__ . '/../core/ResellerGovernance.php';
require_once __DIR__ . '/../core/WebhookDlq.php';
require_auth();

$validTabs = ['tenants', 'quotas', 'payouts', 'access'];
$tab = (string) ($_GET['tab'] ?? 'tenants');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'tenants';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'add_tenant') {
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($_POST['slug'] ?? '')));
            $brand = trim((string) ($_POST['brand_name'] ?? ''));
            $domain = strtolower(trim((string) ($_POST['custom_domain'] ?? '')));
            $owner = trim((string) ($_POST['owner_user_id'] ?? '0'));
            $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($_POST['accent_color'] ?? '')) ? $_POST['accent_color'] : '#E11D48';
            $comm = max(0.0, min(80.0, (float) ($_POST['commission_pct'] ?? 0)));
            $rawTok = trim((string) ($_POST['bot_token'] ?? ''));
            $encTok = $rawTok !== '' ? tenant_encrypt_token($rawTok, hash('sha256', (string) ($passworddb ?? 'tenant_key'))) : null;
            if ($slug !== '' && $brand !== '') {
                $pdo->prepare("INSERT INTO tenants (slug, owner_user_id, brand_name, custom_domain, accent_color, bot_token_enc, commission_pct, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)")
                    ->execute([$slug, $owner, $brand, $domain !== '' ? $domain : null, $accent, $encTok, $comm]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: b2b.php?tab=tenants');
            exit;
        }

        if ($action === 'del_tenant') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM tenants WHERE id = ? LIMIT 1")->execute([$id]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: b2b.php?tab=tenants');
            exit;
        }

        if ($action === 'save_panel_mult') {
            $pid = (int) ($_POST['panel_id'] ?? 0);
            $mult = max(0.1, min(10.0, (float) ($_POST['traffic_multiplier'] ?? 1.0)));
            if ($pid > 0) {
                $pdo->prepare("UPDATE marzban_panel SET traffic_multiplier = ? WHERE id = ? LIMIT 1")->execute([$mult, $pid]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: b2b.php?tab=quotas');
            exit;
        }

        if ($action === 'save_user_quota') {
            $uid = trim((string) ($_POST['user_id'] ?? ''));
            $quota = max(0.0, (float) ($_POST['monthly_gb_quota'] ?? 0));
            $mult = max(0.1, min(10.0, (float) ($_POST['traffic_multiplier'] ?? 1.0)));
            if ($uid !== '') {
                $pdo->prepare("UPDATE user SET monthly_gb_quota = ?, traffic_multiplier = ? WHERE id = ? LIMIT 1")->execute([$quota, $mult, $uid]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: b2b.php?tab=quotas');
            exit;
        }

        if ($action === 'save_payout_cfg') {
            config_set('setting', 'payout_min_amount', (string) max(10000, (int) ($_POST['payout_min_amount'] ?? 100000)));
            config_set('setting', 'payout_fee_pct', (string) max(0, min(30, (float) ($_POST['payout_fee_pct'] ?? 0))));
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: b2b.php?tab=payouts');
            exit;
        }

        if ($action === 'process_payout') {
            $pid = (int) ($_POST['payout_id'] ?? 0);
            $dec = (string) ($_POST['decision'] ?? 'approved');
            $ref = trim((string) ($_POST['tracking_ref'] ?? ''));
            $res = reseller_process_payout($pdo, $pid, $dec, $ref, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok']) ? panelShopT('bc_saved_ok') : (string) ($res['error'] ?? 'failed'));
            header('Location: b2b.php?tab=payouts');
            exit;
        }

        if ($action === 'save_access_mode') {
            $mode = in_array($_POST['store_access_mode'] ?? 'PUBLIC', ['PUBLIC', 'INVITED', 'PURCHASE_BLOCKED'], true) ? $_POST['store_access_mode'] : 'PUBLIC';
            config_set('setting', 'store_access_mode', $mode);
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: b2b.php?tab=access');
            exit;
        }

        if ($action === 'create_review_account') {
            $res = reseller_create_review_account($pdo, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash('success', "30-Day Review Account Created — User: {$res['username']} | Pass: {$res['password']}");
            header('Location: b2b.php?tab=access');
            exit;
        }

        if ($action === 'replay_dlq') {
            $did = (int) ($_POST['dlq_id'] ?? 0);
            $res = dlq_replay($pdo, $did);
            flash(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok']) ? "DLQ #{$did} replayed (HTTP {$res['http_code']})" : "Replay failed: " . ($res['error'] ?? 'error'));
            header('Location: b2b.php?tab=access');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: b2b.php?tab=' . urlencode($tab));
        exit;
    }
}

$tenants = $panels = $resellers = $payouts = $apps = $dlqRows = [];
if ($tab === 'tenants') {
    try { $tenants = db_fetchAll($pdo, "SELECT id, slug, owner_user_id, brand_name, custom_domain, accent_color, commission_pct, is_active FROM tenants ORDER BY id DESC"); } catch (Throwable $e) {}
}
if ($tab === 'quotas') {
    try { $panels = db_fetchAll($pdo, "SELECT id, name_panel, type, traffic_multiplier FROM marzban_panel ORDER BY id ASC"); } catch (Throwable $e) {}
    try { $resellers = db_fetchAll($pdo, "SELECT id, username, agent, monthly_gb_quota, monthly_gb_used, traffic_multiplier FROM user WHERE agent != 'f' OR monthly_gb_quota > 0 OR traffic_multiplier != 1.00 ORDER BY monthly_gb_quota DESC LIMIT 40"); } catch (Throwable $e) {}
}
if ($tab === 'payouts') {
    try { $payouts = db_fetchAll($pdo, "SELECT * FROM payout_requests ORDER BY id DESC LIMIT 40"); } catch (Throwable $e) {}
    try { $apps = db_fetchAll($pdo, "SELECT * FROM requestagent ORDER BY id DESC LIMIT 25"); } catch (Throwable $e) {}
}
if ($tab === 'access') {
    try { $dlqRows = db_fetchAll($pdo, "SELECT * FROM webhook_dlq ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
}

$pageTitle = panelShopT('b2b_title');
$pageLede = panelShopT('b2b_lede');
$activeNav = 'b2b';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <a href="?tab=tenants" class="bc-tab <?= $tab === 'tenants' ? 'active' : '' ?>"><?= icon('store', 14) ?><span><?= htmlspecialchars(panelShopT('b2b_tab_tenants'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=quotas" class="bc-tab <?= $tab === 'quotas' ? 'active' : '' ?>"><?= icon('server', 14) ?><span><?= htmlspecialchars(panelShopT('b2b_tab_quotas'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=payouts" class="bc-tab <?= $tab === 'payouts' ? 'active' : '' ?>"><?= icon('wallet', 14) ?><span><?= htmlspecialchars(panelShopT('b2b_tab_payouts'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=access" class="bc-tab <?= $tab === 'access' ? 'active' : '' ?>"><?= icon('key', 14) ?><span><?= htmlspecialchars(panelShopT('b2b_tab_access'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<?php if ($tab === 'tenants'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title">Add White-Label Reseller Tenant</div></div>
            <div class="card-body">
                <form method="POST" class="bc-grid">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_tenant">
                    <div class="field"><label>Brand Name</label><input type="text" name="brand_name" class="input" required></div>
                    <div class="field"><label>Slug (webhook ?tenant=...)</label><input type="text" name="slug" class="input mono" dir="ltr" placeholder="partner1" required></div>
                    <div class="field"><label>Custom Domain (optional)</label><input type="text" name="custom_domain" class="input mono" dir="ltr" placeholder="shop.partner.com"></div>
                    <div class="field"><label>Owner Telegram ID</label><input type="text" name="owner_user_id" class="input mono" dir="ltr" value="0"></div>
                    <div class="field"><label>Bot Token (AES-GCM encrypted)</label><input type="password" name="bot_token" class="input mono" dir="ltr" placeholder="123456:ABC..." autocomplete="new-password"></div>
                    <div class="field"><label>Accent Color</label><input type="color" name="accent_color" value="#E11D48" class="input" style="height:38px;padding:3px"></div>
                    <div class="field"><label>Commission (%)</label><input type="number" step="0.5" min="0" max="80" name="commission_pct" value="10" class="input mono" dir="ltr"></div>
                    <div style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Brand</th><th>Slug</th><th>Custom Domain</th><th>Commission</th><th></th></tr></thead>
                    <tbody>
                        <?php if (empty($tenants)): ?>
                            <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($tenants as $tn): ?>
                            <tr>
                                <td><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:<?= htmlspecialchars((string) $tn['accent_color'], ENT_QUOTES, 'UTF-8') ?>;margin-inline-end:6px"></span><strong><?= htmlspecialchars((string) $tn['brand_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td class="mono"><?= htmlspecialchars((string) $tn['slug'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) ($tn['custom_domain'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= number_format((float) $tn['commission_pct'], 1) ?>%</td>
                                <td style="text-align:end"><form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="del_tenant"><input type="hidden" name="id" value="<?= (int) $tn['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'quotas'): ?>
    <div class="two-col">
        <div class="card">
            <div class="card-head"><div class="card-title">Per-Panel Traffic Multiplier (e.g. 1.5x VIP)</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Panel</th><th>Type</th><th>Multiplier</th></tr></thead>
                    <tbody>
                        <?php foreach ($panels as $pl): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars((string) $pl['name_panel'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td class="mono"><?= htmlspecialchars((string) $pl['type'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form method="POST" style="display:flex;gap:6px;margin:0">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="save_panel_mult">
                                        <input type="hidden" name="panel_id" value="<?= (int) $pl['id'] ?>">
                                        <input type="number" step="0.1" min="0.1" max="10" name="traffic_multiplier" value="<?= htmlspecialchars((string) ($pl['traffic_multiplier'] ?? '1.00'), ENT_QUOTES, 'UTF-8') ?>" class="input mono" style="width:82px">
                                        <button type="submit" class="btn btn-ghost btn-sm"><?= icon('check', 13) ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Assign Reseller Monthly GB Quota &amp; Multiplier</div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_user_quota">
                    <div class="field" style="flex:1;min-width:120px;margin:0"><label>User ID</label><input type="text" name="user_id" class="input mono" dir="ltr" required></div>
                    <div class="field" style="width:110px;margin:0"><label>Quota (GB)</label><input type="number" step="1" min="0" name="monthly_gb_quota" value="500" class="input mono" dir="ltr"></div>
                    <div class="field" style="width:90px;margin:0"><label>Mult (x)</label><input type="number" step="0.1" min="0.1" max="10" name="traffic_multiplier" value="1.0" class="input mono" dir="ltr"></div>
                    <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>User</th><th>Used / Quota GB</th><th>Mult</th></tr></thead>
                        <tbody>
                            <?php if (empty($resellers)): ?>
                                <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($resellers as $rs): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $rs['id'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= number_format((float) $rs['monthly_gb_used'], 1) ?> / <?= number_format((float) $rs['monthly_gb_quota'], 1) ?> GB</td>
                                    <td class="mono"><?= number_format((float) $rs['traffic_multiplier'], 2) ?>x</td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'payouts'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title">Commission Payout Policy</div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_payout_cfg">
                    <div class="field" style="width:180px;margin:0"><label>Min Payout (Toman)</label><input type="number" name="payout_min_amount" min="10000" value="<?= (int) config_get('setting', 'payout_min_amount', 100000) ?>" class="input mono" dir="ltr"></div>
                    <div class="field" style="width:140px;margin:0"><label>Payout Fee (%)</label><input type="number" step="0.5" min="0" max="30" name="payout_fee_pct" value="<?= htmlspecialchars((string) config_get('setting', 'payout_fee_pct', '0'), ENT_QUOTES, 'UTF-8') ?>" class="input mono" dir="ltr"></div>
                    <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Payout Queue</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>#</th><th>User</th><th>Net / Gross</th><th>Card</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php if (empty($payouts)): ?>
                            <tr><td colspan="6" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($payouts as $po): ?>
                            <tr>
                                <td class="mono">#<?= (int) $po['id'] ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $po['user_id'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= number_format((int) $po['net_toman']) ?> <small style="color:var(--mute)">(<?= number_format((int) $po['amount_toman']) ?>)</small></td>
                                <td class="mono"><?= htmlspecialchars((string) $po['destination_card'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge <?= $po['status'] === 'approved' ? 'badge-ok' : ($po['status'] === 'rejected' ? 'badge-no' : 'badge-warn') ?>"><?= htmlspecialchars((string) $po['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <?php if ($po['status'] === 'pending'): ?>
                                        <form method="POST" style="display:flex;gap:4px;margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="process_payout">
                                            <input type="hidden" name="payout_id" value="<?= (int) $po['id'] ?>">
                                            <input type="text" name="tracking_ref" class="input mono" style="width:110px" placeholder="Ref #">
                                            <button type="submit" name="decision" value="approved" class="btn btn-primary btn-sm">Approve</button>
                                            <button type="submit" name="decision" value="rejected" class="btn btn-ghost btn-sm" style="color:var(--no)">Reject</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="mono"><?= htmlspecialchars((string) ($po['tracking_ref'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'access'):
    $curMode = strtoupper((string) config_get('setting', 'store_access_mode', 'PUBLIC'));
?>
    <div class="ui-stack">
        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title">Store Access Mode</div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="save_access_mode">
                        <div class="field" style="flex:1;min-width:200px;margin:0">
                            <label>Active Mode</label>
                            <select name="store_access_mode" class="select">
                                <option value="PUBLIC" <?= $curMode === 'PUBLIC' ? 'selected' : '' ?>>PUBLIC (Open Store)</option>
                                <option value="INVITED" <?= $curMode === 'INVITED' ? 'selected' : '' ?>>INVITED (Referral / Campaign Link Only)</option>
                                <option value="PURCHASE_BLOCKED" <?= $curMode === 'PURCHASE_BLOCKED' ? 'selected' : '' ?>>PURCHASE_BLOCKED (Browse Only)</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title">30-Day Gateway Review Account (Site Review)</div></div>
                <div class="card-body">
                    <p style="font-size:.8rem;color:var(--mute);margin:0 0 12px">Generate a temporary read-only panel account for bank / PSP compliance reviewers (auto-scoped via RBAC). API Sandbox header: <code>X-Sandbox: 1</code>.</p>
                    <form method="POST" style="margin:0">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="create_review_account">
                        <button type="submit" class="btn btn-primary btn-sm">Generate 30-Day Review Account</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Webhook Dead-Letter Queue (DLQ Inspector &amp; Replay)</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>#</th><th>Event</th><th>Target URL</th><th>HTTP / Error</th><th>Attempts</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        <?php if (empty($dlqRows)): ?>
                            <tr><td colspan="7" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($dlqRows as $dl): ?>
                            <tr>
                                <td class="mono">#<?= (int) $dl['id'] ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $dl['event_type'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono" style="font-size:.74rem"><?= htmlspecialchars((string) $dl['target_url'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono" style="font-size:.74rem"><?= (int) $dl['last_http_code'] ?> <?= htmlspecialchars((string) ($dl['last_error'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= (int) $dl['attempts'] ?></td>
                                <td><span class="badge <?= $dl['status'] === 'replayed' ? 'badge-ok' : 'badge-no' ?>"><?= htmlspecialchars((string) $dl['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <form method="POST" style="margin:0">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="replay_dlq">
                                        <input type="hidden" name="dlq_id" value="<?= (int) $dl['id'] ?>">
                                        <button type="submit" class="btn btn-ghost btn-sm">Replay</button>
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
