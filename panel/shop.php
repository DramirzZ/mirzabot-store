<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../shop/schema.php';
require_once __DIR__ . '/../shop/service.php';
require_once __DIR__ . '/../shop/supplier_client.php';
require_once __DIR__ . '/../shop/i18n.php';
require_auth();
shopEnsureSchema($pdo);

$tab = $_GET['tab'] ?? 'products';
if (!in_array($tab, ['products', 'suppliers', 'orders'], true)) {
    $tab = 'products';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_category') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $desc = trim((string) ($_POST['description'] ?? ''));
        $parentId = max(0, (int) ($_POST['parent_id'] ?? 0));
        if ($name !== '') {
            $pdo->prepare("INSERT INTO shop_categories (name, parent_id, description, is_active) VALUES (?, ?, ?, 1)")->execute([$name, $parentId, $desc]);
            flash('success', $parentId > 0 ? 'زیردسته جدید اضافه شد.' : 'دسته‌بندی جدید اضافه شد.');
        }
        header('Location: shop.php?tab=products');
        exit;
    }

    if ($action === 'add_product') {
        $catId = (int) ($_POST['category_id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $price = max(0, (int) ($_POST['price'] ?? 0));
        $type = ($_POST['product_type'] ?? 'stock') === 'manual' ? 'manual' : 'stock';
        $desc = trim((string) ($_POST['description'] ?? ''));
        if ($catId > 0 && $name !== '') {
            $pdo->prepare("INSERT INTO shop_products (category_id, name, description, product_type, price, is_active) VALUES (?, ?, ?, ?, ?, 1)")
                ->execute([$catId, $name, $desc, $type, $price]);
            flash('success', 'محصول جدید ثبت شد.');
        }
        header('Location: shop.php?tab=products');
        exit;
    }

    if ($action === 'add_stock') {
        $prodId = (int) ($_POST['product_id'] ?? 0);
        $rawLines = (string) ($_POST['items'] ?? '');
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $rawLines)), fn($l) => $l !== ''));
        if ($prodId > 0 && !empty($lines)) {
            $ins = $pdo->prepare("INSERT INTO shop_stock_items (product_id, item_data, is_sold) VALUES (?, ?, 0)");
            foreach ($lines as $line) {
                $ins->execute([$prodId, $line]);
            }
            require_once __DIR__ . '/../shop/features.php';
            panel_audit_log($pdo, (string) ($_SESSION['admin_user'] ?? 'admin'), 'stock_upload', 'shop_product', (string) $prodId, ['count' => count($lines)]);
            flash('success', count($lines) . ' آیتم به انبار اضافه شد.');
        }
        header('Location: shop.php?tab=products');
        exit;
    }

    if ($action === 'toggle_product') {
        $pid = (int) ($_POST['product_id'] ?? 0);
        if ($pid > 0) {
            $pdo->prepare("UPDATE shop_products SET is_active = IF(is_active=1, 0, 1) WHERE id = ?")->execute([$pid]);
            flash('success', 'وضعیت محصول تغییر کرد.');
        }
        header('Location: shop.php?tab=products');
        exit;
    }

    if ($action === 'bulk_products') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        $op = (string) ($_POST['op'] ?? '');
        $val = trim((string) ($_POST['value'] ?? ''));
        if (empty($ids)) {
            flash('error', 'هیچ محصولی انتخاب نشده است.');
            header('Location: shop.php?tab=products');
            exit;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        try {
            if ($op === 'category') {
                $catId = (int) $val;
                if ($catId <= 0) {
                    flash('error', 'دسته‌بندی مقصد معتبر نیست.');
                    header('Location: shop.php?tab=products');
                    exit;
                }
                $pdo->prepare("UPDATE shop_products SET category_id = ? WHERE id IN ($in)")->execute(array_merge([$catId], $ids));
                flash('success', count($ids) . ' محصول به دسته‌بندی جدید منتقل شد.');
            } elseif ($op === 'status') {
                $active = $val === 'disable' ? 0 : 1;
                $pdo->prepare("UPDATE shop_products SET is_active = ? WHERE id IN ($in)")->execute(array_merge([$active], $ids));
                flash('success', 'وضعیت ' . count($ids) . ' محصول به‌روزرسانی شد.');
            } elseif ($op === 'price_percent') {
                if (!preg_match('/^-?\d{1,3}(\.\d+)?$/', $val) || (float) $val <= -100) {
                    flash('error', 'درصد تغییر قیمت نامعتبر است (مثلاً 10 یا -15).');
                    header('Location: shop.php?tab=products');
                    exit;
                }
                $factor = 1.0 + ((float) $val / 100.0);
                $sel = $pdo->prepare("SELECT id, price FROM shop_products WHERE id IN ($in)");
                $sel->execute($ids);
                $upd = $pdo->prepare("UPDATE shop_products SET price = ? WHERE id = ?");
                $pdo->beginTransaction();
                foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $newPrice = max(0, (int) round(((float) $row['price']) * $factor));
                    $upd->execute([$newPrice, (int) $row['id']]);
                }
                $pdo->commit();
                flash('success', 'قیمت ' . count($ids) . ' محصول به‌روزرسانی شد.');
            } elseif ($op === 'delete') {
                $pdo->prepare("DELETE FROM shop_stock_items WHERE product_id IN ($in) AND is_sold = 0")->execute($ids);
                $pdo->prepare("DELETE FROM shop_products WHERE id IN ($in)")->execute($ids);
                flash('success', count($ids) . ' محصول حذف شد.');
            } else {
                flash('error', 'عملیات گروهی نامعتبر است.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('error', 'خطا در ویرایش گروهی: ' . $e->getMessage());
        }
        header('Location: shop.php?tab=products');
        exit;
    }

    if ($action === 'add_supplier') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? '')), '/');
        $apiKey = trim((string) ($_POST['api_key'] ?? ''));
        $rateMode = ($_POST['rate_mode'] ?? 'manual') === 'auto_usdt' ? 'auto_usdt' : 'manual';
        $rate = max(0.0001, (float) ($_POST['currency_rate'] ?? 1));
        if ($rateMode === 'auto_usdt') {
            $live = supplierFetchLiveUsdtToman();
            if (!empty($live['ok'])) {
                $rate = (float) $live['rate'];
            }
        }
        $mType = ($_POST['markup_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $mVal = (float) ($_POST['markup_value'] ?? 20);
        if ($name !== '' && $baseUrl !== '' && $apiKey !== '') {
            $pdo->prepare("INSERT INTO shop_suppliers (name, base_url, api_key, currency_rate, rate_mode, default_markup_type, default_markup_value, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)")
                ->execute([$name, $baseUrl, $apiKey, $rate, $rateMode, $mType, $mVal]);
            $supId = (int) $pdo->lastInsertId();
            $sync = supplierSyncProducts($pdo, $supId);
            if (!empty($sync['ok'])) {
                $rateInfo = !empty($sync['rate']) ? ' | نرخ: ' . number_format((float) $sync['rate']) . ' تومان' : '';
                flash('success', "تأمین‌کننده ثبت و همگام‌سازی شد ({$sync['synced']} محصول{$rateInfo}).");
            } else {
                flash('warning', 'تأمین‌کننده ذخیره شد اما خطا در همگام‌سازی اولیه: ' . ($sync['error'] ?? ''));
            }
        }
        header('Location: shop.php?tab=suppliers');
        exit;
    }

    if ($action === 'sync_supplier') {
        $supId = (int) ($_POST['supplier_id'] ?? 0);
        $res = supplierSyncProducts($pdo, $supId);
        if (!empty($res['ok'])) {
            $src = ($res['rate_source'] ?? 'manual') !== 'manual' ? " | نرخ تتر: " . number_format((float) $res['rate']) . " تومان ({$res['rate_source']})" : '';
            flash('success', "همگام‌سازی موفق: {$res['synced']} محصول به‌روزرسانی شد{$src}.");
        } else {
            flash('error', 'خطا در همگام‌سازی: ' . ($res['error'] ?? ''));
        }
        header('Location: shop.php?tab=suppliers');
        exit;
    }

    if ($action === 'toggle_rate_mode') {
        $supId = (int) ($_POST['supplier_id'] ?? 0);
        if ($supId > 0) {
            $pdo->prepare("UPDATE shop_suppliers SET rate_mode = IF(rate_mode='auto_usdt', 'manual', 'auto_usdt') WHERE id = ?")->execute([$supId]);
            $res = supplierSyncProducts($pdo, $supId);
            $extra = !empty($res['ok']) ? " (نرخ فعلی: " . number_format((float) $res['rate']) . " تومان)" : '';
            flash('success', "حالت نرخ ارز تغییر کرد و قیمت‌ها به‌روزرسانی شد{$extra}.");
        }
        header('Location: shop.php?tab=suppliers');
        exit;
    }

    if ($action === 'update_supplier') {
        $supId = (int) ($_POST['supplier_id'] ?? 0);
        $rateMode = ($_POST['rate_mode'] ?? 'manual') === 'auto_usdt' ? 'auto_usdt' : 'manual';
        $rate = max(0.0001, (float) ($_POST['currency_rate'] ?? 1));
        $mType = ($_POST['markup_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $mVal = (float) ($_POST['markup_value'] ?? 0);
        $apiKey = trim((string) ($_POST['api_key'] ?? ''));
        if ($supId > 0) {
            if ($apiKey !== '') {
                $pdo->prepare("UPDATE shop_suppliers SET currency_rate=?, rate_mode=?, default_markup_type=?, default_markup_value=?, api_key=? WHERE id=?")
                    ->execute([$rate, $rateMode, $mType, $mVal, $apiKey, $supId]);
            } else {
                $pdo->prepare("UPDATE shop_suppliers SET currency_rate=?, rate_mode=?, default_markup_type=?, default_markup_value=? WHERE id=?")
                    ->execute([$rate, $rateMode, $mType, $mVal, $supId]);
            }
            $res = supplierSyncProducts($pdo, $supId);
            flash('success', 'تنظیمات تأمین‌کننده ذخیره و قیمت‌ها همگام‌سازی شد' . (!empty($res['ok']) ? " ({$res['synced']} محصول)" : '') . '.');
        }
        header('Location: shop.php?tab=suppliers');
        exit;
    }

    if ($action === 'delete_supplier') {
        $supId = (int) ($_POST['supplier_id'] ?? 0);
        if ($supId > 0) {
            $pdo->prepare("DELETE FROM shop_suppliers WHERE id = ?")->execute([$supId]);
            flash('success', 'تأمین‌کننده حذف شد.');
        }
        header('Location: shop.php?tab=suppliers');
        exit;
    }

    if ($action === 'fulfill_order') {
        $code = trim((string) ($_POST['order_code'] ?? ''));
        $delivery = trim((string) ($_POST['delivery_data'] ?? ''));
        if ($code !== '' && $delivery !== '') {
            $done = shopCompleteManualOrder($pdo, $code, $delivery);
            if ($done) {
                require_once __DIR__ . '/../shop/features.php';
                panel_audit_log($pdo, (string) ($_SESSION['admin_user'] ?? 'admin'), 'order_fulfill', 'shop_order', $code);
                shopEmitOrderWebhook($pdo, $done, 'order.completed');
                $buyer = select("user", "*", "id", $done['user_id'], "select") ?: [];
                sendmessage($done['user_id'], shopT('order_completed', $buyer, [
                    'code' => $done['order_code'],
                    'name' => htmlspecialchars($done['product_name'], ENT_QUOTES, 'UTF-8'),
                    'price' => number_format((int) $done['total_price']),
                    'delivery' => htmlspecialchars($delivery, ENT_QUOTES, 'UTF-8'),
                ]), null, 'HTML');
                flash('success', "سفارش {$code} تکمیل و برای کاربر در تلگرام ارسال شد.");
            }
        }
        header('Location: shop.php?tab=orders');
        exit;
    }

    if ($action === 'refund_order') {
        $code = trim((string) ($_POST['order_code'] ?? ''));
        $ord = db_fetch($pdo, "SELECT * FROM shop_orders WHERE order_code = ?", [$code]);
        if ($ord && shopRefundOrder($pdo, $code, 'Refunded by admin')) {
            require_once __DIR__ . '/../shop/features.php';
            panel_audit_log($pdo, (string) ($_SESSION['admin_user'] ?? 'admin'), 'order_refund', 'shop_order', $code, ['amount' => (int) $ord['total_price']]);
            $ord['status'] = 'refunded';
            shopEmitOrderWebhook($pdo, $ord, 'order.refunded');
            $buyer = select("user", "*", "id", $ord['user_id'], "select") ?: [];
            sendmessage($ord['user_id'], shopT('order_failed_refunded', $buyer, [
                'error' => 'Cancelled by admin',
                'price' => number_format((int) $ord['total_price']),
            ]), null, 'HTML');
            flash('success', "سفارش {$code} لغو و مبلغ به کیف پول کاربر برگشت داده شد.");
        }
        header('Location: shop.php?tab=orders');
        exit;
    }
}

$categories = $pdo->query("SELECT * FROM shop_categories ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
if ($tab === 'orders' && ($_GET['export'] ?? '') === 'csv') {
    require_once __DIR__ . '/../shop/features.php';
    $csvRows = db_fetchAll($pdo, "SELECT order_code, user_id, product_name, quantity, total_price, discount_code, discount_amount, status, source, created_at FROM shop_orders ORDER BY id DESC LIMIT 5000");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="shop_orders_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['order_code', 'user_id', 'product_name', 'quantity', 'total_price', 'discount_code', 'discount_amount', 'status', 'source', 'created_at']);
    foreach ($csvRows as $r) {
        fputcsv($out, array_map('csv_safe_cell', array_values($r)));
    }
    fclose($out);
    exit;
}
$shopCatById = [];
foreach ($categories as $sc) {
    $shopCatById[(int) $sc['id']] = $sc;
}
$shopCatLabels = [];
foreach ($categories as $sc) {
    $cid = (int) $sc['id'];
    $pid = (int) ($sc['parent_id'] ?? 0);
    $shopCatLabels[$cid] = ($pid > 0 && isset($shopCatById[$pid]))
        ? ($shopCatById[$pid]['name'] . ' ↳ ' . $sc['name'])
        : $sc['name'];
}
$products = $pdo->query("
    SELECT p.*, c.name AS cat_name,
      (SELECT COUNT(*) FROM shop_stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS local_stock
    FROM shop_products p
    LEFT JOIN shop_categories c ON c.id = p.category_id
    ORDER BY p.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
$suppliers = $pdo->query("
    SELECT s.*, (SELECT COUNT(*) FROM shop_products p WHERE p.supplier_id = s.id) AS prod_count
    FROM shop_suppliers s ORDER BY s.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
$orders = $pdo->query("SELECT * FROM shop_orders ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = $panelLang === 'fa' ? 'فروشگاه محصولات و تأمین‌کننده‌های API' : 'Digital Shop & API Suppliers';
$pageLede = $panelLang === 'fa'
    ? 'مدیریت دسته‌بندی‌ها، محصولات انباری/دستی، دریافت خودکار محصول و موجودی از API خارجی و مدیریت سفارش‌ها'
    : 'Manage digital categories, stock/manual products, external API suppliers with % or fixed markup, and orders.';
$activeNav = 'shop';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="range-tabs fade-up">
    <a href="?tab=products" class="<?= $tab === 'products' ? 'active' : '' ?>">📦 <?= $panelLang === 'fa' ? 'محصولات و انبار' : 'Products & Stock' ?> (<?= count($products) ?>)</a>
    <a href="?tab=suppliers" class="<?= $tab === 'suppliers' ? 'active' : '' ?>">🔗 <?= $panelLang === 'fa' ? 'تأمین‌کننده‌های API خارجی' : 'External API Suppliers' ?> (<?= count($suppliers) ?>)</a>
    <a href="?tab=orders" class="<?= $tab === 'orders' ? 'active' : '' ?>">🧾 <?= $panelLang === 'fa' ? 'سفارش‌های فروشگاه' : 'Shop Orders' ?> (<?= count($orders) ?>)</a>
</div>

<?php if ($tab === 'products'): ?>
<div class="two-col fade-up" style="margin-bottom:18px">
    <div class="card">
        <div class="card-head"><div class="card-title">➕ افزودن دسته‌بندی و محصول</div></div>
        <div class="card-body" style="display:flex;flex-direction:column;gap:18px">
            <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="add_category">
                <input type="text" name="name" class="input" style="flex:1;min-width:160px" placeholder="نام دسته‌بندی یا زیردسته جدید" required>
                <select name="parent_id" class="select" style="max-width:190px">
                    <option value="0">— دسته اصلی —</option>
                    <?php foreach ($categories as $c): if ((int) ($c['parent_id'] ?? 0) !== 0) continue; ?>
                        <option value="<?= (int) $c['id'] ?>">زیرمجموعه: <?= htmlspecialchars($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-ghost">➕ ساخت دسته</button>
            </form>

            <form method="POST" class="form-grid" style="border-top:1px solid var(--bd);padding-top:16px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="add_product">
                <div class="field">
                    <label>دسته‌بندی</label>
                    <select name="category_id" class="select" required>
                        <?php foreach ($categories as $c): $cid = (int) $c['id']; ?>
                            <option value="<?= $cid ?>"><?= htmlspecialchars($shopCatLabels[$cid] ?? $c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label>نوع تحویل</label>
                    <select name="product_type" class="select">
                        <option value="stock">تحویل آنی از انبار (Stock)</option>
                        <option value="manual">انجام دستی توسط ادمین (Manual)</option>
                    </select>
                </div>
                <div class="field">
                    <label>نام محصول</label>
                    <input type="text" name="name" class="input" required>
                </div>
                <div class="field">
                    <label>قیمت (تومان)</label>
                    <input type="number" name="price" class="input" min="0" required>
                </div>
                <div class="field full">
                    <label>توضیحات</label>
                    <input type="text" name="description" class="input" placeholder="توضیحات کوتاه نمایشی در ربات">
                </div>
                <div class="field full">
                    <button type="submit" class="btn btn-primary">💾 افزودن محصول</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><div class="card-title">📥 شارژ گروهی انبار (کد / اکانت)</div></div>
        <div class="card-body">
            <form method="POST" style="display:flex;flex-direction:column;gap:12px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="add_stock">
                <div class="field">
                    <label>انتخاب محصول انباری</label>
                    <select name="product_id" class="select" required>
                        <?php foreach ($products as $p): if ($p['product_type'] !== 'stock') continue; ?>
                            <option value="<?= (int) $p['id'] ?>">#<?= (int) $p['id'] ?> — <?= htmlspecialchars($p['name']) ?> (موجودی: <?= (int) $p['local_stock'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label>آیتم‌ها (هر اکانت یا کد در یک خط جدا)</label>
                    <textarea name="items" class="textarea" rows="6" dir="ltr" placeholder="email1@mail.com:pass1&#10;email2@mail.com:pass2" required></textarea>
                </div>
                <button type="submit" class="btn btn-primary">📥 افزودن به انبار</button>
            </form>
        </div>
    </div>
</div>

<form method="POST" id="shopBulkForm" class="card fade-up" style="margin-bottom:14px;display:none;border-color:var(--accent)">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="action" value="bulk_products">
    <div id="shopBulkIds"></div>
    <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <b style="align-self:center"><span id="shopSelCount">0</span> محصول انتخاب شده</b>
        <div class="field" style="margin:0">
            <label>عملیات گروهی</label>
            <select name="op" id="shopBulkOp" class="select" style="min-width:210px">
                <option value="category">📁 تغییر دسته‌بندی</option>
                <option value="status">⚡ تغییر وضعیت (فعال/غیرفعال)</option>
                <option value="price_percent">💰 تغییر درصدی قیمت (+/- %)</option>
                <option value="delete">🗑 حذف گروهی</option>
            </select>
        </div>
        <div class="field shop-bulk-val" data-op="category" style="margin:0">
            <label>دسته‌بندی مقصد</label>
            <select name="value" class="select">
                <?php foreach ($categories as $c): $cid = (int) $c['id']; ?>
                    <option value="<?= $cid ?>"><?= htmlspecialchars($shopCatLabels[$cid] ?? $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field shop-bulk-val" data-op="status" style="margin:0;display:none">
            <label>وضعیت جدید</label>
            <select name="value" class="select" disabled>
                <option value="active">فعال</option>
                <option value="disable">غیرفعال</option>
            </select>
        </div>
        <div class="field shop-bulk-val" data-op="price_percent" style="margin:0;display:none">
            <label>درصد تغییر (مثلاً 10 یا -15)</label>
            <input type="number" step="any" name="value" class="input" style="max-width:170px" placeholder="+10 یا -15" disabled>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">✅ اعمال روی انتخاب‌شده‌ها</button>
        <button type="button" class="btn btn-ghost btn-sm" id="shopBulkClear">لغو انتخاب</button>
    </div>
</form>

<div class="card fade-up">
    <div class="card-head" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
        <div class="card-title">لیست محصولات فروشگاه</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <select id="shopCatFilter" class="select" style="padding:6px 10px;min-width:150px">
                <option value="">همه دسته‌بندی‌ها</option>
                <?php foreach ($categories as $c): $cid = (int) $c['id']; ?>
                    <option value="<?= $cid ?>"><?= htmlspecialchars($shopCatLabels[$cid] ?? $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" id="shopSearchInput" class="input" style="padding:6px 10px;width:190px" placeholder="جستجو در نام محصول...">
        </div>
    </div>
    <div class="tbl-wrap">
        <table class="tbl-md" id="shopProdTbl">
            <thead><tr><th style="width:36px"><input type="checkbox" id="shopSelAll" title="انتخاب همه موارد نمایش‌داده‌شده"></th><th>#</th><th>نام محصول</th><th>دسته</th><th>نوع</th><th>قیمت (تومان)</th><th>موجودی</th><th>وضعیت</th></tr></thead>
            <tbody>
                <?php if (empty($products)): ?>
                    <tr><td colspan="8" class="empty"><p>هنوز محصولی ثبت نشده است.</p></td></tr>
                <?php else: foreach ($products as $p):
                    $stk = $p['product_type'] === 'manual' ? '∞' : ($p['product_type'] === 'supplier_api' ? (int) $p['supplier_stock'] : (int) $p['local_stock']);
                ?>
                    <tr data-cat="<?= (int) $p['category_id'] ?>" data-name="<?= htmlspecialchars(mb_strtolower((string) $p['name'], 'UTF-8')) ?>">
                        <td><input type="checkbox" class="shopSelRow" value="<?= (int) $p['id'] ?>"></td>
                        <td class="cm"><?= (int) $p['id'] ?></td>
                        <td class="cs"><?= htmlspecialchars($p['name']) ?></td>
                        <td><span class="tag tag-plain"><?= htmlspecialchars((string) ($shopCatLabels[(int) $p['category_id']] ?? $p['cat_name'] ?? '—')) ?></span></td>
                        <td><span class="tag tag-info"><?= htmlspecialchars($p['product_type']) ?></span></td>
                        <td class="cn"><?= number_format((int) $p['price']) ?></td>
                        <td class="cn"><?= $stk ?></td>
                        <td>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="toggle_product">
                                <input type="hidden" name="product_id" value="<?= (int) $p['id'] ?>">
                                <button type="submit" class="tag <?= $p['is_active'] ? 'tag-ok' : 'tag-plain' ?>" style="border:0;cursor:pointer">
                                    <?= $p['is_active'] ? 'فعال' : 'غیرفعال' ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function(){
    var form = document.getElementById('shopBulkForm');
    var opSel = document.getElementById('shopBulkOp');
    var idsBox = document.getElementById('shopBulkIds');
    var cntEl = document.getElementById('shopSelCount');
    var selAll = document.getElementById('shopSelAll');
    var clearBtn = document.getElementById('shopBulkClear');
    var catFilter = document.getElementById('shopCatFilter');
    var searchInp = document.getElementById('shopSearchInput');
    if (!form || !opSel) return;

    function rows(){ return Array.from(document.querySelectorAll('#shopProdTbl tbody tr[data-cat]')); }
    function visibleChecks(){
        return rows().filter(function(r){ return r.style.display !== 'none'; })
            .map(function(r){ return r.querySelector('.shopSelRow'); }).filter(Boolean);
    }
    function checkedIds(){
        return Array.from(document.querySelectorAll('.shopSelRow:checked')).map(function(c){ return c.value; });
    }
    function syncBar(){
        var ids = checkedIds();
        cntEl.textContent = ids.length;
        form.style.display = ids.length ? '' : 'none';
        idsBox.innerHTML = ids.map(function(id){ return '<input type="hidden" name="ids[]" value="' + id + '">'; }).join('');
        var vis = visibleChecks();
        if (selAll) selAll.checked = vis.length > 0 && vis.every(function(c){ return c.checked; });
    }
    function syncOp(){
        var op = opSel.value;
        document.querySelectorAll('.shop-bulk-val').forEach(function(box){
            var show = box.getAttribute('data-op') === op;
            box.style.display = show ? '' : 'none';
            box.querySelectorAll('input,select').forEach(function(el){ el.disabled = !show; });
        });
    }
    function applyFilter(){
        var cat = catFilter ? catFilter.value : '';
        var q = searchInp ? searchInp.value.trim().toLowerCase() : '';
        rows().forEach(function(r){
            var okCat = !cat || r.getAttribute('data-cat') === cat;
            var okQ = !q || (r.getAttribute('data-name') || '').indexOf(q) !== -1;
            r.style.display = (okCat && okQ) ? '' : 'none';
        });
        syncBar();
    }

    document.addEventListener('change', function(e){
        if (e.target.classList && e.target.classList.contains('shopSelRow')) syncBar();
    });
    if (selAll) selAll.addEventListener('change', function(){
        visibleChecks().forEach(function(c){ c.checked = selAll.checked; });
        syncBar();
    });
    if (clearBtn) clearBtn.addEventListener('click', function(){
        document.querySelectorAll('.shopSelRow').forEach(function(c){ c.checked = false; });
        if (selAll) selAll.checked = false;
        syncBar();
    });
    opSel.addEventListener('change', syncOp);
    if (catFilter) catFilter.addEventListener('change', applyFilter);
    if (searchInp) searchInp.addEventListener('input', applyFilter);
    form.addEventListener('submit', function(e){
        var ids = checkedIds();
        if (!ids.length) { e.preventDefault(); return; }
        var msg = opSel.value === 'delete'
            ? ('حذف دائمی ' + ids.length + ' محصول انتخاب‌شده؟')
            : ('اعمال تغییر روی ' + ids.length + ' محصول انتخاب‌شده؟');
        if (!confirm(msg)) e.preventDefault();
    });
    syncOp();
})();
</script>

<?php elseif ($tab === 'suppliers'):
    $liveUsdt = supplierFetchLiveUsdtToman();
?>
<div class="card fade-up" style="margin-bottom:18px">
    <div class="card-head">
        <div>
            <div class="card-title">🔗 افزودن تأمین‌کننده API خارجی</div>
            <div class="card-subtitle">دریافت خودکار لیست محصولات و موجودی از API خارجی، تبدیل ارز آنلاین (تتر) یا دستی و اعمال سود درصدی یا مقداری</div>
        </div>
        <?php if (!empty($liveUsdt['ok'])): ?>
            <span class="tag tag-ok">⚡ نرخ لحظه‌ای تتر: <?= number_format((int) $liveUsdt['rate']) ?> تومان (<?= htmlspecialchars($liveUsdt['source']) ?>)</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="POST" class="form-grid">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="add_supplier">
            <div class="field"><label>نام تأمین‌کننده</label><input type="text" name="name" class="input" placeholder="مثلاً API Supplier 1" required></div>
            <div class="field"><label>Base URL</label><input type="url" name="base_url" class="input" dir="ltr" placeholder="https://api.example.com" required></div>
            <div class="field full"><label>X-API-Key</label><input type="password" name="api_key" class="input" dir="ltr" placeholder="API Key..." required></div>
            <div class="field">
                <label>منبع نرخ ارز</label>
                <select name="rate_mode" id="rate_mode_select" class="select" onchange="document.getElementById('manual_rate_input').disabled = (this.value === 'auto_usdt')">
                    <option value="auto_usdt" selected>⚡ خودکار آنلاین (نرخ لحظه‌ای تتر به تومان)</option>
                    <option value="manual">✏️ دستی (عدد ثابت)</option>
                </select>
            </div>
            <div class="field"><label>نرخ تبدیل ارز دستی (در حالت آنلاین خودکار پر می‌شود)</label><input type="number" step="0.01" id="manual_rate_input" name="currency_rate" class="input" value="<?= !empty($liveUsdt['ok']) ? (int) $liveUsdt['rate'] : 65000 ?>" disabled></div>
            <div class="field">
                <label>نوع سود روی قیمت</label>
                <select name="markup_type" class="select">
                    <option value="percent">درصدی (%)</option>
                    <option value="fixed">مقدار ثابت (تومان)</option>
                </select>
            </div>
            <div class="field"><label>مقدار سود (مثلاً 20 برای ۲۰٪ یا 50000 تومان)</label><input type="number" step="0.01" name="markup_value" class="input" value="20" required></div>
            <div class="field full"><button type="submit" class="btn btn-primary">🔗 ثبت و همگام‌سازی آنی محصولات</button></div>
        </form>
    </div>
</div>

<div class="card fade-up">
    <div class="card-head"><div class="card-title">تأمین‌کننده‌های متصل</div></div>
    <div class="tbl-wrap">
        <table class="tbl-lg">
            <thead><tr><th>نام</th><th>Base URL</th><th>نرخ ارز</th><th>سود</th><th>محصولات</th><th>آخرین سینک</th><th>عملیات</th></tr></thead>
            <tbody>
                <?php if (empty($suppliers)): ?>
                    <tr><td colspan="7" class="empty"><p>هنوز تأمین‌کننده API ثبت نشده است.</p></td></tr>
                <?php else: foreach ($suppliers as $s):
                    $isAutoRate = ($s['rate_mode'] ?? 'manual') === 'auto_usdt';
                ?>
                    <tr>
                        <td class="cs"><?= htmlspecialchars($s['name']) ?></td>
                        <td class="cm"><?= htmlspecialchars($s['base_url']) ?></td>
                        <td class="cn">
                            <?= number_format((float) $s['currency_rate']) ?>
                            <div style="margin-top:4px">
                                <span class="tag <?= $isAutoRate ? 'tag-ok' : 'tag-plain' ?>"><?= $isAutoRate ? '⚡ تتر آنلاین' : 'دستی' ?></span>
                            </div>
                        </td>
                        <td><span class="tag tag-info"><?= $s['default_markup_type'] === 'fixed' ? (number_format((float) $s['default_markup_value']) . ' تومان') : ((float) $s['default_markup_value'] . '%') ?></span></td>
                        <td class="cn"><?= (int) $s['prod_count'] ?></td>
                        <td class="cf"><?= htmlspecialchars((string) ($s['last_sync_at'] ?: '—')) ?></td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap">
                                <form method="POST" style="display:inline">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="action" value="toggle_rate_mode">
                                    <input type="hidden" name="supplier_id" value="<?= (int) $s['id'] ?>">
                                    <button type="submit" class="btn btn-ghost btn-sm" title="تغییر بین نرخ تتر آنلاین و دستی"><?= $isAutoRate ? '✏️ دستی کن' : '⚡ تتر آنلاین' ?></button>
                                </form>
                                <form method="POST" style="display:inline">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="action" value="sync_supplier">
                                    <input type="hidden" name="supplier_id" value="<?= (int) $s['id'] ?>">
                                    <button type="submit" class="btn btn-primary btn-sm">🔄 سینک</button>
                                </form>
                                <form method="POST" style="display:inline" onsubmit="return confirm('حذف تأمین‌کننده؟')">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="action" value="delete_supplier">
                                    <input type="hidden" name="supplier_id" value="<?= (int) $s['id'] ?>">
                                    <button type="submit" class="btn btn-no btn-sm">🗑</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<div class="card fade-up">
    <div class="card-head"><div class="card-title">🧾 سفارش‌های فروشگاه (ربات و REST API)</div></div>
    <div class="tbl-wrap">
        <table class="tbl-lg">
            <thead><tr><th>کد سفارش</th><th>کاربر</th><th>محصول</th><th>مبلغ</th><th>منبع</th><th>وضعیت</th><th>عملیات دستی</th></tr></thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr><td colspan="7" class="empty"><p>هنوز سفارشی ثبت نشده است.</p></td></tr>
                <?php else: foreach ($orders as $o): ?>
                    <tr>
                        <td class="cm"><?= htmlspecialchars($o['order_code']) ?></td>
                        <td class="cm"><?= htmlspecialchars($o['user_id']) ?></td>
                        <td class="cs"><?= htmlspecialchars($o['product_name']) ?></td>
                        <td class="cn"><?= number_format((int) $o['total_price']) ?></td>
                        <td><span class="tag tag-plain"><?= htmlspecialchars($o['source']) ?></span></td>
                        <td><span class="tag <?= $o['status'] === 'completed' ? 'tag-ok' : ($o['status'] === 'manual_pending' ? 'tag-warn' : 'tag-no') ?>"><?= htmlspecialchars($o['status']) ?></span></td>
                        <td>
                            <?php if ($o['status'] === 'manual_pending'): ?>
                                <form method="POST" style="display:flex;gap:6px;align-items:center">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="action" value="fulfill_order">
                                    <input type="hidden" name="order_code" value="<?= htmlspecialchars($o['order_code']) ?>">
                                    <input type="text" name="delivery_data" class="input" style="padding:5px 8px;width:160px" placeholder="اطلاعات تحویل..." required>
                                    <button type="submit" class="btn btn-ok btn-sm">✅ تحویل</button>
                                </form>
                                <form method="POST" style="display:inline;margin-top:4px">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="action" value="refund_order">
                                    <input type="hidden" name="order_code" value="<?= htmlspecialchars($o['order_code']) ?>">
                                    <button type="submit" class="btn btn-no btn-sm">❌ استرداد</button>
                                </form>
                            <?php else: ?>
                                <span class="cf">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
