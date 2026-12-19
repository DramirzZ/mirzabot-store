<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/features.php';
require_auth();
shopEnsureFeatureSchema($pdo);

$actionFilter = trim((string) ($_GET['action'] ?? ''));
$where = '';
$params = [];
if ($actionFilter !== '') {
    $where = 'WHERE action = ?';
    $params[] = $actionFilter;
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = db_fetchAll($pdo, "SELECT id, admin_user, action, target_type, target_id, metadata, ip_address, created_at FROM admin_audit_log {$where} ORDER BY id DESC LIMIT 2000", $params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_log_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['id', 'admin_user', 'action', 'target_type', 'target_id', 'metadata', 'ip_address', 'created_at']);
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_safe_cell', array_values($r)));
    }
    fclose($out);
    exit;
}

$logs = db_fetchAll($pdo, "SELECT * FROM admin_audit_log {$where} ORDER BY id DESC LIMIT 200", $params);
$pageTitle = panelShopT('al_title');
$activeNav = 'audit_log';
include __DIR__ . '/inc/layout_head.php';
?>
<div class="ui-filter-bar fade-up">
    <a href="audit_log.php" class="ui-filter-chip <?= $actionFilter === '' ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT('all'), ENT_QUOTES, 'UTF-8') ?></a>
    <a href="audit_log.php?action=order_fulfill" class="ui-filter-chip <?= $actionFilter === 'order_fulfill' ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT('al_fulfill'), ENT_QUOTES, 'UTF-8') ?></a>
    <a href="audit_log.php?action=order_refund" class="ui-filter-chip <?= $actionFilter === 'order_refund' ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT('al_refund'), ENT_QUOTES, 'UTF-8') ?></a>
    <a href="audit_log.php?action=coupon_create" class="ui-filter-chip <?= $actionFilter === 'coupon_create' ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT('nav_coupons'), ENT_QUOTES, 'UTF-8') ?></a>
    <a href="audit_log.php?action=voucher_create" class="ui-filter-chip <?= $actionFilter === 'voucher_create' ? 'active' : '' ?>"><?= htmlspecialchars(panelShopT('nav_vouchers'), ENT_QUOTES, 'UTF-8') ?></a>
    <a href="audit_log.php?export=csv<?= $actionFilter !== '' ? '&action=' . rawurlencode($actionFilter) : '' ?>" class="ui-btn-sm" style="margin-inline-start:auto"><?= htmlspecialchars(panelShopT('export_csv'), ENT_QUOTES, 'UTF-8') ?></a>
</div>

<div class="card fade-up">
    <div class="tbl-wrap">
        <table>
            <thead><tr><th><?= htmlspecialchars(panelShopT('al_time'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('al_admin'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('al_target'), ENT_QUOTES, 'UTF-8') ?></th><th>IP</th><th><?= htmlspecialchars(panelShopT('al_details'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
            <tbody>
            <?php if (empty($logs)): ?><tr><td colspan="6"><div class="empty" style="padding:20px"><p><?= htmlspecialchars(panelShopT('al_empty'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
            <?php else: foreach ($logs as $row): ?>
                <tr>
                    <td class="cf"><?= htmlspecialchars((string) $row['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $row['admin_user'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><span class="tag tag-info"><?= htmlspecialchars((string) $row['action'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td class="cm cf"><?= htmlspecialchars($row['target_type'] . ':' . $row['target_id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="cm cf"><?= htmlspecialchars((string) ($row['ip_address'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="cm cf" style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars((string) ($row['metadata'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/inc/layout_foot.php'; ?>
