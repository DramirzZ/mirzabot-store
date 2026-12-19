<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/Rbac.php';
require_once __DIR__ . '/../core/SecurityAuth.php';
require_once __DIR__ . '/../core/DeviceGuard.php';
require_once __DIR__ . '/../core/CloudBackup.php';
require_once __DIR__ . '/../core/ApiTokenGuard.php';
require_auth();

$validTabs = ['rbac', 'auth', 'devices', 'cloud', 'tokens'];
$tab = (string) ($_GET['tab'] ?? 'rbac');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'rbac';
}

$myIp = security_client_ip();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_rbac') {
            $targetUser = trim((string) ($_POST['target_admin'] ?? ''));
            if ($targetUser !== '') {
                foreach (rbac_resources() as $res) {
                    $sc = (string) ($_POST['perm_' . $res] ?? 'none');
                    rbac_set($pdo, $targetUser, $res, $sc);
                }
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: security.php?tab=rbac&admin=' . urlencode($targetUser));
            exit;
        }

        if ($action === 'save_auth_cfg') {
            config_set('setting', 'login_alerts_enabled', !empty($_POST['login_alerts_enabled']) ? '1' : '0');
            $wantAllow = !empty($_POST['ip_allowlist_enabled']);
            if ($wantAllow) {
                $rows = $pdo->query("SELECT cidr FROM admin_ip_allowlist")->fetchAll(PDO::FETCH_COLUMN);
                $matchedSelf = ($myIp === '127.0.0.1' || $myIp === '::1');
                foreach ($rows as $c) {
                    if (security_ip_in_cidr($myIp, (string) $c)) {
                        $matchedSelf = true;
                        break;
                    }
                }
                if (!$matchedSelf) {
                    flash('error', "Safety guard: add your current IP ({$myIp}) to the allowlist before enabling IP restriction.");
                    header('Location: security.php?tab=auth');
                    exit;
                }
            }
            config_set('setting', 'ip_allowlist_enabled', $wantAllow ? '1' : '0');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: security.php?tab=auth');
            exit;
        }

        if ($action === 'add_cidr') {
            $cidr = trim((string) ($_POST['cidr'] ?? ''));
            $label = trim((string) ($_POST['label'] ?? ''));
            if ($cidr !== '') {
                $pdo->prepare("INSERT IGNORE INTO admin_ip_allowlist (cidr, label) VALUES (?, ?)")->execute([$cidr, $label]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: security.php?tab=auth');
            exit;
        }

        if ($action === 'del_cidr') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM admin_ip_allowlist WHERE id = ? LIMIT 1")->execute([$id]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: security.php?tab=auth');
            exit;
        }

        if ($action === 'save_device_guard') {
            config_set('setting', 'device_guard_enabled', !empty($_POST['device_guard_enabled']) ? '1' : '0');
            config_set('setting', 'device_guard_max_devices', (string) max(1, min(20, (int) ($_POST['device_guard_max_devices'] ?? 3))));
            $pol = in_array($_POST['device_guard_policy'] ?? 'warn_admin', ['warn_admin', 'warn_user', 'suspend'], true) ? $_POST['device_guard_policy'] : 'warn_admin';
            config_set('setting', 'device_guard_policy', $pol);
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: security.php?tab=devices');
            exit;
        }

        if ($action === 'save_cloud_cfg') {
            foreach (['cloud_s3_endpoint', 'cloud_s3_bucket', 'cloud_s3_region', 'cloud_s3_access_key'] as $ck) {
                config_set('setting', $ck, trim((string) ($_POST[$ck] ?? '')));
            }
            foreach (['cloud_s3_secret_key', 'cloud_backup_passphrase'] as $sk) {
                $sv = trim((string) ($_POST[$sk] ?? ''));
                if ($sv !== '') {
                    config_set('setting', $sk, $sv);
                }
            }
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: security.php?tab=cloud');
            exit;
        }

        if ($action === 'run_cloud_backup') {
            $groups = array_values(array_intersect(array_keys(cloud_table_groups()), (array) ($_POST['groups'] ?? ['vpn', 'shop', 'finance', 'config', 'users'])));
            if (empty($groups)) $groups = ['config'];
            $pass = trim((string) config_get('setting', 'cloud_backup_passphrase', ''));
            if ($pass === '') {
                $pass = hash('sha256', (string) ($passworddb ?? 'default_key'));
            }
            $rawGz = cloud_selective_export_json($pdo, $groups);
            $encBlob = cloud_encrypt_blob($rawGz, $pass);
            $decCheck = cloud_decrypt_blob($encBlob, $pass);
            $verified = ($decCheck !== null && hash_equals(hash('sha256', $rawGz), hash('sha256', $decCheck))) ? 1 : 0;
            $fname = 'backup_' . date('Ymd_His') . '_' . implode('-', $groups) . '.mbk';
            $sha = hash('sha256', $encBlob);

            $endpoint = trim((string) config_get('setting', 'cloud_s3_endpoint', ''));
            $bucket = trim((string) config_get('setting', 'cloud_s3_bucket', ''));
            $ak = trim((string) config_get('setting', 'cloud_s3_access_key', ''));
            $sk = trim((string) config_get('setting', 'cloud_s3_secret_key', ''));
            $region = trim((string) config_get('setting', 'cloud_s3_region', 'auto')) ?: 'auto';

            if ($endpoint !== '' && $bucket !== '' && $ak !== '' && $sk !== '') {
                $up = cloud_s3_put_object($endpoint, $bucket, $fname, $encBlob, $ak, $sk, $region);
                $status = !empty($up['ok']) ? 'ok' : 'failed';
                $detail = !empty($up['ok']) ? 'Uploaded to S3/R2' : (string) ($up['error'] ?? 'upload_error');
                $dest = 'r2_s3';
            } else {
                $dir = __DIR__ . '/../storage/backups';
                if (!is_dir($dir)) @mkdir($dir, 0750, true);
                @file_put_contents($dir . '/' . $fname, $encBlob);
                $status = 'ok';
                $detail = 'Saved locally (encrypted AES-256-GCM)';
                $dest = 'local';
            }

            $pdo->prepare("INSERT INTO cloud_backup_runs (destination, filename, size_bytes, sha256_hex, encrypted, verified, status, detail) VALUES (?, ?, ?, ?, 1, ?, ?, ?)")
                ->execute([$dest, $fname, strlen($encBlob), $sha, $verified, $status, $detail]);
            flash($status === 'ok' ? 'success' : 'error', "{$detail} · SHA256: " . substr($sha, 0, 12) . "… (Verified=" . ($verified ? 'YES' : 'NO') . ")");
            header('Location: security.php?tab=cloud');
            exit;
        }

        if ($action === 'rotate_api_key') {
            $kid = (int) ($_POST['key_id'] ?? 0);
            $ttl = max(0, min(3650, (int) ($_POST['ttl_days'] ?? 90)));
            $res = api_token_rotate($pdo, $kid, $ttl);
            if (!empty($res['ok'])) {
                flash('success', 'New Rotated Key (copy now): ' . $res['raw_key']);
            } else {
                flash('error', (string) ($res['error'] ?? 'rotate_failed'));
            }
            header('Location: security.php?tab=tokens');
            exit;
        }

        if ($action === 'add_blacklist') {
            $ident = trim((string) ($_POST['identifier'] ?? ''));
            $type = in_array($_POST['id_type'] ?? 'telegram_id', ['telegram_id', 'ip', 'username'], true) ? $_POST['id_type'] : 'telegram_id';
            $reason = trim((string) ($_POST['reason'] ?? 'manual'));
            if ($ident !== '') {
                $pdo->prepare("INSERT IGNORE INTO shared_blacklist (identifier, id_type, source, reason) VALUES (?, ?, 'manual', ?)")
                    ->execute([$ident, $type, $reason]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: security.php?tab=tokens');
            exit;
        }

        if ($action === 'del_blacklist') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM shared_blacklist WHERE id = ? LIMIT 1")->execute([$id]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: security.php?tab=tokens');
            exit;
        }

        if ($action === 'sync_blacklist') {
            $url = trim((string) ($_POST['feed_url'] ?? ''));
            $res = blacklist_sync_feed($pdo, $url, 'remote_feed');
            if (!empty($res['ok'])) {
                flash('success', "Blacklist synced: {$res['added']} new entries added (parsed {$res['total_parsed']}).");
            } else {
                flash('error', (string) ($res['error'] ?? 'sync_failed'));
            }
            header('Location: security.php?tab=tokens');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: security.php?tab=' . urlencode($tab));
        exit;
    }
}

$admins = $allowRows = $passkeys = $devEvents = $cloudRuns = $apiKeys = $blRows = [];
$selAdmin = trim((string) ($_GET['admin'] ?? ($_SESSION['admin_user'] ?? 'admin')));
if ($tab === 'rbac') {
    try { $admins = db_fetchAll($pdo, "SELECT username, rule FROM admin ORDER BY username ASC"); } catch (Throwable $e) {}
}
if ($tab === 'auth') {
    try { $allowRows = db_fetchAll($pdo, "SELECT * FROM admin_ip_allowlist ORDER BY id DESC"); } catch (Throwable $e) {}
    try { $passkeys = db_fetchAll($pdo, "SELECT id, username, label, last_used_at, created_at FROM admin_passkeys ORDER BY id DESC"); } catch (Throwable $e) {}
}
if ($tab === 'devices') {
    try { $devEvents = db_fetchAll($pdo, "SELECT * FROM device_guard_events ORDER BY id DESC LIMIT 40"); } catch (Throwable $e) {}
}
if ($tab === 'cloud') {
    try { $cloudRuns = db_fetchAll($pdo, "SELECT * FROM cloud_backup_runs ORDER BY id DESC LIMIT 25"); } catch (Throwable $e) {}
}
if ($tab === 'tokens') {
    try { $apiKeys = db_fetchAll($pdo, "SELECT id, user_id, label, key_prefix, is_active, scopes, expires_at FROM shop_api_keys ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
    try { $blRows = db_fetchAll($pdo, "SELECT * FROM shared_blacklist ORDER BY id DESC LIMIT 40"); } catch (Throwable $e) {}
}

$pageTitle = panelShopT('sec_title');
$pageLede = panelShopT('sec_lede');
$activeNav = 'security';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <a href="?tab=rbac" class="bc-tab <?= $tab === 'rbac' ? 'active' : '' ?>"><?= icon('users', 14) ?><span><?= htmlspecialchars(panelShopT('sec_tab_rbac'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=auth" class="bc-tab <?= $tab === 'auth' ? 'active' : '' ?>"><?= icon('key', 14) ?><span><?= htmlspecialchars(panelShopT('sec_tab_auth'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=devices" class="bc-tab <?= $tab === 'devices' ? 'active' : '' ?>"><?= icon('server', 14) ?><span><?= htmlspecialchars(panelShopT('sec_tab_devices'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=cloud" class="bc-tab <?= $tab === 'cloud' ? 'active' : '' ?>"><?= icon('layers', 14) ?><span><?= htmlspecialchars(panelShopT('sec_tab_cloud'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=tokens" class="bc-tab <?= $tab === 'tokens' ? 'active' : '' ?>"><?= icon('block', 14) ?><span><?= htmlspecialchars(panelShopT('sec_tab_tokens'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<?php if ($tab === 'rbac'): ?>
    <div class="card">
        <div class="card-head">
            <div class="card-title"><?= htmlspecialchars(panelShopT('sec_tab_rbac'), ENT_QUOTES, 'UTF-8') ?></div>
            <form method="GET" style="display:flex;gap:8px;margin:0">
                <input type="hidden" name="tab" value="rbac">
                <select name="admin" class="select" onchange="this.form.submit()">
                    <?php foreach ($admins as $a): ?>
                        <option value="<?= htmlspecialchars((string) $a['username'], ENT_QUOTES, 'UTF-8') ?>" <?= $selAdmin === (string) $a['username'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $a['username'] . ' (' . $a['rule'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_rbac">
                <input type="hidden" name="target_admin" value="<?= htmlspecialchars($selAdmin, ENT_QUOTES, 'UTF-8') ?>">
                <div class="bc-grid">
                    <?php foreach (rbac_resources() as $res): $curSc = rbac_scope($pdo, $selAdmin, $res); ?>
                        <div class="field">
                            <label class="mono"><?= htmlspecialchars($res, ENT_QUOTES, 'UTF-8') ?></label>
                            <select name="perm_<?= htmlspecialchars($res, ENT_QUOTES, 'UTF-8') ?>" class="select">
                                <option value="none" <?= $curSc === 'none' ? 'selected' : '' ?>>none (Blocked)</option>
                                <option value="own" <?= $curSc === 'own' ? 'selected' : '' ?>>own (Own Records)</option>
                                <option value="all" <?= $curSc === 'all' ? 'selected' : '' ?>>all (Full Access)</option>
                            </select>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:16px"><button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button></div>
            </form>
        </div>
    </div>

<?php elseif ($tab === 'auth'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('sec_tab_auth'), ENT_QUOTES, 'UTF-8') ?></div>
                <span class="badge mono">Your IP: <?= htmlspecialchars($myIp, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div class="card-body">
                <form method="POST" class="ui-stack">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_auth_cfg">
                    <div class="sw-grid">
                        <label class="sw-row">
                            <span class="sw-meta"><span class="sw-title">Telegram Login &amp; Failed-Login Alerts</span><span class="sw-key">login_alerts_enabled</span></span>
                            <span class="sw-ctrl"><input type="checkbox" name="login_alerts_enabled" value="1" <?= config_get('setting', 'login_alerts_enabled', '1') !== '0' ? 'checked' : '' ?>><span class="sw-track"></span></span>
                        </label>
                        <label class="sw-row">
                            <span class="sw-meta"><span class="sw-title">Strict Admin IP/CIDR Allowlist</span><span class="sw-key">ip_allowlist_enabled</span></span>
                            <span class="sw-ctrl"><input type="checkbox" name="ip_allowlist_enabled" value="1" <?= config_get('setting', 'ip_allowlist_enabled', '0') === '1' ? 'checked' : '' ?>><span class="sw-track"></span></span>
                        </label>
                    </div>
                    <div><button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Allowed Admin IPs / CIDRs</div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_cidr">
                    <input type="text" name="cidr" class="input mono" dir="ltr" style="flex:1;min-width:160px" value="<?= htmlspecialchars($myIp, ENT_QUOTES, 'UTF-8') ?>" placeholder="1.2.3.4 or 1.2.3.0/24" required>
                    <input type="text" name="label" class="input" style="flex:1;min-width:140px" placeholder="Office / Home">
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>CIDR</th><th>Label</th><th></th></tr></thead>
                        <tbody>
                            <?php if (empty($allowRows)): ?>
                                <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($allowRows as $ar): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $ar['cidr'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars((string) $ar['label'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td style="text-align:end"><form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="del_cidr"><input type="hidden" name="id" value="<?= (int) $ar['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'devices'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-body">
                <form method="POST" class="ui-stack">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_device_guard">
                    <label class="sw-row">
                        <span class="sw-meta"><span class="sw-title">Enable Multi-Node Device / HWID Limiter</span><span class="sw-key">device_guard_enabled</span></span>
                        <span class="sw-ctrl"><input type="checkbox" name="device_guard_enabled" value="1" <?= config_get('setting', 'device_guard_enabled', '0') === '1' ? 'checked' : '' ?>><span class="sw-track"></span></span>
                    </label>
                    <div class="bc-grid">
                        <div class="field"><label>Max Concurrent Devices (24h window)</label><input type="number" name="device_guard_max_devices" min="1" max="20" class="input mono" dir="ltr" value="<?= (int) config_get('setting', 'device_guard_max_devices', 3) ?>"></div>
                        <div class="field">
                            <label>Enforcement Policy</label>
                            <?php $pol = (string) config_get('setting', 'device_guard_policy', 'warn_admin'); ?>
                            <select name="device_guard_policy" class="select">
                                <option value="warn_admin" <?= $pol === 'warn_admin' ? 'selected' : '' ?>>Warn Admin Only</option>
                                <option value="warn_user" <?= $pol === 'warn_user' ? 'selected' : '' ?>>Warn Admin + User</option>
                                <option value="suspend" <?= $pol === 'suspend' ? 'selected' : '' ?>>Auto-Suspend + Warn</option>
                            </select>
                        </div>
                    </div>
                    <div><button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Recent Device Guard Events</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Service</th><th>Observed / Max</th><th>Action</th><th>Time</th></tr></thead>
                    <tbody>
                        <?php if (empty($devEvents)): ?>
                            <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($devEvents as $ev): ?>
                            <tr>
                                <td class="mono"><?= htmlspecialchars((string) $ev['username'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= (int) $ev['observed_count'] ?> / <?= (int) $ev['max_allowed'] ?></td>
                                <td><span class="badge badge-warn"><?= htmlspecialchars((string) $ev['action_taken'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td class="mono"><?= date('Y-m-d H:i', (int) $ev['created_at']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'cloud'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title">S3 / Cloudflare R2 + AES-256-GCM Configuration</div></div>
            <div class="card-body">
                <form method="POST" class="bc-grid">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_cloud_cfg">
                    <div class="field"><label>S3/R2 Endpoint URL</label><input type="url" name="cloud_s3_endpoint" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) config_get('setting', 'cloud_s3_endpoint', ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="https://<account>.r2.cloudflarestorage.com"></div>
                    <div class="field"><label>Bucket</label><input type="text" name="cloud_s3_bucket" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) config_get('setting', 'cloud_s3_bucket', ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                    <div class="field"><label>Region</label><input type="text" name="cloud_s3_region" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) config_get('setting', 'cloud_s3_region', 'auto'), ENT_QUOTES, 'UTF-8') ?>"></div>
                    <div class="field"><label>Access Key ID</label><input type="text" name="cloud_s3_access_key" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) config_get('setting', 'cloud_s3_access_key', ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                    <div class="field"><label>Secret Access Key</label><input type="password" name="cloud_s3_secret_key" class="input mono" dir="ltr" placeholder="••••••••" autocomplete="new-password"></div>
                    <div class="field"><label>AES-256-GCM Passphrase</label><input type="password" name="cloud_backup_passphrase" class="input mono" dir="ltr" placeholder="••••••••" autocomplete="new-password"></div>
                    <div style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Run Selective Encrypted Backup &amp; Verify Integrity</div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:16px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="run_cloud_backup">
                    <?php foreach (array_keys(cloud_table_groups()) as $gk): ?>
                        <label style="display:inline-flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="groups[]" value="<?= $gk ?>" checked><span class="mono"><?= $gk ?></span></label>
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-primary btn-sm">Run Encrypted Backup Now</button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Dest</th><th>File</th><th>Size</th><th>Verified</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php if (empty($cloudRuns)): ?>
                                <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($cloudRuns as $cr): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $cr['destination'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono" style="font-size:.76rem"><?= htmlspecialchars((string) $cr['filename'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= number_format(((int) $cr['size_bytes']) / 1024, 1) ?> KB</td>
                                    <td><span class="badge <?= !empty($cr['verified']) ? 'badge-ok' : 'badge-no' ?>"><?= !empty($cr['verified']) ? 'AES-GCM OK' : 'NO' ?></span></td>
                                    <td><span class="badge <?= ($cr['status'] ?? '') === 'ok' ? 'badge-ok' : 'badge-no' ?>"><?= htmlspecialchars((string) $cr['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'tokens'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title">Scoped &amp; Expiring API Keys (Rotate)</div></div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Prefix</th><th>Scopes</th><th>Expires</th><th>Status</th><th>Rotate</th></tr></thead>
                    <tbody>
                        <?php if (empty($apiKeys)): ?>
                            <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($apiKeys as $ak): ?>
                            <tr>
                                <td class="mono"><?= htmlspecialchars((string) ($ak['key_prefix'] ?? ''), ENT_QUOTES, 'UTF-8') ?>…</td>
                                <td class="mono" style="font-size:.74rem"><?= htmlspecialchars((string) ($ak['scopes'] ?? '*'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= (int) ($ak['expires_at'] ?? 0) > 0 ? date('Y-m-d', (int) $ak['expires_at']) : 'Never' ?></td>
                                <td><span class="badge <?= !empty($ak['is_active']) ? 'badge-ok' : '' ?>"><?= !empty($ak['is_active']) ? 'Active' : 'Revoked' ?></span></td>
                                <td>
                                    <?php if (!empty($ak['is_active'])): ?>
                                        <form method="POST" style="display:flex;gap:6px;margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="rotate_api_key">
                                            <input type="hidden" name="key_id" value="<?= (int) $ak['id'] ?>">
                                            <input type="number" name="ttl_days" min="0" max="3650" value="90" class="input mono" style="width:70px" title="TTL Days">
                                            <button type="submit" class="btn btn-ghost btn-sm">Rotate</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title">Shared Security Blacklist &amp; Remote Feed Sync</div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="sync_blacklist">
                    <input type="url" name="feed_url" class="input mono" dir="ltr" style="flex:1;min-width:220px" placeholder="https://example.com/blacklist.json (SSRF-guarded)" required>
                    <button type="submit" class="btn btn-primary btn-sm">Sync Remote Feed</button>
                </form>
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_blacklist">
                    <input type="text" name="identifier" class="input mono" dir="ltr" style="flex:1;min-width:150px" placeholder="Telegram ID / IP / Username" required>
                    <select name="id_type" class="select" style="width:140px"><option value="telegram_id">telegram_id</option><option value="ip">ip</option><option value="username">username</option></select>
                    <input type="text" name="reason" class="input" style="flex:1;min-width:140px" placeholder="Reason">
                    <button type="submit" class="btn btn-ghost btn-sm"><?= icon('plus', 14) ?> Add</button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Identifier</th><th>Type</th><th>Source</th><th>Reason</th><th></th></tr></thead>
                        <tbody>
                            <?php if (empty($blRows)): ?>
                                <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($blRows as $bl): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $bl['identifier'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) $bl['id_type'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $bl['source'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) ($bl['reason'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td style="text-align:end"><form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="del_blacklist"><input type="hidden" name="id" value="<?= (int) $bl['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
