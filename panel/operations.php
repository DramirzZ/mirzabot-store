<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/OpsService.php';
require_once __DIR__ . '/../core/BroadcastEngine.php';
require_auth();

$validTabs = ['broadcast', 'support', 'status'];
$tab = (string) ($_GET['tab'] ?? 'broadcast');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'broadcast';
}

$triageResult = null;
$triageUid = trim((string) ($_GET['triage_uid'] ?? $_POST['triage_uid'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_bcast') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $msg = trim((string) ($_POST['message_html'] ?? ''));
            $seg = [];
            if (!empty($_POST['seg_lang'])) $seg['lang'] = (string) $_POST['seg_lang'];
            if (!empty($_POST['seg_panel'])) $seg['panel'] = (string) $_POST['seg_panel'];
            if (!empty($_POST['seg_campaign'])) $seg['campaign_slug'] = (string) $_POST['seg_campaign'];
            if (($_POST['seg_sub'] ?? '') === 'active') $seg['has_active_sub'] = true;
            if (($_POST['seg_sub'] ?? '') === 'expired') $seg['expired_only'] = true;
            $delayMin = max(0, (int) ($_POST['delay_min'] ?? 0));
            $schedAt = time() + ($delayMin * 60);
            $res = bcast_create_job($pdo, $title, $msg, $seg, $schedAt, (string) ($_SESSION['admin_user'] ?? 'admin'));
            if (!empty($res['ok'])) {
                flash('success', "Broadcast Job #{$res['job_id']} queued for {$res['total_targets']} users.");
            } else {
                flash('error', (string) ($res['error'] ?? 'failed'));
            }
            header('Location: operations.php?tab=broadcast');
            exit;
        }

        if ($action === 'cancel_bcast') {
            $jid = (int) ($_POST['job_id'] ?? 0);
            if ($jid > 0 && bcast_cancel_job($pdo, $jid)) {
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: operations.php?tab=broadcast');
            exit;
        }

        if ($action === 'retry_bcast') {
            $jid = (int) ($_POST['job_id'] ?? 0);
            $cnt = $jid > 0 ? bcast_retry_failed($pdo, $jid) : 0;
            flash('success', "Re-queued {$cnt} failed deliveries.");
            header('Location: operations.php?tab=broadcast');
            exit;
        }

        if ($action === 'grant_comp') {
            $invId = trim((string) ($_POST['id_invoice'] ?? ''));
            $gb = (float) ($_POST['bonus_gb'] ?? 0);
            $days = (int) ($_POST['bonus_days'] ?? 0);
            $reason = trim((string) ($_POST['reason'] ?? 'Compensation'));
            $res = ops_grant_compensation(
                $pdo,
                $invId,
                $gb,
                $days,
                static function (array $inv, float $addGb, int $addDays): array {
                    require_once __DIR__ . '/../panels.php';
                    $mp = new ManagePanel();
                    $panel = select('marzban_panel', '*', 'name_panel', (string) $inv['Service_location'], 'select');
                    if (!is_array($panel) || empty($panel['code_panel'])) {
                        return ['ok' => false, 'error' => 'panel_not_found'];
                    }
                    if ($addGb > 0) {
                        $r1 = $mp->extra_volume((string) $inv['username'], (string) $panel['code_panel'], $addGb);
                        if (is_array($r1) && isset($r1['status']) && !$r1['status']) {
                            return ['ok' => false, 'error' => (string) ($r1['msg'] ?? 'volume_failed')];
                        }
                    }
                    if ($addDays > 0) {
                        $r2 = $mp->extra_time((string) $inv['username'], (string) $panel['code_panel'], $addDays);
                        if (is_array($r2) && isset($r2['status']) && !$r2['status']) {
                            return ['ok' => false, 'error' => (string) ($r2['msg'] ?? 'time_failed')];
                        }
                    }
                    return ['ok' => true];
                },
                (string) ($_SESSION['admin_user'] ?? 'admin'),
                $reason
            );
            if (!empty($res['ok'])) {
                flash('success', "Compensation applied (+{$gb} GB, +{$days}d).");
            } else {
                flash('error', (string) ($res['error'] ?? 'comp_failed'));
            }
            header('Location: operations.php?tab=support');
            exit;
        }

        if ($action === 'add_macro') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $cat = trim((string) ($_POST['category'] ?? 'general'));
            $body = trim((string) ($_POST['body'] ?? ''));
            if ($title !== '' && $body !== '') {
                $pdo->prepare("INSERT INTO support_macros (title, category, body) VALUES (?, ?, ?)")->execute([$title, $cat, $body]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: operations.php?tab=support');
            exit;
        }

        if ($action === 'delete_macro') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM support_macros WHERE id = ? LIMIT 1")->execute([$id]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: operations.php?tab=support');
            exit;
        }

        if ($action === 'probe_now') {
            $res = ops_probe_panels($pdo);
            flash('success', 'Watchdog probed ' . count($res) . ' active panels.');
            header('Location: operations.php?tab=status');
            exit;
        }

        if ($action === 'save_calendar_reset') {
            $pid = (int) ($_POST['product_id'] ?? 0);
            $day = max(0, min(28, (int) ($_POST['calendar_reset_day'] ?? 0)));
            if ($pid > 0) {
                $pdo->prepare("UPDATE product SET calendar_reset_day = ? WHERE id = ? LIMIT 1")->execute([$day, $pid]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: operations.php?tab=status');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: operations.php?tab=' . urlencode($tab));
        exit;
    }
}

if ($tab === 'support' && $triageUid !== '') {
    $triageResult = ops_triage_user($pdo, $triageUid, $panelLang);
}

$bcastJobs = $panelsList = $campaignsList = [];
if ($tab === 'broadcast') {
    try { $bcastJobs = db_fetchAll($pdo, "SELECT * FROM broadcast_jobs ORDER BY id DESC LIMIT 25"); } catch (Throwable $e) {}
    try { $panelsList = db_fetchAll($pdo, "SELECT name_panel FROM marzban_panel ORDER BY name_panel ASC"); } catch (Throwable $e) {}
    try { $campaignsList = db_fetchAll($pdo, "SELECT slug, name FROM ad_campaigns ORDER BY id DESC"); } catch (Throwable $e) {}
}

$activeInvoices = $macrosList = [];
if ($tab === 'support') {
    try { $activeInvoices = db_fetchAll($pdo, "SELECT id_invoice, id_user, username, Service_location, name_product FROM invoice WHERE Status IN ('active','sendedwarn') ORDER BY time_sell DESC LIMIT 60"); } catch (Throwable $e) {}
    try { $macrosList = db_fetchAll($pdo, "SELECT * FROM support_macros ORDER BY id DESC LIMIT 40"); } catch (Throwable $e) {}
}

$statusSummary = $productsCal = [];
if ($tab === 'status') {
    try { $statusSummary = ops_get_status_summary($pdo, 30); } catch (Throwable $e) {}
    try { $productsCal = db_fetchAll($pdo, "SELECT id, name_product, Location, Volume_constraint, Service_time, calendar_reset_day FROM product ORDER BY id DESC LIMIT 60"); } catch (Throwable $e) {}
}

$pageTitle = panelShopT('op_title');
$pageLede = panelShopT('op_lede');
$activeNav = 'operations';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <a href="?tab=broadcast" class="bc-tab <?= $tab === 'broadcast' ? 'active' : '' ?>"><?= icon('edit', 14) ?><span><?= htmlspecialchars(panelShopT('op_tab_broadcast'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=support" class="bc-tab <?= $tab === 'support' ? 'active' : '' ?>"><?= icon('heart', 14) ?><span><?= htmlspecialchars(panelShopT('op_tab_support'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=status" class="bc-tab <?= $tab === 'status' ? 'active' : '' ?>"><?= icon('server', 14) ?><span><?= htmlspecialchars(panelShopT('op_tab_status'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<?php if ($tab === 'broadcast'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('op_bcast_new'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" class="ui-stack">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="create_bcast">
                    <div class="bc-grid">
                        <div class="field"><label>Title</label><input type="text" name="title" class="input" required></div>
                        <div class="field">
                            <label>Subscription Filter</label>
                            <select name="seg_sub" class="select">
                                <option value="">All Users</option>
                                <option value="active">Active Subscribers Only</option>
                                <option value="expired">Expired / Depleted Only</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Language</label>
                            <select name="seg_lang" class="select">
                                <option value="">All</option>
                                <?php foreach (['fa','en','ar','ru','zh'] as $lc): ?><option value="<?= $lc ?>"><?= strtoupper($lc) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Panel</label>
                            <select name="seg_panel" class="select">
                                <option value="">All</option>
                                <?php foreach ($panelsList as $pl): ?><option value="<?= htmlspecialchars((string) $pl['name_panel'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $pl['name_panel'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Campaign</label>
                            <select name="seg_campaign" class="select">
                                <option value="">All</option>
                                <?php foreach ($campaignsList as $cm): ?><option value="<?= htmlspecialchars((string) $cm['slug'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $cm['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field"><label>Schedule Delay (min, 0=now)</label><input type="number" name="delay_min" min="0" value="0" class="input mono" dir="ltr"></div>
                    </div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_bcast_msg'), ENT_QUOTES, 'UTF-8') ?></label><textarea name="message_html" rows="4" class="textarea" required></textarea></div>
                    <div><button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_bcast_send'), ENT_QUOTES, 'UTF-8') ?></button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>#</th><th>Title</th><th>Status</th><th>Progress</th><th>Failed</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (empty($bcastJobs)): ?>
                            <tr><td colspan="6" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($bcastJobs as $bj): ?>
                            <tr>
                                <td class="mono">#<?= (int) $bj['id'] ?></td>
                                <td><strong><?= htmlspecialchars((string) $bj['title'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td><span class="badge <?= ($bj['status'] ?? '') === 'completed' ? 'badge-ok' : (($bj['status'] ?? '') === 'cancelled' ? 'badge-no' : 'badge-warn') ?>"><?= htmlspecialchars((string) $bj['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td class="mono"><?= (int) $bj['sent_count'] ?> / <?= (int) $bj['total_targets'] ?></td>
                                <td class="mono"><?= (int) $bj['failed_count'] ?></td>
                                <td style="display:flex;gap:6px">
                                    <?php if (in_array($bj['status'], ['scheduled','running'], true)): ?>
                                        <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="cancel_bcast"><input type="hidden" name="job_id" value="<?= (int) $bj['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('op_bcast_cancel'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                    <?php endif; ?>
                                    <?php if ((int) $bj['failed_count'] > 0): ?>
                                        <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="retry_bcast"><input type="hidden" name="job_id" value="<?= (int) $bj['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm"><?= htmlspecialchars(panelShopT('op_bcast_retry'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'support'): ?>
    <div class="ui-stack">
        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('op_triage_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="GET" style="display:flex;gap:8px;margin-bottom:14px">
                        <input type="hidden" name="tab" value="support">
                        <input type="text" name="triage_uid" class="input mono" dir="ltr" placeholder="Telegram User ID" value="<?= htmlspecialchars($triageUid, ENT_QUOTES, 'UTF-8') ?>" required>
                        <button type="submit" class="btn btn-primary"><?= icon('search', 14) ?></button>
                    </form>
                    <?php if (is_array($triageResult)): ?>
                        <div style="display:flex;flex-direction:column;gap:8px">
                            <?php foreach ($triageResult['findings'] as $f): ?>
                                <div style="padding:10px 12px;border-radius:8px;background:var(--sf2);border:1px solid var(--bd);font-size:.82rem">
                                    <span class="badge <?= $f['severity'] === 'ok' ? 'badge-ok' : ($f['severity'] === 'high' ? 'badge-no' : 'badge-warn') ?>"><?= htmlspecialchars($f['code'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span style="margin-inline-start:6px"><?= htmlspecialchars($f['msg'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('op_comp_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="POST" class="ui-stack">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="grant_comp">
                        <div class="field">
                            <label><?= htmlspecialchars(panelShopT('rt_select_inv'), ENT_QUOTES, 'UTF-8') ?></label>
                            <select name="id_invoice" class="select" required>
                                <?php foreach ($activeInvoices as $inv): ?>
                                    <option value="<?= htmlspecialchars((string) $inv['id_invoice'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $inv['username'] . ' · ' . $inv['Service_location'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="display:flex;gap:10px">
                            <div class="field" style="flex:1"><label>Bonus GB</label><input type="number" step="0.5" min="0" name="bonus_gb" value="2" class="input mono" dir="ltr"></div>
                            <div class="field" style="flex:1"><label>Bonus Days</label><input type="number" min="0" name="bonus_days" value="1" class="input mono" dir="ltr"></div>
                        </div>
                        <div class="field"><label>Reason</label><input type="text" name="reason" class="input" value="Network outage compensation"></div>
                        <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Apply Compensation</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('op_macro_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_macro">
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <input type="text" name="title" class="input" style="flex:1;min-width:160px" placeholder="Macro Title" required>
                        <input type="text" name="category" class="input" style="width:140px" value="support">
                    </div>
                    <textarea name="body" rows="2" class="textarea" placeholder="Canned response body..." required></textarea>
                    <button type="submit" class="btn btn-primary btn-sm" style="align-self:flex-start"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <tbody>
                            <?php if (empty($macrosList)): ?>
                                <tr><td style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($macrosList as $m): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string) $m['title'], ENT_QUOTES, 'UTF-8') ?></strong><div style="font-size:.78rem;color:var(--mute)"><?= htmlspecialchars((string) $m['body'], ENT_QUOTES, 'UTF-8') ?></div></td>
                                    <td style="text-align:end;white-space:nowrap">
                                        <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete_macro"><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'status'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('op_tab_status'), ENT_QUOTES, 'UTF-8') ?></div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a href="../status.php?lang=<?= urlencode($panelLang) ?>" target="_blank" class="btn btn-ghost btn-sm"><?= htmlspecialchars(panelShopT('op_status_btn'), ENT_QUOTES, 'UTF-8') ?></a>
                    <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="probe_now"><button type="submit" class="btn btn-primary btn-sm"><?= htmlspecialchars(panelShopT('op_probe_now'), ENT_QUOTES, 'UTF-8') ?></button></form>
                </div>
            </div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Panel</th><th>Type</th><th>Status</th><th>Avg Latency</th><th>30d Uptime</th></tr></thead>
                    <tbody>
                        <?php if (empty($statusSummary)): ?>
                            <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($statusSummary as $s): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['panel_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td class="mono"><?= htmlspecialchars($s['type'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge <?= $s['status'] === 'up' ? 'badge-ok' : ($s['status'] === 'down' ? 'badge-no' : 'badge-warn') ?>"><?= htmlspecialchars($s['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td class="mono"><?= (int) $s['avg_ms'] ?> ms</td>
                                <td class="mono"><?= number_format((float) $s['uptime_pct'], 2) ?>%</td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('op_cal_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Plan</th><th>Panel</th><th>GB / Days</th><th>Calendar Reset Day</th></tr></thead>
                    <tbody>
                        <?php foreach ($productsCal as $pc): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars((string) $pc['name_product'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td class="mono"><?= htmlspecialchars((string) $pc['Location'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) $pc['Volume_constraint'], ENT_QUOTES, 'UTF-8') ?> GB / <?= (int) $pc['Service_time'] ?>d</td>
                                <td>
                                    <form method="POST" style="display:flex;gap:6px;align-items:center;margin:0">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="save_calendar_reset">
                                        <input type="hidden" name="product_id" value="<?= (int) $pc['id'] ?>">
                                        <input type="number" name="calendar_reset_day" min="0" max="28" value="<?= (int) ($pc['calendar_reset_day'] ?? 0) ?>" class="input mono" style="width:78px">
                                        <button type="submit" class="btn btn-ghost btn-sm"><?= icon('check', 13) ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
