<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/features.php';
require_once __DIR__ . '/../panels/UserDiagnostics.php';
require_once __DIR__ . '/../panels/OutageRadar.php';
require_once __DIR__ . '/../panels.php';
require_auth();

diag_ensure_schema($pdo);
shopEnsureFeatureSchema($pdo);
diag_purge_expired($pdo);

$adminUser = (string) ($_SESSION['admin_user'] ?? $_SESSION['panel_user'] ?? 'admin');
$username = trim((string) ($_GET['username'] ?? $_POST['username'] ?? ''));
$selectedPanel = trim((string) ($_GET['panel'] ?? $_POST['panel'] ?? ''));
$flashMsg = '';
$flashType = 'info';

$activePanels = [];
try {
    $activePanels = $pdo->query("SELECT name_panel, type, status FROM marzban_panel WHERE status = 'active' ORDER BY name_panel ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $activePanels = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'purge_expired') {
        $deleted = diag_purge_expired($pdo);
        panel_audit_log($pdo, $adminUser, 'diag_purge_expired', 'xray_diag_summaries', '', ['deleted' => $deleted]);
        $flashMsg = panelShopT('ud_flash_purged') . ' ' . $deleted;
        $flashType = 'ok';
    } elseif ($action === 'parse_xray' && $username !== '') {
        $mode = (string) ($_POST['source_mode'] ?? 'paste');
        $rawLog = '';
        if ($mode === 'file') {
            $configuredPath = trim((string) (getenv('MIRZA_XRAY_DIAG_LOG_PATH') ?: ''));
            if ($configuredPath === '' || !is_file($configuredPath) || !is_readable($configuredPath)) {
                $flashMsg = panelShopT('ud_flash_nolog');
                $flashType = 'err';
            } else {
                $size = (int) filesize($configuredPath);
                $offset = max(0, $size - (512 * 1024));
                $rawLog = (string) file_get_contents($configuredPath, false, null, $offset);
            }
        } else {
            $rawLog = substr((string) ($_POST['xray_snippet'] ?? ''), 0, 512 * 1024);
        }

        if ($rawLog !== '') {
            $summary = diag_parse_xray_log($rawLog, $username);
            $ttlHours = max(1, min(168, (int) ($_POST['ttl_hours'] ?? 48)));
            diag_save_xray_summary($pdo, $username, $mode, $summary, $adminUser, $ttlHours);
            panel_audit_log($pdo, $adminUser, 'diag_xray_parse', 'user', $username, [
                'source_mode' => $mode,
                'sample_lines' => $summary['sample_lines'],
                'ttl_hours' => $ttlHours,
            ]);
            $flashMsg = panelShopT('ud_flash_parsed') . " ({$ttlHours}h)";
            $flashType = 'ok';
        } elseif ($flashMsg === '') {
            $flashMsg = panelShopT('ud_flash_empty');
            $flashType = 'err';
        }
    }
}

$invoice = null;
$panelRow = null;
$matchedPanelName = '';
$panelData = [];
$panelError = '';
$telemetry = [];
$displayTelemetry = [];
$xraySummary = null;
$verdict = null;
$candidateInvoices = [];
$capabilities = diag_native_capabilities();
$driverKey = '';

if ($username !== '') {
    // 1. Try matching local invoice by exact username or invoice token
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE username = ? OR id_invoice = ? ORDER BY time_sell DESC LIMIT 1");
    $stmt->execute([$username, $username]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    // 2. If not found, check if admin entered a Telegram numeric ID or @username that owns services
    if (!$invoice) {
        $cleanQuery = ltrim($username, '@');
        $cStmt = $pdo->prepare("
            SELECT i.username, i.Service_location, i.Status
            FROM invoice i
            LEFT JOIN user u ON u.id = i.id_user
            WHERE i.id_user = ? OR u.username = ?
            ORDER BY i.time_sell DESC
            LIMIT 8
        ");
        $cStmt->execute([$cleanQuery, $cleanQuery]);
        $candidateInvoices = $cStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($candidateInvoices) === 1) {
            $stmt = $pdo->prepare("SELECT * FROM invoice WHERE username = ? ORDER BY time_sell DESC LIMIT 1");
            $stmt->execute([$candidateInvoices[0]['username']]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($invoice) {
                $username = (string) $invoice['username'];
                $candidateInvoices = [];
            }
        }
    }

    $lookupUsername = $invoice ? (string) $invoice['username'] : $username;

    // 3. Build ordered list of panels to query live
    $panelsToProbe = [];
    if ($selectedPanel !== '') {
        $pStmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE name_panel = ? LIMIT 1");
        $pStmt->execute([$selectedPanel]);
        if ($row = $pStmt->fetch(PDO::FETCH_ASSOC)) {
            $panelsToProbe[] = $row;
        }
    } else {
        $seenPanels = [];
        if ($invoice && !empty($invoice['Service_location'])) {
            $pStmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE name_panel = ? LIMIT 1");
            $pStmt->execute([$invoice['Service_location']]);
            if ($row = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                $panelsToProbe[] = $row;
                $seenPanels[$row['name_panel']] = true;
            }
        }
        foreach ($activePanels as $ap) {
            if (!isset($seenPanels[$ap['name_panel']])) {
                $panelsToProbe[] = $ap;
                $seenPanels[$ap['name_panel']] = true;
            }
        }
    }

    // 4. Query panels live (invoice panel first, then auto-probe active panels for direct panel accounts)
    $ManagePanel = new ManagePanel();
    $probeErrors = [];
    foreach ($panelsToProbe as $candidatePanel) {
        $pName = (string) $candidatePanel['name_panel'];
        try {
            $live = $ManagePanel->DataUser($pName, $lookupUsername);
            if (is_array($live) && (($live['status'] ?? '') !== 'Unsuccessful')) {
                $panelData = $live;
                $panelRow = $candidatePanel;
                $matchedPanelName = $pName;
                $driverKey = diag_normalize_driver_key((string) ($candidatePanel['type'] ?? ''));
                break;
            }
            $errMsg = is_array($live) ? (string) ($live['msg'] ?? '') : '';
            if ($errMsg !== '' && stripos($errMsg, 'not found') === false) {
                $probeErrors[] = "{$pName}: {$errMsg}";
            }
        } catch (Throwable $e) {
            $probeErrors[] = "{$pName}: " . $e->getMessage();
        }
    }

    if (empty($panelData) && !empty($probeErrors)) {
        $panelError = implode(' | ', $probeErrors);
    }

    $telemetry = diag_get_user_telemetry($pdo, $lookupUsername);
    $xraySummary = diag_get_latest_xray_summary($pdo, $lookupUsername);
    $verdict = diag_evaluate_verdict($panelData, $telemetry, $invoice, $xraySummary, $panelLang);

    // Combine panel-native telemetry (e.g. Guard/Marzban/PasarGuard sub_last_user_agent) with sub-proxy telemetry
    if (!empty($panelData) && (!empty($panelData['sub_last_user_agent']) || !empty($panelData['sub_updated_at']))) {
        $pc = $verdict['panel_client'] ?? ['client_app' => 'unknown', 'client_version' => '', 'client_update_status' => 'unknown', 'os_class' => 'unknown'];
        $displayTelemetry[] = [
            'source_label' => panelShopT('ud_panel_native_src') . ($matchedPanelName !== '' ? ' (' . $matchedPanelName . ')' : ''),
            'client_app' => $pc['client_app'],
            'client_version' => $pc['client_version'],
            'client_update_status' => $pc['client_update_status'],
            'os_class' => $pc['os_class'],
            'isp_label' => null,
            'fetch_count' => 1,
            'last_fetch_at' => $panelData['sub_updated_at'] ?? null,
            'is_native' => true,
        ];
    }
    foreach ($telemetry as $tRow) {
        $tRow['source_label'] = panelShopT('ud_sub_proxy_src');
        $tRow['is_native'] = false;
        $displayTelemetry[] = $tRow;
    }

    panel_audit_log($pdo, $adminUser, 'diag_user_lookup', 'user', $lookupUsername, [
        'has_invoice' => $invoice !== null,
        'panel' => $matchedPanelName,
        'verdict' => $verdict['verdict'],
    ]);
}

$pageTitle = panelShopT('ud_title');
$pageLede = panelShopT('ud_lede');
$activeNav = 'user_diagnostics';
include __DIR__ . '/inc/layout_head.php';
$configuredLogReady = trim((string) (getenv('MIRZA_XRAY_DIAG_LOG_PATH') ?: '')) !== '';
$radarXref = radar_cross_reference($pdo, 'IR', $panelLang);
?>

<div class="card diag-card-pad fade-up" style="border-inline-start:4px solid var(--ac, #E11D48)">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
        <div style="flex:1;min-width:260px">
            <div style="font-weight:700;margin-bottom:6px"><?= htmlspecialchars(panelShopT('ud_privacy_title'), ENT_QUOTES, 'UTF-8') ?></div>
            <p style="margin:0;font-size:.86rem;color:var(--text2,inherit);line-height:1.65">
                <?= htmlspecialchars(panelShopT('ud_privacy_body'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>
        <form method="POST" style="margin:0">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="purge_expired">
            <button type="submit" class="btn btn-ghost" style="white-space:nowrap"><?= htmlspecialchars(panelShopT('ud_btn_purge'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>
    </div>
</div>

<div class="card diag-card-pad fade-up" style="border-inline-start:4px solid <?= $radarXref['is_disrupted'] ? '#FB375F' : '#22C55E' ?>;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
    <div style="font-size:.86rem">
        <span class="pulse-dot" style="--dot-color:<?= $radarXref['is_disrupted'] ? '#FB375F' : '#22C55E' ?>"></span>
        <strong><?= htmlspecialchars(panelShopT('ud_radar_banner'), ENT_QUOTES, 'UTF-8') ?></strong> <?= htmlspecialchars((string) $radarXref['label'], ENT_QUOTES, 'UTF-8') ?>
        <?php if ($radarXref['score'] !== null): ?>(<?= (int) $radarXref['score'] ?>/100)<?php endif; ?>
        <?php if ($radarXref['is_disrupted']): ?>
            — <span><?= htmlspecialchars(panelShopT('ud_radar_disrupted'), ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
    </div>
    <a href="outage_radar.php" class="btn btn-ghost" style="font-size:.8rem"><?= htmlspecialchars(panelShopT('ud_btn_view_radar'), ENT_QUOTES, 'UTF-8') ?></a>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="card diag-card-pad fade-up" style="border-inline-start:4px solid <?= $flashType === 'ok' ? 'var(--ok,#22C55E)' : 'var(--no,#FB375F)' ?>">
        <?= htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<div class="card diag-card-pad fade-up">
    <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <div class="search-box" style="flex:1;min-width:240px">
            <?= icon('search', 15) ?>
            <input type="text" name="username" placeholder="<?= htmlspecialchars(panelShopT('ud_search_ph'), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" required>
        </div>
        <?php if (!empty($activePanels)): ?>
            <select name="panel" class="select" style="width:auto;min-width:170px">
                <option value=""><?= htmlspecialchars(panelShopT('ud_all_panels'), ENT_QUOTES, 'UTF-8') ?></option>
                <?php foreach ($activePanels as $ap): ?>
                    <option value="<?= htmlspecialchars((string) $ap['name_panel'], ENT_QUOTES, 'UTF-8') ?>" <?= $selectedPanel === (string) $ap['name_panel'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $ap['name_panel'] . ' (' . $ap['type'] . ')', ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('ud_btn_analyze'), ENT_QUOTES, 'UTF-8') ?></button>
        <?php if ($username !== ''): ?>
            <a href="user_diagnostics.php" class="btn btn-ghost"><?= htmlspecialchars(panelShopT('ud_btn_clear'), ENT_QUOTES, 'UTF-8') ?></a>
        <?php endif; ?>
    </form>

    <?php if (!empty($candidateInvoices)): ?>
        <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?php foreach ($candidateInvoices as $ci): ?>
                <a href="?username=<?= urlencode((string) $ci['username']) ?>&amp;panel=<?= urlencode((string) $ci['Service_location']) ?>" class="ui-filter-chip">
                    <?= htmlspecialchars((string) $ci['username'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string) $ci['Service_location'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($username !== '' && $verdict !== null): ?>
    <?php if ($verdict['verdict'] === 'not_found'): ?>
        <div class="card diag-card-pad fade-up" style="border-inline-start:4px solid var(--warn,#F59E0B)">
            <div style="font-weight:700;margin-bottom:6px"><?= htmlspecialchars(panelShopT('ud_not_found_title'), ENT_QUOTES, 'UTF-8') ?></div>
            <p style="margin:0;font-size:.86rem;color:var(--text2,inherit)"><?= htmlspecialchars(panelShopT('ud_not_found_desc'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php if ($panelError !== ''): ?>
                <p class="mono" style="margin:8px 0 0;font-size:.8rem;color:var(--no,#FB375F)"><?= htmlspecialchars($panelError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
    <?php
        $refundColor = $verdict['refund'] === 'eligible' ? '#22C55E' : ($verdict['refund'] === 'manual_review' ? '#F59E0B' : '#FB375F');
        $cap = $capabilities[$driverKey] ?? null;
    ?>
    <div class="diag-kpi-grid">
        <div class="card diag-card-pad fade-up" style="margin-bottom:0">
            <div style="font-size:.8rem;color:var(--mute,#8B8E9F)"><?= htmlspecialchars(panelShopT('ud_card_verdict'), ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:1.08rem;font-weight:700;margin-top:6px"><?= htmlspecialchars($verdict['verdict_label'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($panelLang !== 'en'): ?>
                <div style="font-size:.76rem;color:var(--mute,#8B8E9F);margin-top:4px"><?= htmlspecialchars($verdict['verdict_en'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
        </div>
        <div class="card diag-card-pad fade-up" style="margin-bottom:0;border-top:3px solid <?= $refundColor ?>">
            <div style="font-size:.8rem;color:var(--mute,#8B8E9F)"><?= htmlspecialchars(panelShopT('ud_card_refund'), ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:1.08rem;font-weight:700;margin-top:6px;color:<?= $refundColor ?>"><?= htmlspecialchars($verdict['refund_label'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($panelLang !== 'en'): ?>
                <div style="font-size:.76rem;color:var(--mute,#8B8E9F);margin-top:4px"><?= htmlspecialchars($verdict['refund_en'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
        </div>
        <div class="card diag-card-pad fade-up" style="margin-bottom:0">
            <div style="font-size:.8rem;color:var(--mute,#8B8E9F)"><?= htmlspecialchars(panelShopT('ud_card_traffic'), ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:1.08rem;font-weight:700;margin-top:6px" class="mono">
                <?= number_format($verdict['used_gb'], 2) ?> GB
                <?php if ($verdict['limit_gb'] > 0): ?>
                    <small style="color:var(--mute,#8B8E9F)">/ <?= number_format($verdict['limit_gb'], 2) ?> GB (<?= $verdict['usage_pct'] ?>%)</small>
                <?php else: ?>
                    <small style="color:var(--mute,#8B8E9F)">(<?= htmlspecialchars(panelShopT('ud_unlimited'), ENT_QUOTES, 'UTF-8') ?>)</small>
                <?php endif; ?>
            </div>
            <div style="font-size:.78rem;color:var(--mute,#8B8E9F);margin-top:4px"><?= htmlspecialchars(panelShopT('ud_fetches_count'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $verdict['total_fetches'] ?></div>
        </div>
        <div class="card diag-card-pad fade-up" style="margin-bottom:0">
            <div style="font-size:.8rem;color:var(--mute,#8B8E9F)"><?= htmlspecialchars(panelShopT('ud_card_panel'), ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:1.05rem;font-weight:700;margin-top:6px">
                <?= htmlspecialchars((string) ($panelData['status'] ?? ($invoice ? panelShopT('ud_unknown') : panelShopT('ud_no_invoice'))), ENT_QUOTES, 'UTF-8') ?>
                <?php if ($matchedPanelName !== ''): ?>
                    <small style="color:var(--mute,#8B8E9F);font-weight:500"> · <?= htmlspecialchars($matchedPanelName, ENT_QUOTES, 'UTF-8') ?></small>
                <?php endif; ?>
            </div>
            <div style="font-size:.78rem;color:var(--mute,#8B8E9F);margin-top:4px">
                <?php if ($verdict['remaining_days'] !== null): ?>
                    <?= htmlspecialchars(panelShopT('ud_remaining_days'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $verdict['remaining_days'] ?> <?= htmlspecialchars(panelShopT('ud_days'), ENT_QUOTES, 'UTF-8') ?>
                <?php else: ?>
                    <?= htmlspecialchars(panelShopT('ud_no_expiry'), ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card diag-card-pad fade-up">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px">
            <h3 style="margin:0;font-size:1rem"><?= htmlspecialchars(panelShopT('ud_reasons_title'), ENT_QUOTES, 'UTF-8') ?></h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if ($invoice === null && !empty($panelData)): ?>
                    <span class="diag-badge"><?= htmlspecialchars(panelShopT('ud_direct_panel'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                <?php if ($cap): ?>
                    <span class="diag-badge">
                        <?= htmlspecialchars(panelShopT('ud_driver_source'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($cap['label'], ENT_QUOTES, 'UTF-8') ?>:
                        <?= htmlspecialchars($cap['level'] === 'full' ? panelShopT('ud_cap_full') : ($cap['level'] === 'partial' ? panelShopT('ud_cap_partial') : panelShopT('ud_cap_none')), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($panelError !== ''): ?>
            <p style="color:var(--no,#FB375F);font-size:.85rem;margin-top:0"><?= htmlspecialchars($panelError, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <ul style="margin:0;padding-inline-start:18px;line-height:1.8;font-size:.9rem">
            <?php foreach ($verdict['reasons'] as $reason): ?>
                <li><?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!empty($panelData['sub_last_user_agent'])): ?>
            <div style="margin-top:10px;font-size:.82rem;color:var(--mute,#8B8E9F)">
                <?= htmlspecialchars(panelShopT('ud_panel_ua'), ENT_QUOTES, 'UTF-8') ?> <code><?= htmlspecialchars(mb_substr((string) $panelData['sub_last_user_agent'], 0, 120), ENT_QUOTES, 'UTF-8') ?></code>
            </div>
        <?php endif; ?>
    </div>

    <div class="card diag-card-pad fade-up">
        <h3 style="margin:0 0 12px 0;font-size:1rem"><?= htmlspecialchars(panelShopT('ud_tele_title'), ENT_QUOTES, 'UTF-8') ?></h3>
        <div class="tbl-wrap">
            <table>
                <thead>
                    <tr>
                        <th><?= htmlspecialchars(panelShopT('ud_col_source'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_app'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_ver'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_ver_status'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_os'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_isp'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_fetches'), ENT_QUOTES, 'UTF-8') ?></th>
                        <th><?= htmlspecialchars(panelShopT('ud_col_last_fetch'), ENT_QUOTES, 'UTF-8') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($displayTelemetry)): ?>
                        <tr><td colspan="8" style="text-align:center;color:var(--mute,#8B8E9F)"><?= htmlspecialchars(panelShopT('ud_tele_empty'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($displayTelemetry as $row): ?>
                            <tr>
                                <td><span class="diag-badge"><?= htmlspecialchars((string) ($row['source_label'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= htmlspecialchars((string) $row['client_app'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= htmlspecialchars((string) ($row['client_version'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php
                                        $uSt = (string) ($row['client_update_status'] ?? 'unknown');
                                        echo htmlspecialchars($uSt === 'current' ? panelShopT('ud_ver_current') : ($uSt === 'outdated' ? panelShopT('ud_ver_outdated') : panelShopT('ud_unknown')), ENT_QUOTES, 'UTF-8');
                                    ?>
                                </td>
                                <td><?= htmlspecialchars((string) $row['os_class'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($row['isp_label'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="mono"><?= !empty($row['is_native']) ? '—' : (int) $row['fetch_count'] ?></td>
                                <td class="mono"><?= htmlspecialchars(diag_format_timestamp($row['last_fetch_at'] ?? null, $panelLang), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card diag-card-pad fade-up">
        <h3 style="margin:0 0 8px 0;font-size:1rem"><?= htmlspecialchars(panelShopT('ud_xray_title'), ENT_QUOTES, 'UTF-8') ?></h3>
        <p style="margin:0 0 12px 0;font-size:.82rem;color:var(--mute,#8B8E9F)">
            <?= htmlspecialchars(panelShopT('ud_xray_desc'), ENT_QUOTES, 'UTF-8') ?>
        </p>
        <form method="POST">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="parse_xray">
            <input type="hidden" name="username" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>">
            <?php if ($selectedPanel !== ''): ?>
                <input type="hidden" name="panel" value="<?= htmlspecialchars($selectedPanel, ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
            <div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:10px;align-items:center">
                <label style="font-size:.85rem"><input type="radio" name="source_mode" value="paste" checked> <?= htmlspecialchars(panelShopT('ud_mode_paste'), ENT_QUOTES, 'UTF-8') ?></label>
                <label style="font-size:.85rem;opacity:<?= $configuredLogReady ? '1' : '.55' ?>">
                    <input type="radio" name="source_mode" value="file" <?= $configuredLogReady ? '' : 'disabled' ?>>
                    <?= htmlspecialchars(panelShopT('ud_mode_file'), ENT_QUOTES, 'UTF-8') ?>
                </label>
                <label style="font-size:.85rem"><?= htmlspecialchars(panelShopT('ud_ttl_hours'), ENT_QUOTES, 'UTF-8') ?>
                    <select name="ttl_hours" class="select" style="width:auto;display:inline-block">
                        <option value="24">24</option>
                        <option value="48" selected>48</option>
                        <option value="72">72</option>
                    </select>
                </label>
            </div>
            <textarea name="xray_snippet" rows="4" class="ui-textarea mono" style="margin-bottom:10px;direction:ltr;text-align:left" placeholder="<?= htmlspecialchars(panelShopT('ud_xray_ph'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
            <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('ud_btn_parse'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>

        <?php if ($xraySummary): ?>
            <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--bd,rgba(148,163,184,.2))">
                <div style="font-size:.82rem;color:var(--mute,#8B8E9F);margin-bottom:8px">
                    <?= htmlspecialchars(panelShopT('ud_last_summary'), ENT_QUOTES, 'UTF-8') ?>
                    (<?= htmlspecialchars(panelShopT('ud_expires_at'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars(diag_format_timestamp((string) $xraySummary['expires_at'], $panelLang), ENT_QUOTES, 'UTF-8') ?>
                    — <?= (int) $xraySummary['sample_lines'] ?> <?= htmlspecialchars(panelShopT('ud_lines'), ENT_QUOTES, 'UTF-8') ?>)
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
                    <span class="diag-badge">Accepted: <?= htmlspecialchars((string) ($xraySummary['connectivity']['accepted_pct'] ?? 0), ENT_QUOTES, 'UTF-8') ?>%</span>
                    <span class="diag-badge">Rejected: <?= htmlspecialchars((string) ($xraySummary['connectivity']['rejected_pct'] ?? 0), ENT_QUOTES, 'UTF-8') ?>%</span>
                    <span class="diag-badge">Timeout: <?= htmlspecialchars((string) ($xraySummary['connectivity']['timeout_pct'] ?? 0), ENT_QUOTES, 'UTF-8') ?>%</span>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <?php foreach (($xraySummary['categories'] ?? []) as $cat => $cnt): ?>
                        <span class="diag-badge"><?= htmlspecialchars((string) $cat, ENT_QUOTES, 'UTF-8') ?>: <?= (int) $cnt ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>

<div class="card diag-card-pad fade-up">
    <h3 style="margin:0 0 10px 0;font-size:.95rem"><?= htmlspecialchars(panelShopT('ud_matrix_title'), ENT_QUOTES, 'UTF-8') ?></h3>
    <div class="tbl-wrap">
        <table>
            <thead>
                <tr>
                    <th><?= htmlspecialchars(panelShopT('ud_col_driver'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('ud_col_level'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th>online_at</th>
                    <th>sub_updated_at</th>
                    <th>sub_last_user_agent</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($capabilities as $c): ?>
                    <tr>
                        <td><?= htmlspecialchars($c['label'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($c['level'] === 'full' ? panelShopT('ud_lvl_full') : ($c['level'] === 'partial' ? panelShopT('ud_lvl_partial') : panelShopT('ud_lvl_none')), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $c['online_at'] ? '✓' : '—' ?></td>
                        <td><?= $c['sub_updated_at'] ? '✓' : '—' ?></td>
                        <td><?= $c['sub_last_user_agent'] ? '✓' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
