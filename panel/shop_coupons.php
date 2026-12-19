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
                flash('error', 'Coupon code and positive discount value are required.');
            } else {
                db_query(
                    $pdo,
                    "INSERT INTO shop_coupons (code, discount_type, discount_value, max_uses, product_id, category_id, min_order_amount, expires_at, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)",
                    [$code, $dType, $dVal, $maxUses, $prodId, $catId, $minOrder, $expiresAt]
                );
                panel_audit_log($pdo, $admin, 'coupon_create', 'shop_coupon', $code, ['type' => $dType, 'value' => $dVal]);
                flash('success', "Coupon {$code} created.");
            }
        } elseif ($action === 'toggle_coupon') {
            $id = (int) ($_POST['coupon_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            db_query($pdo, "UPDATE shop_coupons SET is_active = ? WHERE id = ?", [$active, $id]);
            panel_audit_log($pdo, $admin, $active ? 'coupon_enable' : 'coupon_disable', 'shop_coupon', (string) $id);
            flash('success', 'Coupon status updated.');
        } elseif ($action === 'add_flash') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $dType = ($_POST['discount_type'] ?? '') === 'fixed' ? 'fixed' : 'percent';
            $dVal = max(0, (float) ($_POST['discount_value'] ?? 0));
            $prodId = (int) ($_POST['product_id'] ?? 0) ?: null;
            $catId = (int) ($_POST['category_id'] ?? 0) ?: null;
            $startsAt = trim((string) ($_POST['starts_at'] ?? ''));
            $endsAt = trim((string) ($_POST['ends_at'] ?? ''));
            if ($title === '' || $dVal <= 0 || $startsAt === '' || $endsAt === '') {
                flash('error', 'Title, value, start time, and end time are required.');
            } else {
                db_query(
                    $pdo,
                    "INSERT INTO shop_flash_sales (title, product_id, category_id, discount_type, discount_value, starts_at, ends_at, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)",
                    [$title, $prodId, $catId, $dType, $dVal, str_replace('T', ' ', $startsAt), str_replace('T', ' ', $endsAt)]
                );
                panel_audit_log($pdo, $admin, 'flash_sale_create', 'shop_flash_sale', $title, ['type' => $dType, 'value' => $dVal]);
                flash('success', 'Flash sale scheduled.');
            }
        } elseif ($action === 'toggle_flash') {
            $id = (int) ($_POST['flash_id'] ?? 0);
            $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            db_query($pdo, "UPDATE shop_flash_sales SET is_active = ? WHERE id = ?", [$active, $id]);
            panel_audit_log($pdo, $admin, $active ? 'flash_enable' : 'flash_disable', 'shop_flash_sale', (string) $id);
            flash('success', 'Flash sale updated.');
        }
    } catch (Throwable $e) {
        error_log('panel shop_coupons error: ' . $e->getMessage());
        flash('error', 'Operation failed.');
    }
    header('Location: shop_coupons.php');
    exit;
}

$coupons = db_fetchAll($pdo, "SELECT * FROM shop_coupons ORDER BY is_active DESC, id DESC LIMIT 100");
$flashSales = db_fetchAll($pdo, "SELECT * FROM shop_flash_sales ORDER BY is_active DESC, id DESC LIMIT 50");
$products = db_fetchAll($pdo, "SELECT id, name FROM shop_products ORDER BY id DESC");
$categories = db_fetchAll($pdo, "SELECT id, name FROM shop_categories ORDER BY id ASC");

$pageTitle = $panelLang === 'fa' ? 'کد تخفیف و فروش ویژه' : ($panelLang === 'ar' ? 'القسائم والعروض السريعة' : 'Coupons & Flash Sales');
$activeNav = 'shop_coupons';
$csrf = csrf_token();
include __DIR__ . '/inc/layout_head.php';
?>
<div class="ui-stack">
    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= $panelLang === 'fa' ? 'ایجاد کد تخفیف فروشگاه' : 'Create Shop Coupon' ?></div></div>
        <form method="post" class="ui-form-grid">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_coupon">
            <div class="ui-field"><label>Code</label><input class="ui-input" name="code" required placeholder="SUMMER20"></div>
            <div class="ui-field"><label>Type</label><select class="ui-select" name="discount_type"><option value="percent">Percent (%)</option><option value="fixed">Fixed (Toman)</option></select></div>
            <div class="ui-field"><label>Value</label><input class="ui-input tnum" type="number" step="0.01" min="0" name="discount_value" required></div>
            <div class="ui-field"><label>Max Uses (0=∞)</label><input class="ui-input tnum" type="number" min="0" name="max_uses" value="0"></div>
            <div class="ui-field"><label>Min Order</label><input class="ui-input tnum" type="number" min="0" name="min_order_amount" value="0"></div>
            <div class="ui-field"><label>Product (optional)</label><select class="ui-select" name="product_id"><option value="">All</option><?php foreach ($products as $p): ?><option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label>Category (optional)</label><select class="ui-select" name="category_id"><option value="">All</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label>Expires (optional)</label><input class="ui-input" type="datetime-local" name="expires_at"></div>
            <div class="ui-field"><button class="ui-btn-sm primary" type="submit"><?= icon('plus', 14) ?> Create Coupon</button></div>
        </form>
    </div>

    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= $panelLang === 'fa' ? 'کدهای تخفیف' : 'Active & Past Coupons' ?></div></div>
        <div class="tbl-wrap">
            <table>
                <thead><tr><th>Code</th><th>Discount</th><th>Usage</th><th>Min</th><th>Expires</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php if (empty($coupons)): ?><tr><td colspan="7"><div class="empty" style="padding:20px"><p>No coupons yet.</p></div></td></tr>
                <?php else: foreach ($coupons as $c): ?>
                    <tr>
                        <td class="cm"><?= htmlspecialchars((string) $c['code'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= htmlspecialchars((string) $c['discount_value'], ENT_QUOTES, 'UTF-8') ?><?= $c['discount_type'] === 'percent' ? '%' : ' IRT' ?></td>
                        <td class="cn"><?= (int) $c['used_count'] ?> / <?= (int) $c['max_uses'] === 0 ? '∞' : (int) $c['max_uses'] ?></td>
                        <td class="cn"><?= number_format((int) $c['min_order_amount']) ?></td>
                        <td class="cf"><?= htmlspecialchars((string) ($c['expires_at'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="tag <?= (int) $c['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $c['is_active'] === 1 ? 'Active' : 'Off' ?></span></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="toggle_coupon">
                                <input type="hidden" name="coupon_id" value="<?= (int) $c['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $c['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm" type="submit"><?= (int) $c['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card fade-up">
        <div class="card-head"><div class="card-title"><?= $panelLang === 'fa' ? 'زمان‌بندی فروش ویژه (Flash Sale)' : 'Schedule Flash Sale / Happy Hour' ?></div></div>
        <form method="post" class="ui-form-grid">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_flash">
            <div class="ui-field"><label>Title</label><input class="ui-input" name="title" required placeholder="Weekend Happy Hour"></div>
            <div class="ui-field"><label>Type</label><select class="ui-select" name="discount_type"><option value="percent">Percent (%)</option><option value="fixed">Fixed (Toman)</option></select></div>
            <div class="ui-field"><label>Value</label><input class="ui-input tnum" type="number" step="0.01" min="0" name="discount_value" required></div>
            <div class="ui-field"><label>Product (optional)</label><select class="ui-select" name="product_id"><option value="">All</option><?php foreach ($products as $p): ?><option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label>Category (optional)</label><select class="ui-select" name="category_id"><option value="">All</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="ui-field"><label>Starts At</label><input class="ui-input" type="datetime-local" name="starts_at" required></div>
            <div class="ui-field"><label>Ends At</label><input class="ui-input" type="datetime-local" name="ends_at" required></div>
            <div class="ui-field"><button class="ui-btn-sm primary" type="submit"><?= icon('plus', 14) ?> Schedule Sale</button></div>
        </form>
        <?php if (!empty($flashSales)): ?>
        <div class="tbl-wrap" style="margin-top:14px">
            <table>
                <thead><tr><th>Title</th><th>Discount</th><th>Window</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($flashSales as $fs): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $fs['title'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= htmlspecialchars((string) $fs['discount_value'], ENT_QUOTES, 'UTF-8') ?><?= $fs['discount_type'] === 'percent' ? '%' : ' IRT' ?></td>
                        <td class="cf"><?= htmlspecialchars($fs['starts_at'] . ' → ' . $fs['ends_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="tag <?= (int) $fs['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $fs['is_active'] === 1 ? 'Active' : 'Off' ?></span></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="toggle_flash">
                                <input type="hidden" name="flash_id" value="<?= (int) $fs['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $fs['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm" type="submit"><?= (int) $fs['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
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
