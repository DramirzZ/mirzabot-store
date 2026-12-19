<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$tab = $_GET['tab'] ?? 'shop';
if (!in_array($tab, ['shop', 'pay', 'channels', 'cron'], true)) {
    $tab = 'shop';
}

$safeAudit = static function (string $action, string $targetType, string $targetId = '', array $meta = []) use ($pdo): void {
    try {
        require_once __DIR__ . '/../shop/features.php';
        $adminUser = (string) ($_SESSION['admin_user'] ?? 'admin');
        panel_audit_log($pdo, $adminUser, $action, $targetType, $targetId, $meta);
    } catch (Throwable $e) {
    }
};

$shopFields = [
    ['key' => 'statusdirectpabuy', 'type' => 'text', 'lbl' => 'bc_f_directbuy'],
    ['key' => 'statusdisorder', 'type' => 'text', 'lbl' => 'bc_f_disorder'],
    ['key' => 'statusextra', 'type' => 'text', 'lbl' => 'bc_f_extra'],
    ['key' => 'statustimeextra', 'type' => 'text', 'lbl' => 'bc_f_timeextra'],
    ['key' => 'statuschangeservice', 'type' => 'text', 'lbl' => 'bc_f_changeservice'],
    ['key' => 'statusshowprice', 'type' => 'text', 'lbl' => 'bc_f_showprice'],
    ['key' => 'backserviecstatus', 'type' => 'text', 'lbl' => 'bc_f_backservice'],
    ['key' => 'configshow', 'type' => 'text', 'lbl' => 'bc_f_configshow'],
    ['key' => 'minbalancebuybulk', 'type' => 'number', 'lbl' => 'bc_f_minbulk'],
    ['key' => 'chashbackextend_agent', 'type' => 'number', 'lbl' => 'bc_f_agentcb'],
];

$payFields = [
    ['key' => 'minbalance', 'type' => 'number', 'secret' => false, 'lbl' => 'bc_p_minbal'],
    ['key' => 'maxbalance', 'type' => 'number', 'secret' => false, 'lbl' => 'bc_p_maxbal'],
    ['key' => 'chashbackcart', 'type' => 'number', 'secret' => false, 'lbl' => 'bc_p_cartcb'],
    ['key' => 'autoconfirmcart', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_autocart'],
    ['key' => 'CartDirect', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_cartdirect'],
    ['key' => 'Cartstatuspv', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_cartpv'],
    ['key' => 'checkpaycartfirst', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_firstcart'],
    ['key' => 'tetrapay_sandbox', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_tetrasandbox'],
    ['key' => 'walletaddress', 'type' => 'text', 'secret' => false, 'lbl' => 'bc_p_walletaddr'],
    ['key' => 'merchant_zarinpal', 'type' => 'text', 'secret' => true, 'lbl' => 'bc_p_zarinpal'],
    ['key' => 'merchant_id_aqayepardakht', 'type' => 'text', 'secret' => true, 'lbl' => 'bc_p_aqaye'],
    ['key' => 'marchent_tronseller', 'type' => 'text', 'secret' => true, 'lbl' => 'bc_p_tronseller'],
    ['key' => 'tetrapay_api_key', 'type' => 'text', 'secret' => true, 'lbl' => 'bc_p_tetrakey'],
    ['key' => 'tetrapay_webhook_secret', 'type' => 'text', 'secret' => true, 'lbl' => 'bc_p_tetrasecret'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_shop') {
            $updated = [];
            foreach ($shopFields as $f) {
                $k = $f['key'];
                if (array_key_exists($k, $_POST)) {
                    $val = trim((string) $_POST[$k]);
                    config_set('shop', $k, $val);
                    $updated[] = $k;
                }
            }
            $safeAudit('bot_control_shop', 'config', 'shop', ['keys' => $updated]);
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=shop');
            exit;
        }

        if ($action === 'save_pay') {
            $updated = [];
            foreach ($payFields as $f) {
                $k = $f['key'];
                if (!array_key_exists($k, $_POST)) {
                    continue;
                }
                $val = trim((string) $_POST[$k]);
                if (!empty($f['secret']) && $val === '') {
                    continue;
                }
                config_set('pay', $k, $val);
                $updated[] = $k;
            }
            $safeAudit('bot_control_pay', 'config', 'pay', ['keys' => $updated]);
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=pay');
            exit;
        }

        if ($action === 'add_channel') {
            $link = trim((string) ($_POST['link'] ?? ''));
            $remark = trim((string) ($_POST['remark'] ?? ''));
            $linkjoin = trim((string) ($_POST['linkjoin'] ?? ''));
            if ($link !== '') {
                $stmt = $pdo->prepare("INSERT INTO channels (link, remark, linkjoin) VALUES (?, ?, ?)");
                $stmt->execute([$link, $remark, $linkjoin]);
                $safeAudit('channel_add', 'channels', $link);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=channels');
            exit;
        }

        if ($action === 'delete_channel') {
            $link = trim((string) ($_POST['link'] ?? ''));
            if ($link !== '') {
                $stmt = $pdo->prepare("DELETE FROM channels WHERE link = ? LIMIT 1");
                $stmt->execute([$link]);
                $safeAudit('channel_delete', 'channels', $link);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=channels');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: bot_control.php?tab=' . urlencode($tab));
        exit;
    }
}

$channels = [];
if ($tab === 'channels') {
    try {
        $channels = db_fetchAll($pdo, "SELECT link, remark, linkjoin FROM channels ORDER BY link ASC");
    } catch (Throwable $e) {
        $channels = [];
    }
}

$cronJobs = [];
if ($tab === 'cron' && is_file(__DIR__ . '/../cronbot/jobs.php')) {
    require_once __DIR__ . '/../cronbot/jobs.php';
    if (function_exists('mirza_cron_jobs')) {
        $cronJobs = mirza_cron_jobs();
    }
}

$pageTitle = panelShopT('bc_title');
$pageLede = panelShopT('bc_lede');
$activeNav = 'bot_control';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <?php foreach (['shop' => 'bc_tab_shop', 'pay' => 'bc_tab_pay', 'channels' => 'bc_tab_channels', 'cron' => 'bc_tab_cron'] as $tk => $tl): ?>
        <a href="?tab=<?= $tk ?>" class="bc-tab <?= $tab === $tk ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT($tl), ENT_QUOTES, 'UTF-8') ?></a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'shop'): ?>
    <div class="card">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_shop">
                <div class="bc-grid">
                    <?php foreach ($shopFields as $f):
                        $val = '';
                        try { $val = (string) (config_get('shop', $f['key'], '') ?? ''); } catch (Throwable $e) {}
                        $lbl = panelShopT($f['lbl']) . ' (' . $f['key'] . ')';
                    ?>
                        <div class="field">
                            <label for="sf_<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?></label>
                            <input id="sf_<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>" name="<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>" type="<?= $f['type'] === 'number' ? 'number' : 'text' ?>" class="input mono" value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:16px">
                    <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>
<?php elseif ($tab === 'pay'): ?>
    <div class="card">
        <div class="card-body">
            <p style="margin:0 0 14px;font-size:12.5px;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_secret_hint'), ENT_QUOTES, 'UTF-8') ?></p>
            <form method="POST">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_pay">
                <div class="bc-grid">
                    <?php foreach ($payFields as $f):
                        $val = '';
                        try { $val = (string) (config_get('pay', $f['key'], '') ?? ''); } catch (Throwable $e) {}
                        $isSecret = !empty($f['secret']);
                        $lbl = panelShopT($f['lbl']) . ' (' . $f['key'] . ')';
                    ?>
                        <div class="field">
                            <label for="pf_<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($isSecret && $val !== ''): ?>
                                    <span class="badge badge-ok" style="margin-inline-start:6px"><?= htmlspecialchars(panelShopT('bc_configured'), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endif; ?>
                            </label>
                            <input id="pf_<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>" name="<?= htmlspecialchars($f['key'], ENT_QUOTES, 'UTF-8') ?>"
                                type="<?= $isSecret ? 'password' : ($f['type'] === 'number' ? 'number' : 'text') ?>"
                                class="input mono"
                                placeholder="<?= $isSecret && $val !== '' ? '••••••••' : '' ?>"
                                value="<?= $isSecret ? '' : htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:16px">
                    <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>
<?php elseif ($tab === 'channels'): ?>
    <div class="card">
        <div class="card-body">
            <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:18px">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add_channel">
                <div class="field" style="flex:1;min-width:180px;margin:0">
                    <label><?= htmlspecialchars(panelShopT('bc_ch_link'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="link" class="input mono" placeholder="@mychannel" required>
                </div>
                <div class="field" style="flex:1;min-width:160px;margin:0">
                    <label><?= htmlspecialchars(panelShopT('bc_ch_remark'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="remark" class="input" placeholder="Official Channel">
                </div>
                <div class="field" style="flex:1;min-width:180px;margin:0">
                    <label><?= htmlspecialchars(panelShopT('bc_ch_join'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="linkjoin" class="input mono" placeholder="https://t.me/...">
                </div>
                <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
            </form>

            <div class="tbl-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars(panelShopT('bc_ch_link'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_ch_remark'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_ch_join'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th style="width:90px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($channels)): ?>
                            <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: ?>
                            <?php foreach ($channels as $ch): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) ($ch['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) ($ch['remark'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) ($ch['linkjoin'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form method="POST" style="margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_channel">
                                            <input type="hidden" name="link" value="<?= htmlspecialchars((string) ($ch['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php elseif ($tab === 'cron'): ?>
    <div class="card">
        <div class="card-body">
            <div class="tbl-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars(panelShopT('bc_job'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_schedule'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_desc'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($cronJobs)): ?>
                            <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: ?>
                            <?php foreach ($cronJobs as $j): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) ($j['job'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td class="mono"><span class="badge"><?= htmlspecialchars((string) ($j['schedule'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><?= htmlspecialchars((string) ($j['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
