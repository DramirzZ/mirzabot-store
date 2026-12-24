<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../panels.php';
require_auth();

function panelProbeConnection(array $panel): array
{
    $start = microtime(true);
    $type = strtolower((string) ($panel['type'] ?? ''));
    $name = (string) ($panel['name_panel'] ?? '');
    $url = trim((string) ($panel['url_panel'] ?? ''));

    if ($type === 'manualsale') {
        return ['ok' => true, 'latency_ms' => 0, 'detail' => 'Manual sale (no remote API)'];
    }
    if ($url === '' || $url === 'null') {
        return ['ok' => false, 'latency_ms' => 0, 'error' => 'Panel URL is empty'];
    }
    if (!function_exists('security_is_safe_public_url') && is_file(__DIR__ . '/../core/SecurityAuth.php')) {
        require_once __DIR__ . '/../core/SecurityAuth.php';
    }
    if (function_exists('security_is_safe_public_url') && !security_is_safe_public_url($url)) {
        return ['ok' => false, 'latency_ms' => 0, 'error' => 'Blocked private or invalid panel URL'];
    }

    try {
        if ($type === 'guard') {
            $res = request_guard($name, 'GET', '/api/admins/current');
            $ms = (int) round((microtime(true) - $start) * 1000);
            if (!empty($res['error'])) {
                return ['ok' => false, 'latency_ms' => $ms, 'error' => (string) $res['error']];
            }
            $http = (int) ($res['status'] ?? 0);
            if ($http >= 200 && $http < 300) {
                $d = json_decode((string) ($res['body'] ?? ''), true);
                $adm = is_array($d) ? ($d['username'] ?? $d['role'] ?? 'OK') : 'OK';
                return ['ok' => true, 'latency_ms' => $ms, 'detail' => "Guard API OK ({$adm})"];
            }
            $d = json_decode((string) ($res['body'] ?? ''), true);
            $msg = is_array($d) ? ($d['detail'] ?? $d['message'] ?? $d['error'] ?? '') : '';
            return ['ok' => false, 'latency_ms' => $ms, 'error' => "HTTP {$http}" . ($msg !== '' ? ": {$msg}" : '')];
        }

        if ($type === 'marzban' || $type === 'pasarguard') {
            $tok = token_panel($panel['code_panel'] ?? $name, false);
            $ms = (int) round((microtime(true) - $start) * 1000);
            if (is_array($tok) && !empty($tok['access_token'])) {
                return ['ok' => true, 'latency_ms' => $ms, 'detail' => 'Token authenticated'];
            }
            $err = is_array($tok) ? ($tok['detail'] ?? $tok['error'] ?? $tok['msg'] ?? json_encode($tok, JSON_UNESCAPED_UNICODE)) : 'Failed to get access token';
            return ['ok' => false, 'latency_ms' => $ms, 'error' => mb_substr((string) $err, 0, 220)];
        }

        if ($type === 'marzneshin') {
            $tok = function_exists('token_panelm') ? token_panelm($panel['code_panel'] ?? $name) : null;
            $ms = (int) round((microtime(true) - $start) * 1000);
            if (is_array($tok) && !empty($tok['access_token'])) {
                return ['ok' => true, 'latency_ms' => $ms, 'detail' => 'Marzneshin token OK'];
            }
            $err = is_array($tok) ? ($tok['detail'] ?? $tok['error'] ?? 'Auth failed') : 'Auth failed';
            return ['ok' => false, 'latency_ms' => $ms, 'error' => mb_substr((string) $err, 0, 220)];
        }

        if ($type === 'x-ui_single') {
            $res = function_exists('status_server_xui') ? status_server_xui($panel) : ['error' => 'x-ui driver unavailable'];
            $ms = (int) round((microtime(true) - $start) * 1000);
            if (!empty($res['error'])) {
                return ['ok' => false, 'latency_ms' => $ms, 'error' => (string) $res['error']];
            }
            $body = json_decode((string) ($res['body'] ?? ''), true);
            if (($res['status'] ?? 0) == 200 && !empty($body['success'])) {
                return ['ok' => true, 'latency_ms' => $ms, 'detail' => '3x-ui session OK'];
            }
            return ['ok' => false, 'latency_ms' => $ms, 'error' => 'HTTP ' . ($res['status'] ?? '?') . ': ' . ($body['msg'] ?? 'Login/API failed')];
        }

        if ($type === 'nexora' && function_exists('request_nexora')) {
            $res = request_nexora($name, 'GET', '/me');
            $ms = (int) round((microtime(true) - $start) * 1000);
            $ok = empty($res['error']) && (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 400);
            return $ok
                ? ['ok' => true, 'latency_ms' => $ms, 'detail' => 'Nexora API OK']
                : ['ok' => false, 'latency_ms' => $ms, 'error' => $res['error'] ?? ('HTTP ' . ($res['status'] ?? '?'))];
        }

        if ($type === 'wg_mate' && function_exists('request_wgmate')) {
            $res = request_wgmate($name, 'GET', '/auth/me');
            $ms = (int) round((microtime(true) - $start) * 1000);
            $ok = empty($res['error']) && (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 400);
            return $ok
                ? ['ok' => true, 'latency_ms' => $ms, 'detail' => 'WG-Mate API OK']
                : ['ok' => false, 'latency_ms' => $ms, 'error' => $res['error'] ?? ('HTTP ' . ($res['status'] ?? '?'))];
        }

        if ($type === 'rebecca' && function_exists('Get_System_Stats_rebecca')) {
            $res = Get_System_Stats_rebecca($name);
            $ms = (int) round((microtime(true) - $start) * 1000);
            $ok = empty($res['error']) && (empty($res['status']) || $res['status'] < 400);
            return $ok
                ? ['ok' => true, 'latency_ms' => $ms, 'detail' => 'Rebecca API OK']
                : ['ok' => false, 'latency_ms' => $ms, 'error' => $res['error'] ?? ('HTTP ' . ($res['status'] ?? '?'))];
        }

        // Generic lightweight HTTPS reachability probe for remaining panel types
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        $err = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms = (int) round((microtime(true) - $start) * 1000);

        if ($err !== '') {
            return ['ok' => false, 'latency_ms' => $ms, 'error' => $err];
        }
        if ($http >= 200 && $http < 400) {
            return ['ok' => true, 'latency_ms' => $ms, 'detail' => "HTTP {$http}"];
        }
        return ['ok' => false, 'latency_ms' => $ms, 'error' => "HTTP {$http}"];
    } catch (Throwable $e) {
        $ms = (int) round((microtime(true) - $start) * 1000);
        return ['ok' => false, 'latency_ms' => $ms, 'error' => mb_substr($e->getMessage(), 0, 220)];
    }
}

// AJAX single-panel health check endpoint
if (isset($_GET['probe_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $pid = (int) $_GET['probe_id'];
    $panel = db_fetch($pdo, "SELECT * FROM marzban_panel WHERE id = ?", [$pid]);
    if (!$panel) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Panel not found']);
        exit;
    }
    echo json_encode(panelProbeConnection($panel), JSON_UNESCAPED_UNICODE);
    exit;
}

// POST update panel (status toggle or edit credentials/url/type)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');
    $pid = (int) ($_POST['panel_id'] ?? 0);

    if ($action === 'toggle_status' && $pid > 0) {
        $p = db_fetch($pdo, "SELECT id, status FROM marzban_panel WHERE id = ?", [$pid]);
        if ($p) {
            $next = ($p['status'] === 'active') ? 'inactive' : 'active';
            $pdo->prepare("UPDATE marzban_panel SET status = ? WHERE id = ?")->execute([$next, $pid]);
            flash('success', $panelLang === 'fa' ? 'وضعیت پنل به‌روزرسانی شد.' : 'Panel status updated.');
        }
    } elseif ($action === 'edit_panel' && $pid > 0) {
        $url = rtrim(trim((string) ($_POST['url_panel'] ?? '')), '/');
        $uname = trim((string) ($_POST['username_panel'] ?? ''));
        $pass = (string) ($_POST['password_panel'] ?? '');
        $type = trim((string) ($_POST['type'] ?? 'marzban'));
        $status = ($_POST['status'] ?? 'active') === 'active' ? 'active' : 'inactive';
        $proxyUrl = trim((string) ($_POST['proxy_url'] ?? ''));
        if ($proxyUrl !== '') {
            require_once __DIR__ . '/../core/MaintenanceGuard.php';
            if (!panel_is_valid_proxy_url($proxyUrl)) {
                flash('error', $panelLang === 'fa' ? 'فرمت آدرس پروکسی نامعتبر است (فقط http/https/socks4/socks5/socks5h).' : 'Invalid proxy URL (allowed: http, https, socks4, socks5, socks5h).');
                header('Location: panels.php');
                exit;
            }
        }
        $subDom2 = rtrim(trim((string) ($_POST['sub_domain_2'] ?? '')), '/');
        $showCfgBtn = !empty($_POST['show_config_btn']) ? 1 : 0;
        $showSubBtn = !empty($_POST['show_sub_btn']) ? 1 : 0;

        if ($pass !== '') {
            $encPass = function_exists('panel_encrypt_secret') ? panel_encrypt_secret($pass) : $pass;
            $pdo->prepare("UPDATE marzban_panel SET url_panel = ?, username_panel = ?, password_panel = ?, datelogin = NULL, type = ?, status = ?, proxy_url = ?, sub_domain_2 = ?, show_config_btn = ?, show_sub_btn = ?, version_panel = CASE WHEN ? = 'pasarguard' THEN '1' ELSE version_panel END WHERE id = ?")
                ->execute([$url, $uname, $encPass, $type, $status, $proxyUrl !== '' ? $proxyUrl : null, $subDom2 !== '' ? $subDom2 : null, $showCfgBtn, $showSubBtn, $type, $pid]);
        } else {
            $pdo->prepare("UPDATE marzban_panel SET url_panel = ?, username_panel = ?, type = ?, status = ?, proxy_url = ?, sub_domain_2 = ?, show_config_btn = ?, show_sub_btn = ?, version_panel = CASE WHEN ? = 'pasarguard' THEN '1' ELSE version_panel END WHERE id = ?")
                ->execute([$url, $uname, $type, $status, $proxyUrl !== '' ? $proxyUrl : null, $subDom2 !== '' ? $subDom2 : null, $showCfgBtn, $showSubBtn, $type, $pid]);
        }
        flash('success', $panelLang === 'fa' ? 'تنظیمات پنل ذخیره شد.' : 'Panel settings saved.');
    }

    header('Location: panels.php');
    exit;
}

$panels = $pdo->query("
    SELECT p.*,
      (SELECT COUNT(*) FROM product pr WHERE pr.Location = p.name_panel) AS prod_count,
      (SELECT COUNT(*) FROM invoice inv WHERE inv.Service_location = p.name_panel AND inv.Status = 'active') AS active_inv
    FROM marzban_panel p
    ORDER BY p.display_order ASC, p.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$totalPanels = count($panels);
$activePanels = count(array_filter($panels, fn($p) => ($p['status'] ?? '') === 'active'));

$panelTypes = ['guard', 'marzban', 'marzneshin', 'pasarguard', 'x-ui_single', 'hiddify', 'rebecca', 'nexora', 'wg_mate', 'WGDashboard', 'mikrotik', 'ibsng', 'mirza_agent', 'Manualsale'];

$pageTitle = panelShopT('pnl_title');
$pageLede = panelShopT('pnl_lede');
$activeNav = 'panels';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="stats" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
    <div class="stat">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('pnl_total'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= $totalPanels ?></div>
    </div>
    <div class="stat ok">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('pnl_active'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= $activePanels ?></div>
    </div>
    <div class="stat warn">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('pnl_online'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num" id="onlineCount">—</div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <div class="card-title"><?= htmlspecialchars(panelShopT('pnl_list_title'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="card-subtitle"><?= htmlspecialchars(panelShopT('pnl_list_sub'), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="probeAll()">
            <?= htmlspecialchars(panelShopT('pnl_test_all'), ENT_QUOTES, 'UTF-8') ?>
        </button>
    </div>

    <div class="tbl-wrap">
        <table class="tbl-lg">
            <thead>
                <tr>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_name'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_type'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_url'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_status'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_conn'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_counts'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('pnl_col_actions'), ENT_QUOTES, 'UTF-8') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($panels)): ?>
                    <tr><td colspan="7" class="empty"><p><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></p></td></tr>
                <?php else: foreach ($panels as $p): ?>
                    <tr data-panel-row="<?= (int) $p['id'] ?>">
                        <td class="cs"><?= htmlspecialchars((string) $p['name_panel']) ?></td>
                        <td><span class="tag tag-info"><?= htmlspecialchars((string) $p['type']) ?></span></td>
                        <td class="cm" style="max-width:260px;overflow:hidden;text-overflow:ellipsis" title="<?= htmlspecialchars((string) $p['url_panel']) ?>">
                            <?= htmlspecialchars((string) $p['url_panel']) ?>
                        </td>
                        <td>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="toggle_status">
                                <input type="hidden" name="panel_id" value="<?= (int) $p['id'] ?>">
                                <button type="submit" class="tag <?= ($p['status'] === 'active') ? 'tag-ok' : 'tag-plain' ?>" style="border:0;cursor:pointer">
                                    <?= htmlspecialchars(($p['status'] === 'active') ? panelShopT('ui_active') : panelShopT('ui_inactive'), ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
                        </td>
                        <td id="probe-cell-<?= (int) $p['id'] ?>" style="min-width:210px">
                            <span class="tag tag-plain"><?= htmlspecialchars(panelShopT('pnl_checking'), ENT_QUOTES, 'UTF-8') ?></span>
                        </td>
                        <td class="cn">
                            <?= (int) $p['prod_count'] ?> / <?= (int) $p['active_inv'] ?>
                        </td>
                        <td>
                            <div style="display:flex;gap:6px">
                                <button type="button" class="btn btn-ghost btn-sm" onclick="probeOne(<?= (int) $p['id'] ?>)">⚡</button>
                                <button type="button" class="btn btn-ghost btn-sm" onclick='openEditModal(<?= json_encode([
                                    "id" => (int) $p["id"],
                                    "name" => (string) $p["name_panel"],
                                    "url" => (string) $p["url_panel"],
                                    "user" => (string) ($p["username_panel"] ?? ""),
                                    "type" => (string) $p["type"],
                                    "status" => (string) $p["status"],
                                    "proxy_url" => (string) ($p["proxy_url"] ?? ""),
                                    "sub_domain_2" => (string) ($p["sub_domain_2"] ?? ""),
                                    "show_config_btn" => (int) ($p["show_config_btn"] ?? 1),
                                    "show_sub_btn" => (int) ($p["show_sub_btn"] ?? 1),
                                ], JSON_UNESCAPED_UNICODE) ?>)'>✏️</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Edit Panel Modal -->
<div class="modal-veil" id="editPanelModal">
    <div class="modal">
        <div class="modal-head">
            <h3 id="epTitle"><?= htmlspecialchars(panelShopT('pnl_edit'), ENT_QUOTES, 'UTF-8') ?></h3>
            <button class="modal-x" onclick="closeModal('editPanelModal')"><?= icon('close', 14) ?></button>
        </div>
        <form method="POST">
            <div class="modal-body" style="display:flex;flex-direction:column;gap:14px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="edit_panel">
                <input type="hidden" name="panel_id" id="epId">

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('pnl_col_type'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="type" id="epType" class="select">
                        <?php foreach ($panelTypes as $pt): ?>
                            <option value="<?= $pt ?>"><?= $pt ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('pnl_col_url'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="url" name="url_panel" id="epUrl" class="input" dir="ltr" required>
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('login_username'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="username_panel" id="epUser" class="input" dir="ltr">
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('pnl_pw_hint'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="password" name="password_panel" class="input" dir="ltr" placeholder="••••••••" autocomplete="new-password">
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('pnl_col_status'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="status" id="epStatus" class="select">
                        <option value="active"><?= htmlspecialchars(panelShopT('ui_active'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="inactive"><?= htmlspecialchars(panelShopT('ui_inactive'), ENT_QUOTES, 'UTF-8') ?></option>
                    </select>
                </div>

                <div class="field">
                    <label>Proxy URL (HTTP / SOCKS5 — optional)</label>
                    <input type="text" name="proxy_url" id="epProxy" class="input mono" dir="ltr" placeholder="socks5h://user:pass@host:1080">
                </div>

                <div class="field">
                    <label>Secondary Subscription Domain (optional)</label>
                    <input type="url" name="sub_domain_2" id="epSubDom2" class="input mono" dir="ltr" placeholder="https://sub2.example.com">
                </div>

                <div style="display:flex;gap:16px;flex-wrap:wrap">
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="show_config_btn" id="epShowCfg" value="1"> Show Config Button</label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="show_sub_btn" id="epShowSub" value="1"> Show Sub Link Button</label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                <button type="button" class="btn btn-ghost" onclick="closeModal('editPanelModal')"><?= htmlspecialchars(panelShopT('ui_cancel'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </form>
    </div>
</div>

<script>
const PANEL_IDS = <?= json_encode(array_map(fn($p) => (int) $p['id'], $panels)) ?>;
const IS_FA = <?= $panelLang === 'fa' ? 'true' : 'false' ?>;
const probeStates = {};

function updateOnlineCounter() {
  const vals = Object.values(probeStates);
  if (!vals.length) return;
  const ok = vals.filter(Boolean).length;
  document.getElementById('onlineCount').textContent = ok + ' / ' + PANEL_IDS.length;
}

function escHtml(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

async function probeOne(id) {
  const cell = document.getElementById('probe-cell-' + id);
  if (!cell) return;
  cell.innerHTML = '<span class="tag tag-plain">⏳ ' + (IS_FA ? 'در حال تست...' : 'Testing...') + '</span>';
  try {
    const res = await fetch('panels.php?probe_id=' + id, { credentials: 'same-origin' });
    const data = await res.json();
    probeStates[id] = !!data.ok;
    if (data.ok) {
      cell.innerHTML = `<span class="tag tag-ok">✅ ${IS_FA ? 'متصل' : 'Online'} (${data.latency_ms}ms)</span>`
        + (data.detail ? `<div style="font-size:.7rem;color:var(--dim);margin-top:4px">${escHtml(data.detail)}</div>` : '');
    } else {
      cell.innerHTML = `<span class="tag tag-no">❌ ${IS_FA ? 'خطای اتصال' : 'Error'} (${data.latency_ms}ms)</span>`
        + `<div class="cm" style="font-size:.7rem;color:var(--no);margin-top:5px;white-space:normal;max-width:300px;word-break:break-word">${escHtml(data.error || 'Unknown error')}</div>`;
    }
  } catch (e) {
    probeStates[id] = false;
    cell.innerHTML = `<span class="tag tag-no">❌ ${IS_FA ? 'خطای شبکه' : 'Network Error'}</span>`;
  }
  updateOnlineCounter();
}

async function probeAll() {
  for (const id of PANEL_IDS) {
    probeOne(id);
  }
}

function openEditModal(p) {
  document.getElementById('epId').value = p.id;
  document.getElementById('epTitle').textContent = (IS_FA ? 'ویرایش پنل: ' : 'Edit Panel: ') + p.name;
  document.getElementById('epType').value = p.type;
  document.getElementById('epUrl').value = p.url;
  document.getElementById('epUser').value = p.user;
  document.getElementById('epStatus').value = p.status;
  document.getElementById('epProxy').value = p.proxy_url || '';
  document.getElementById('epSubDom2').value = p.sub_domain_2 || '';
  document.getElementById('epShowCfg').checked = p.show_config_btn !== 0;
  document.getElementById('epShowSub').checked = p.show_sub_btn !== 0;
  openModal('editPanelModal');
}

if (PANEL_IDS.length) probeAll();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
