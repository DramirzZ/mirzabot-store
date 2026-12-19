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
        if ($action === 'add_coupon') {
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            $dType = ($_POST['discount_type'] ?? '') === 'fixed' ? 'fixed' : 'percent';
            $dVal = max(0, (float) ($_POST['discount_value'] ?? 0));
            $maxUses = max(0, (int) ($_POST['max_uses'] ?? 0));
            $minOrder = max(0, (int) ($_POST['min_order_amount'] ?? 0));
            $prodId = (int) ($_POST['product_id'] ?? 0) ?: null;
            $catId = (int) ($_POST['category_id'] ?? 0) ?: null;
            $rawExp = trim((string) ($_POST['expires_at'] ?? ''));
            $expiresAt = $rawExp !== '' ? str_replace('T', ' ', $rawExp) : null;
            if ($code === '' || $dVal <= 0) {
                flash('error', panelShopT('op_failed'));
            } else {
                db_query(
                    $pdo,
                    "INSERT INTO shop_coupons (code, discount_type, discount_value, max_uses, product_id, category_id, min_order_amount, expires_at, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)",
                    [$code, $dType, $dVal, $maxUses, $prodId, $catId, $minOrder, $expiresAt]
                );
                panel_audit_log($pdo, $admin, 'coupon_create', 'shop_coupon', $code, ['type' => $dType, 'value' => $dVal]);
                flash('success', $code . ' ✅');
            }
        } elseif ($action === 'toggle_coupon') {
            $id = (int) ($_POST['coupon_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            db_query($pdo, "UPDATE shop_coupons SET is_active = ? WHERE id = ?", [$active, $id]);
            panel_audit_log($pdo, $admin, $active ? 'coupon_enable' : 'coupon_disable', 'shop_coupon', (string) $id);
            flash('success', $active ? panelShopT('enable') : panelShopT('disable'));
        } elseif ($action === 'add_flash') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $dType = ($_POST['discount_type'] ?? '') === 'fixed' ? 'fixed' : 'percent';
            $dVal = max(0, (float) ($_POST['discount_value'] ?? 0));
            $prodId = (int) ($_POST['product_id'] ?? 0) ?: null;
            $catId = (int) ($_POST['category_id'] ?? 0) ?: null;
            $startsAt = trim((string) ($_POST['starts_at'] ?? ''));
            $endsAt = trim((string) ($_POST['ends_at'] ?? ''));
            if ($title === '' || $dVal <= 0 || $startsAt === '' || $endsAt === '') {
                flash('error', panelShopT('op_failed'));
            } else {
                db_query(
                    $pdo,
                    "INSERT INTO shop_flash_sales (title, product_id, category_id, discount_type, discount_value, starts_at, ends_at, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)",
                    [$title, $prodId, $catId, $dType, $dVal, str_replace('T', ' ', $startsAt), str_replace('T', ' ', $endsAt)]
                );
                panel_audit_log($pdo, $admin, 'flash_sale_create', 'shop_flash_sale', $title, ['type' => $dType, 'value' => $dVal]);
                flash('success', $title . ' ✅');
            }
        } elseif ($action === 'toggle_flash') {
            $id = (int) ($_POST['flash_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            db_query($pdo, "UPDATE shop_flash_sales SET is_active = ? WHERE id = ?", [$active, $id]);
            panel_audit_log($pdo, $admin, $active ? 'flash_enable' : 'flash_disable', 'shop_flash_sale', (string) $id);
            flash('success', $active ? panelShopT('enable') : panelShopT('disable'));
        }
    } catch (Throwable $e) {
        error_log('panel shop_coupons error: ' . $e->getMessage());
        flash('error', panelShopT('op_failed'));
    }
    header('Location: shop_coupons.php');
    exit;
}

$coupons = db_fetchAll($pdo, "SELECT * FROM shop_coupons ORDER BY is_active DESC, id DESC LIMIT 100");
$flashSales = db_fetchAll($pdo, "SELECT * FROM shop_flash_sales ORDER BY is_active DESC, id DESC LIMIT 50");
$products = db_fetchAll($pdo, "SELECT id, name FROM shop_products ORDER BY id DESC");
$categories = db_fetchAll($pdo, "SELECT id, name FROM shop_categories ORDER BY id ASC");

$pageTitle = panelShopT('cp_title');
$activeNav = 'shop_coupons';
$csrf = csrf_token();
include __DIR__ . '/inc/layout_head.php';
?>
<div class="ui-stack">
    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('cp_create'), ENT_QUOTES, 'UTF-8') ?></div></div>
        <form method="post" class="ui-form-grid">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_coupon">
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_code'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" name="code" required placeholder="SUMMER20"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_type'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="discount_type"><option value="percent"><?= htmlspecialchars(panelShopT('percent'), ENT_QUOTES, 'UTF-8') ?></option><option value="fixed"><?= htmlspecialchars(panelShopT('fixed'), ENT_QUOTES, 'UTF-8') ?></option></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_value'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" step="0.01" min="0" name="discount_value" required></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_max_uses'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" min="0" name="max_uses" value="0"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_min_order'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" min="0" name="min_order_amount" value="0"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_product_opt'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="product_id"><option value=""><?= htmlspecialchars(panelShopT('all'), ENT_QUOTES, 'UTF-8') ?></option><?php foreach ($products as $p): ?><option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_cat_opt'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="category_id"><option value=""><?= htmlspecialchars(panelShopT('all'), ENT_QUOTES, 'UTF-8') ?></option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_expires_opt'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" type="datetime-local" name="expires_at"></div>
            <div class="ui-field"><button class="ui-btn-sm primary" type="submit"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('cp_btn_create'), ENT_QUOTES, 'UTF-8') ?></button></div>
        </form>
    </div>

    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('cp_list'), ENT_QUOTES, 'UTF-8') ?></div></div>
        <div class="tbl-wrap">
            <table>
                <thead><tr><th><?= htmlspecialchars(panelShopT('cp_code'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_discount'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_usage'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_min_order'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_expires'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('status'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                <tbody>
                <?php if (empty($coupons)): ?><tr><td colspan="7"><div class="empty" style="padding:20px"><p><?= htmlspecialchars(panelShopT('cp_empty'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
                <?php else: foreach ($coupons as $c): ?>
                    <tr>
                        <td class="cm"><?= htmlspecialchars((string) $c['code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= htmlspecialchars((string) $c['discount_value'], ENT_QUOTES, 'UTF-8') ?><?= $c['discount_type'] === 'percent' ? '%' : ' IRT' ?></td>
                        <td class="cn"><?= (int) $c['used_count'] ?> / <?= (int) $c['max_uses'] === 0 ? '∞' : (int) $c['max_uses'] ?></td>
                        <td class="cn"><?= number_format((int) $c['min_order_amount']) ?></td>
                        <td class="cf"><?= htmlspecialchars((string) ($c['expires_at'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="tag <?= (int) $c['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $c['is_active'] === 1 ? htmlspecialchars(panelShopT('active'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('off'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="toggle_coupon">
                                <input type="hidden" name="coupon_id" value="<?= (int) $c['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $c['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm" type="submit"><?= (int) $c['is_active'] === 1 ? htmlspecialchars(panelShopT('disable'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('enable'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('cp_flash_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
        <form method="post" class="ui-form-grid">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_flash">
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cc_col_title'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" name="title" required placeholder="Weekend Happy Hour"></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_type'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="discount_type"><option value="percent"><?= htmlspecialchars(panelShopT('percent'), ENT_QUOTES, 'UTF-8') ?></option><option value="fixed"><?= htmlspecialchars(panelShopT('fixed'), ENT_QUOTES, 'UTF-8') ?></option></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_value'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input tnum" type="number" step="0.01" min="0" name="discount_value" required></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_product_opt'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="product_id"><option value=""><?= htmlspecialchars(panelShopT('all'), ENT_QUOTES, 'UTF-8') ?></option><?php foreach ($products as $p): ?><option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_cat_opt'), ENT_QUOTES, 'UTF-8') ?></label><select class="ui-select" name="category_id"><option value=""><?= htmlspecialchars(panelShopT('all'), ENT_QUOTES, 'UTF-8') ?></option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_starts_at'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" type="datetime-local" name="starts_at" required></div>
            <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cp_ends_at'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" type="datetime-local" name="ends_at" required></div>
            <div class="ui-field"><button class="ui-btn-sm primary" type="submit"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('cp_btn_flash'), ENT_QUOTES, 'UTF-8') ?></button></div>
        </form>
        <?php if (!empty($flashSales)): ?>
        <div class="tbl-wrap" style="margin-top:14px">
            <table>
                <thead><tr><th><?= htmlspecialchars(panelShopT('cc_col_title'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_discount'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cp_window'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('status'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                <tbody>
                <?php foreach ($flashSales as $fs): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $fs['title'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= htmlspecialchars((string) $fs['discount_value'], ENT_QUOTES, 'UTF-8') ?><?= $fs['discount_type'] === 'percent' ? '%' : ' IRT' ?></td>
                        <td class="cf"><?= htmlspecialchars($fs['starts_at'] . ' → ' . $fs['ends_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="tag <?= (int) $fs['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $fs['is_active'] === 1 ? htmlspecialchars(panelShopT('active'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('off'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="toggle_flash">
                                <input type="hidden" name="flash_id" value="<?= (int) $fs['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $fs['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm" type="submit"><?= (int) $fs['is_active'] === 1 ? htmlspecialchars(panelShopT('disable'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('enable'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/inc/layout_foot.php'; ?>
