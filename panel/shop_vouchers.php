<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/features.php';
require_auth();
shopEnsureFeatureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');
    $admin = (string) ($_SESSION['admin_user'] ?? 'admin');
    try {
        if ($action === 'add_voucher') {
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            if ($code === '') {
                $code = 'GIFT-' . strtoupper(bin2hex(random_bytes(3)));
            }
            $amount = max(0, (int) ($_POST['amount'] ?? 0));
            $maxUses = max(1, (int) ($_POST['max_uses'] ?? 1));
            $rawExp = trim((string) ($_POST['expires_at'] ?? ''));
            $expiresAt = $rawExp !== '' ? str_replace('T', ' ', $rawExp) : null;
            if ($amount <= 0) {
                flash('error', panelShopT('op_failed'));
            } else {
                db_query(
                    $pdo,
                    "INSERT INTO shop_vouchers (code, amount, max_uses, expires_at, is_active) VALUES (?, ?, ?, ?, 1)",
                    [$code, $amount, $maxUses, $expiresAt]
                );
                panel_audit_log($pdo, $admin, 'voucher_create', 'shop_voucher', $code, ['amount' => $amount, 'max_uses' => $maxUses]);
                flash('success', $code . ' ✅');
            }
        } elseif ($action === 'toggle_voucher') {
            $id = (int) ($_POST['voucher_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            db_query($pdo, "UPDATE shop_vouchers SET is_active = ? WHERE id = ?", [$active, $id]);
            panel_audit_log($pdo, $admin, $active ? 'voucher_enable' : 'voucher_disable', 'shop_voucher', (string) $id);
            flash('success', $active ? panelShopT('enable') : panelShopT('disable'));
        }
    } catch (Throwable $e) {
        error_log('panel shop_vouchers error: ' . $e->getMessage());
        flash('error', panelShopT('op_failed'));
    }
    header('Location: shop_vouchers.php');
    exit;
}

$vouchers = db_fetchAll($pdo, "SELECT * FROM shop_vouchers ORDER BY is_active DESC, id DESC LIMIT 100");
$pageTitle = panelShopT('vc_title');
$activeNav = 'shop_vouchers';
$csrf = csrf_token();
include __DIR__ . '/inc/layout_head.php';
?>
<div class="ui-stack">
    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('vc_issue'), ENT_QUOTES, 'UTF-8') ?></div></div>
        <form method="post" class="ui-form-grid">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_voucher">
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('vc_code_auto'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" name="code" placeholder="GIFT-XXXXXX"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('vc_amount'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" min="1" name="amount" required></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('vc_max_uses'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" min="1" name="max_uses" value="1"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_expires_opt'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" type="datetime-local" name="expires_at"></div>
            <div class="ui-field"><button class="ui-btn-sm primary" type="submit"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('vc_btn_create'), ENT_QUOTES, 'UTF-8') ?></button></div>
        </form>
    </div>

    <div class="card fade-up">
        <div class="tbl-wrap">
            <table>
                <thead><tr><th><?= htmlspecialchars(panelShopT('cp_code'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('vc_amount'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_usage'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_expires'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('status'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                <tbody>
                <?php if (empty($vouchers)): ?><tr><td colspan="6"><div class="empty" style="padding:20px"><p><?= htmlspecialchars(panelShopT('vc_empty'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
                <?php else: foreach ($vouchers as $v): ?>
                    <tr>
                        <td class="cm"><?= htmlspecialchars((string) $v['code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= number_format((int) $v['amount']) ?></td>
                        <td class="cn"><?= (int) $v['used_count'] ?> / <?= (int) $v['max_uses'] ?></td>
                        <td class="cf"><?= htmlspecialchars((string) ($v['expires_at'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="tag <?= (int) $v['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $v['is_active'] === 1 ? htmlspecialchars(panelShopT('active'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('off'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="toggle_voucher">
                                <input type="hidden" name="voucher_id" value="<?= (int) $v['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $v['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm" type="submit"><?= (int) $v['is_active'] === 1 ? htmlspecialchars(panelShopT('disable'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('enable'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php include __DIR__ . '/inc/layout_foot.php'; ?>
