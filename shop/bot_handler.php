<?php

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/service.php';
require_once __DIR__ . '/backup_importer.php';
require_once __DIR__ . '/menu_styles.php';

function shopBuildMainInlineMenu(PDO $pdo, array $user): string
{
    $callbackMap = [
        'btn_shop' => ['cb' => 'shop_cats', 'def' => shopT('btn_shop', $user), 'st' => 'primary'],
        'btn_orders' => ['cb' => 'shop_orders', 'def' => shopT('btn_orders', $user), 'st' => ''],
        'btn_recover' => ['cb' => 'shop_recover', 'def' => shopT('btn_recover', $user), 'st' => ''],
        'btn_apikey' => ['cb' => 'shop_apikey', 'def' => shopT('btn_apikey', $user), 'st' => ''],
    ];
    $layout = menuLayoutLoad('shop', menuDefaultShopKeyboard());
    $rows = [];
    foreach ($layout as $row) {
        if (!is_array($row)) {
            continue;
        }
        $outRow = [];
        foreach ($row as $item) {
            $k = (string) ($item['text'] ?? '');
            if (!isset($callbackMap[$k]) || menuBtnIsHidden('shop', $k)) {
                continue;
            }
            $m = $callbackMap[$k];
            $style = array_key_exists('style', $item) ? menuStyleNormalize((string) $item['style']) : $m['st'];
            $cfg = menuBtnConfig('shop', $k, $m['def'], $style);
            $btn = ['text' => $cfg['text'], 'callback_data' => $m['cb']];
            $finalStyle = $style !== '' ? $style : $cfg['style'];
            if ($finalStyle !== '') {
                $btn['style'] = $finalStyle;
            }
            $outRow[] = $btn;
        }
        if (!empty($outRow)) {
            $rows[] = $outRow;
        }
    }
    return json_encode(['inline_keyboard' => $rows]);
}

function shopNotifyAdminsManualOrder(PDO $pdo, array $order, array $buyer): void
{
    $admins = $pdo->query("SELECT id_admin FROM admin")->fetchAll(PDO::FETCH_COLUMN);
    $msg = "🛎 <b>سفارش دستی جدید در فروشگاه</b>\n\n"
        . "🧾 کد سفارش: <code>" . htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "👤 کاربر: @" . htmlspecialchars((string) ($buyer['username'] ?? '-'), ENT_QUOTES, 'UTF-8') . " (<code>{$buyer['id']}</code>)\n"
        . "📦 محصول: <b>" . htmlspecialchars($order['product_name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "💰 مبلغ: <b>" . number_format((int) $order['total_price']) . "</b> تومان\n"
        . "📝 اطلاعات ارسالی کاربر:\n<pre>" . htmlspecialchars((string) ($order['customer_input'] ?? '-'), ENT_QUOTES, 'UTF-8') . "</pre>";

    $kb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '✅ تحویل و تکمیل', 'callback_data' => 'shopadm_fulfill_' . $order['order_code']],
                ['text' => '❌ لغو و استرداد وجه', 'callback_data' => 'shopadm_refund_' . $order['order_code']],
            ],
        ],
    ]);

    foreach ($admins as $adminId) {
        sendmessage($adminId, $msg, $kb, 'HTML');
    }
}

function shopHandleUserUpdate(PDO $pdo, array $user, string $from_id, string $text, string $datain, $message_id, $keyboard): bool
{
    shopEnsureSchema($pdo);
    global $domainhosts, $setting, $admin_ids, $textbotlang;

    if (is_file(__DIR__ . '/../core/MaintenanceGuard.php')) {
        require_once __DIR__ . '/../core/MaintenanceGuard.php';
        $isAdm = is_array($admin_ids ?? null) && in_array($from_id, $admin_ids);
        $setArr = is_array($setting ?? null) ? $setting : (function_exists('config_all') ? config_all('setting') : []);
        if (bot_is_maintenance_blocked($setArr, $isAdm)) {
            $maint = bot_maintenance_notice($setArr, is_array($textbotlang ?? null) ? $textbotlang : []);
            sendmessage($from_id, $maint['text'], $maint['keyboard'], 'HTML');
            return true;
        }
        $isShopPurchase = str_starts_with($datain, 'shop_buy_') || str_starts_with($datain, 'shop_confirm_');
        if ($isShopPurchase && !$isAdm) {
            if (!bot_sales_enabled($setArr)) {
                sendmessage($from_id, bot_t('sales_paused', (string) ($user['lang'] ?? 'fa')), $keyboard, 'HTML');
                return true;
            }
            $buyLim = bot_check_daily_buy_limit($pdo, $from_id, $setArr);
            if (!$buyLim['allowed']) {
                sendmessage($from_id, bot_t('daily_buy_limit', (string) ($user['lang'] ?? 'fa'), ['used' => $buyLim['used'], 'limit' => $buyLim['limit']]), $keyboard, 'HTML');
                return true;
            }
        }
    }

    $step = (string) ($user['step'] ?? 'home');

    // Trigger from reply keyboard button (in any of the 5 languages or custom edited label)
    $customShopLabel = menuBtnConfig('main', 'text_shop', shopT('btn_shop', $user))['text'];
    $customOrdersLabel = menuBtnConfig('main', 'text_shop_orders', shopT('btn_orders', $user))['text'];
    $shopBtnLabels = ['🛒 فروشگاه محصولات', '🛒 Shop', '🛒 المتجر', '🛒 Магазин', '🛒 商城', $customShopLabel];
    if (in_array($text, $shopBtnLabels, true)) {
        step('home', $from_id);
        $bal = number_format((int) ($user['Balance'] ?? 0));
        sendmessage($from_id, shopT('shop_home', $user, ['balance' => $bal]), shopBuildMainInlineMenu($pdo, $user), 'HTML');
        return true;
    }
    $orderBtnLabels = ['🧾 تاریخچه سفارش‌ها', '🧾 Order History', '🧾 سجل الطلبات', '🧾 История заказов', '🧾 订单记录', $customOrdersLabel];
    if (in_array($text, $orderBtnLabels, true)) {
        $datain = 'shop_orders';
    }

    // Inline callbacks: shop_*
    if (str_starts_with($datain, 'shop_')) {
        if ($datain === 'shop_home') {
            $bal = number_format((int) ($user['Balance'] ?? 0));
            sendmessage($from_id, shopT('shop_home', $user, ['balance' => $bal]), shopBuildMainInlineMenu($pdo, $user), 'HTML');
            return true;
        }

        if ($datain === 'shop_cats') {
            $cats = $pdo->query("SELECT * FROM shop_categories WHERE is_active = 1 AND COALESCE(parent_id, 0) = 0 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($cats)) {
                $cats = $pdo->query("SELECT * FROM shop_categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            }
            if (empty($cats)) {
                sendmessage($from_id, shopT('no_categories', $user), shopBuildMainInlineMenu($pdo, $user), 'HTML');
                return true;
            }
            $subCheck = $pdo->query("SELECT parent_id, COUNT(*) FROM shop_categories WHERE is_active = 1 AND COALESCE(parent_id, 0) > 0 GROUP BY parent_id")->fetchAll(PDO::FETCH_KEY_PAIR);
            $shopCatStyles = menuStylesLoad()['shop_cat'] ?? [];
            $rows = [];
            foreach ($cats as $c) {
                $icon = !empty($subCheck[(int) $c['id']]) ? '📂 ' : '📁 ';
                $cBtn = ['text' => $icon . $c['name'], 'callback_data' => 'shop_cat_' . $c['id']];
                $cSt = menuStyleNormalize((string) ($shopCatStyles[(string) $c['id']]['style'] ?? ''));
                if ($cSt !== '') {
                    $cBtn['style'] = $cSt;
                }
                $rows[] = [$cBtn];
            }
            $rows[] = [['text' => shopT('btn_back', $user), 'callback_data' => 'shop_home']];
            $bal = number_format((int) ($user['Balance'] ?? 0));
            sendmessage($from_id, shopT('shop_home', $user, ['balance' => $bal]), json_encode(['inline_keyboard' => $rows]), 'HTML');
            return true;
        }

        if (preg_match('/^shop_cat_(\d+)$/', $datain, $m)) {
            $catId = (int) $m[1];
            $catStmt = $pdo->prepare("SELECT * FROM shop_categories WHERE id = ? LIMIT 1");
            $catStmt->execute([$catId]);
            $curCat = $catStmt->fetch(PDO::FETCH_ASSOC);
            $parentId = (int) ($curCat['parent_id'] ?? 0);
            $backCb = $parentId > 0 ? ('shop_cat_' . $parentId) : 'shop_cats';

            $subStmt = $pdo->prepare("SELECT * FROM shop_categories WHERE parent_id = ? AND is_active = 1 ORDER BY sort_order ASC, id ASC");
            $subStmt->execute([$catId]);
            $subCats = $subStmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("SELECT * FROM shop_products WHERE category_id = ? AND is_active = 1 ORDER BY id ASC");
            $stmt->execute([$catId]);
            $prods = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($subCats) && empty($prods)) {
                sendmessage($from_id, shopT('no_products', $user), json_encode(['inline_keyboard' => [[['text' => shopT('btn_back', $user), 'callback_data' => $backCb]]]]), 'HTML');
                return true;
            }
            $allMenuStyles = menuStylesLoad();
            $shopCatStyles = $allMenuStyles['shop_cat'] ?? [];
            $shopProdStyles = $allMenuStyles['shop_prod'] ?? [];
            $rows = [];
            foreach ($subCats as $sc) {
                $scBtn = ['text' => '📂 ' . $sc['name'], 'callback_data' => 'shop_cat_' . $sc['id']];
                $scSt = menuStyleNormalize((string) ($shopCatStyles[(string) $sc['id']]['style'] ?? ''));
                if ($scSt !== '') {
                    $scBtn['style'] = $scSt;
                }
                $rows[] = [$scBtn];
            }
            foreach ($prods as $p) {
                $stock = shopProductStockCount($pdo, $p);
                $stockBadge = $p['product_type'] === 'manual' ? '∞' : (string) $stock;
                $pBtn = [
                    'text' => sprintf('%s | %s (%s)', $p['name'], number_format((int) $p['price']), $stockBadge),
                    'callback_data' => 'shop_prod_' . $p['id'],
                ];
                $pSt = menuStyleNormalize((string) ($shopProdStyles[(string) $p['id']]['style'] ?? ''));
                if ($pSt !== '') {
                    $pBtn['style'] = $pSt;
                }
                $rows[] = [$pBtn];
            }
            $rows[] = [['text' => shopT('btn_back', $user), 'callback_data' => $backCb]];
            sendmessage($from_id, shopT('btn_shop', $user), json_encode(['inline_keyboard' => $rows]), 'HTML');
            return true;
        }

        if (preg_match('/^shop_prod_(\d+)$/', $datain, $m)) {
            $prodId = (int) $m[1];
            $stmt = $pdo->prepare("SELECT * FROM shop_products WHERE id = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$prodId]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                sendmessage($from_id, shopT('no_products', $user), null, 'HTML');
                return true;
            }
            $stock = shopProductStockCount($pdo, $p);
            $typeLabel = $p['product_type'] === 'manual'
                ? shopT('type_manual', $user)
                : ($p['product_type'] === 'supplier_api' ? shopT('type_supplier', $user) : shopT('type_stock', $user));
            $card = shopT('product_card', $user, [
                'name' => htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'),
                'desc' => htmlspecialchars((string) ($p['description'] ?: '—'), ENT_QUOTES, 'UTF-8'),
                'price' => number_format((int) $p['price']),
                'stock' => $p['product_type'] === 'manual' ? '∞' : (string) $stock,
                'type' => $typeLabel,
            ]);
            $kb = json_encode([
                'inline_keyboard' => [
                    [menuInlineBtn('shop', 'btn_buy', shopT('btn_buy', $user), 'shop_buy_' . $p['id'], 'success')],
                    [menuInlineBtn('shop', 'btn_back', shopT('btn_back', $user), 'shop_cat_' . $p['category_id'])],
                ],
            ]);
            sendmessage($from_id, $card, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^shop_buy_(\d+)$/', $datain, $m)) {
            $prodId = (int) $m[1];
            $stmt = $pdo->prepare("SELECT * FROM shop_products WHERE id = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$prodId]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                return true;
            }
            if ($p['product_type'] === 'manual') {
                update("user", "Processing_value", (string) $prodId, "id", $from_id);
                step('shop_manual_input', $from_id);
                sendmessage($from_id, shopT('ask_manual_input', $user, ['name' => htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8')]), null, 'HTML');
                return true;
            }
            $res = shopPurchaseProduct($pdo, $from_id, $prodId, 1, '', 'bot');
            if (!$res['ok']) {
                if (($res['code'] ?? '') === 'OUT_OF_STOCK') {
                    sendmessage($from_id, shopT('out_of_stock', $user), null, 'HTML');
                } elseif (($res['code'] ?? '') === 'INSUFFICIENT_BALANCE') {
                    sendmessage($from_id, shopT('insufficient_balance', $user, [
                        'need' => number_format((int) $res['need']),
                        'have' => number_format((int) $res['have']),
                    ]), null, 'HTML');
                } else {
                    sendmessage($from_id, shopT('order_failed_refunded', $user, [
                        'error' => htmlspecialchars((string) $res['error'], ENT_QUOTES, 'UTF-8'),
                        'price' => number_format((int) ($res['total_price'] ?? $p['price'])),
                    ]), null, 'HTML');
                }
                return true;
            }
            sendmessage($from_id, shopT('order_completed', $user, [
                'code' => $res['order_code'],
                'name' => htmlspecialchars($res['product_name'], ENT_QUOTES, 'UTF-8'),
                'price' => number_format((int) $res['total_price']),
                'delivery' => htmlspecialchars($res['delivery_data'], ENT_QUOTES, 'UTF-8'),
            ]), $keyboard, 'HTML');
            return true;
        }

        if ($datain === 'shop_orders') {
            $stmt = $pdo->prepare("SELECT order_code, product_name, total_price, status, created_at FROM shop_orders WHERE user_id = ? ORDER BY id DESC LIMIT 15");
            $stmt->execute([$from_id]);
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($orders)) {
                sendmessage($from_id, shopT('orders_empty', $user), shopBuildMainInlineMenu($pdo, $user), 'HTML');
                return true;
            }
            $msg = shopT('orders_header', $user);
            foreach ($orders as $o) {
                $msg .= sprintf(
                    "• <code>%s</code> — <b>%s</b> (%s) [%s]\n",
                    $o['order_code'],
                    htmlspecialchars($o['product_name'], ENT_QUOTES, 'UTF-8'),
                    number_format((int) $o['total_price']),
                    $o['status']
                );
            }
            sendmessage($from_id, $msg, shopBuildMainInlineMenu($pdo, $user), 'HTML');
            return true;
        }

        if ($datain === 'shop_recover') {
            step('shop_recover_code', $from_id);
            sendmessage($from_id, shopT('ask_recover_code', $user), null, 'HTML');
            return true;
        }

        if ($datain === 'shop_apikey' || $datain === 'shop_apikey_revoke') {
            $regen = ($datain === 'shop_apikey_revoke');
            $key = shopGetOrCreateApiKey($pdo, $from_id, $regen);
            $base = 'https://' . $domainhosts . '/shop_api/v1';
            if ($regen) {
                sendmessage($from_id, shopT('api_key_revoked', $user), null, 'HTML');
            }
            $kb = json_encode([
                'inline_keyboard' => [
                    [menuInlineBtn('shop', 'btn_revoke_key', shopT('btn_revoke_key', $user), 'shop_apikey_revoke', 'danger')],
                    [menuInlineBtn('shop', 'btn_back', shopT('btn_back', $user), 'shop_home')],
                ],
            ]);
            if (str_starts_with($key, 'sha256:')) {
                $displayKey = ($user['lang'] ?? 'fa') === 'fa'
                    ? '🔒 [کلید ذخیره و رمزنگاری شده است — برای دریافت کلید جدید روی Revoke بزنید]'
                    : '🔒 [Key is hashed and stored securely — click Revoke to issue a new key]';
            } else {
                $displayKey = $key;
            }
            sendmessage($from_id, shopT('api_key_card', $user, ['key' => $displayKey, 'base' => $base]), $kb, 'HTML');
            return true;
        }
    }

    // User text steps: manual order input & recover order code
    if ($step === 'shop_manual_input' && $text !== '') {
        $prodId = (int) ($user['Processing_value'] ?? 0);
        step('home', $from_id);
        $res = shopPurchaseProduct($pdo, $from_id, $prodId, 1, $text, 'bot');
        if (!$res['ok']) {
            if (($res['code'] ?? '') === 'INSUFFICIENT_BALANCE') {
                sendmessage($from_id, shopT('insufficient_balance', $user, [
                    'need' => number_format((int) $res['need']),
                    'have' => number_format((int) $res['have']),
                ]), $keyboard, 'HTML');
            } else {
                sendmessage($from_id, '❌ ' . htmlspecialchars((string) $res['error'], ENT_QUOTES, 'UTF-8'), $keyboard, 'HTML');
            }
            return true;
        }
        sendmessage($from_id, shopT('order_manual_created', $user, [
            'code' => $res['order_code'],
            'name' => htmlspecialchars($res['product_name'], ENT_QUOTES, 'UTF-8'),
            'price' => number_format((int) $res['total_price']),
        ]), $keyboard, 'HTML');
        $oStmt = $pdo->prepare("SELECT * FROM shop_orders WHERE order_code = ? LIMIT 1");
        $oStmt->execute([$res['order_code']]);
        if ($orderRow = $oStmt->fetch(PDO::FETCH_ASSOC)) {
            shopNotifyAdminsManualOrder($pdo, $orderRow, $user);
        }
        return true;
    }

    if ($step === 'shop_recover_code' && $text !== '') {
        step('home', $from_id);
        $order = shopRecoverOrder($pdo, $from_id, $text);
        if (!$order) {
            sendmessage($from_id, shopT('recover_not_found', $user), $keyboard, 'HTML');
            return true;
        }
        sendmessage($from_id, shopT('recover_result', $user, [
            'code' => $order['order_code'],
            'name' => htmlspecialchars($order['product_name'], ENT_QUOTES, 'UTF-8'),
            'status' => $order['status'],
            'delivery' => htmlspecialchars((string) ($order['delivery_data'] ?: '—'), ENT_QUOTES, 'UTF-8'),
        ]), $keyboard, 'HTML');
        return true;
    }

    return false;
}

function shopAdminMenuKeyboard(): string
{
    return json_encode([
        'inline_keyboard' => [
            [
                ['text' => '➕ افزودن دسته‌بندی', 'callback_data' => 'shopadm_add_cat'],
                ['text' => '📦 افزودن محصول', 'callback_data' => 'shopadm_add_prod'],
            ],
            [
                ['text' => '📥 شارژ انبار (کد/اکانت)', 'callback_data' => 'shopadm_add_stock'],
                ['text' => '⏳ سفارش‌های دستی', 'callback_data' => 'shopadm_manual_list'],
            ],
            [
                ['text' => '🔗 افزودن تأمین‌کننده API خارجی', 'callback_data' => 'shopadm_add_sup'],
            ],
            [
                ['text' => '🔄 همگام‌سازی موجودی و قیمت تأمین‌کننده‌ها', 'callback_data' => 'shopadm_sync_sups'],
            ],
            [
                ['text' => '📥 ایمپورت هر نوع بکاپ (.sql/.zip/.json/.csv)', 'callback_data' => 'shopadm_import_backup'],
            ],
            [
                ['text' => '🔙 بازگشت به منوی ادمین', 'callback_data' => 'admin', 'style' => 'danger'],
            ],
        ],
    ]);
}

function shopHandleAdminUpdate(PDO $pdo, array $user, string $from_id, string $text, string $datain, $backadmin): bool
{
    shopEnsureSchema($pdo);
    $step = (string) ($user['step'] ?? 'home');
    $shopBackKb = json_encode([
        'inline_keyboard' => [
            [['text' => '🔙 بازگشت به منوی فروشگاه', 'callback_data' => 'shopadm_home', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);

    if ($text === '🏪 مدیریت فروشگاه' || $datain === 'shopadm_home') {
        step('home', $from_id);
        sendmessage($from_id, "🏪 <b>پنل مدیریت فروشگاه محصولات</b>\nگزینه مورد نظر را انتخاب کنید:", shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_add_cat') {
        step('shopadm_step_add_cat', $from_id);
        sendmessage($from_id, "📁 نام دسته‌بندی جدید را ارسال کنید:", $shopBackKb, 'HTML');
        return true;
    }
    if ($step === 'shopadm_step_add_cat' && $text !== '') {
        $pdo->prepare("INSERT INTO shop_categories (name, is_active) VALUES (?, 1)")->execute([trim($text)]);
        step('home', $from_id);
        sendmessage($from_id, "✅ دسته‌بندی <b>" . htmlspecialchars(trim($text), ENT_QUOTES, 'UTF-8') . "</b> ثبت شد.", shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_add_prod') {
        $cats = $pdo->query("SELECT id, name FROM shop_categories WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $catList = implode("\n", array_map(fn($c) => "• <code>{$c['id']}</code> — " . htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8'), $cats));
        step('shopadm_step_add_prod', $from_id);
        sendmessage(
            $from_id,
            "📦 مشخصات محصول جدید را در یک پیام با جداکننده <code>|</code> بفرستید:\n"
            . "<code>category_id | نام محصول | قیمت به تومان | نوع (stock یا manual) | توضیحات</code>\n\n"
            . "مثال:\n<code>1 | اکانت اسپاتیفای ۱ ماهه | 150000 | stock | تحویل آنی ایمیل و پسورد</code>\n\n"
            . "📁 دسته‌بندی‌های فعلی:\n" . ($catList ?: '— ابتدا یک دسته‌بندی بسازید.'),
            $backadmin,
            'HTML'
        );
        return true;
    }
    if ($step === 'shopadm_step_add_prod' && $text !== '') {
        $parts = array_map('trim', explode('|', $text, 5));
        if (count($parts) < 4) {
            sendmessage($from_id, "❌ فرمت اشتباه است. حداقل ۴ بخش با <code>|</code> ارسال کنید.", $backadmin, 'HTML');
            return true;
        }
        $catId = (int) $parts[0];
        $name = $parts[1];
        $price = max(0, (int) $parts[2]);
        $type = $parts[3] === 'manual' ? 'manual' : 'stock';
        $desc = $parts[4] ?? '';
        $pdo->prepare("INSERT INTO shop_products (category_id, name, description, product_type, price, is_active) VALUES (?, ?, ?, ?, ?, 1)")
            ->execute([$catId, $name, $desc, $type, $price]);
        $pid = (int) $pdo->lastInsertId();
        step('home', $from_id);
        sendmessage($from_id, "✅ محصول <b>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</b> با شناسه <code>{$pid}</code> ثبت شد.", shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_add_stock') {
        $prods = $pdo->query("SELECT id, name FROM shop_products WHERE product_type = 'stock' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
        $list = implode("\n", array_map(fn($p) => "• <code>{$p['id']}</code> — " . htmlspecialchars((string) $p['name'], ENT_QUOTES, 'UTF-8'), $prods));
        step('shopadm_step_add_stock', $from_id);
        sendmessage(
            $from_id,
            "📥 در خط اول <b>شناسه محصول</b> و در خطوط بعدی هر اکانت/کد را در یک خط جدا بفرستید:\n\n"
            . "مثال:\n<code>3\nuser1@mail.com:pass1\nuser2@mail.com:pass2</code>\n\n"
            . "📦 محصولات انباری:\n" . ($list ?: '— محصولی ثبت نشده'),
            $backadmin,
            'HTML'
        );
        return true;
    }
    if ($step === 'shopadm_step_add_stock' && $text !== '') {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text)), fn($l) => $l !== ''));
        if (count($lines) < 2 || !ctype_digit($lines[0])) {
            sendmessage($from_id, "❌ خط اول باید شناسه عددی محصول باشد و خطوط بعدی آیتم‌ها.", $backadmin, 'HTML');
            return true;
        }
        $prodId = (int) array_shift($lines);
        $ins = $pdo->prepare("INSERT INTO shop_stock_items (product_id, item_data) VALUES (?, ?)");
        foreach ($lines as $item) {
            $ins->execute([$prodId, $item]);
        }
        step('home', $from_id);
        sendmessage($from_id, "✅ تعداد <b>" . count($lines) . "</b> آیتم به انبار محصول <code>{$prodId}</code> اضافه شد.", shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_add_sup') {
        step('shopadm_step_add_sup', $from_id);
        sendmessage(
            $from_id,
            "🔗 اطلاعات تأمین‌کننده API را با جداکننده <code>|</code> بفرستید:\n"
            . "<code>نام | Base URL | API Key | نرخ تبدیل ارز | نوع سود (percent یا fixed) | مقدار سود</code>\n\n"
            . "مثال (نرخ تبدیل ۶۵,۰۰۰ با ۲۰٪ سود):\n"
            . "<code>My Supplier | https://api.example.com | API_KEY_HERE | 65000 | percent | 20</code>",
            $backadmin,
            'HTML'
        );
        return true;
    }
    if ($step === 'shopadm_step_add_sup' && $text !== '') {
        $parts = array_map('trim', explode('|', $text, 6));
        if (count($parts) < 6) {
            sendmessage($from_id, "❌ لطفاً هر ۶ بخش را با <code>|</code> ارسال کنید.", $backadmin, 'HTML');
            return true;
        }
        $mType = $parts[4] === 'fixed' ? 'fixed' : 'percent';
        $pdo->prepare("
            INSERT INTO shop_suppliers (name, base_url, api_key, currency_rate, default_markup_type, default_markup_value, is_active)
            VALUES (?, ?, ?, ?, ?, ?, 1)
        ")->execute([$parts[0], rtrim($parts[1], '/'), $parts[2], (float) $parts[3], $mType, (float) $parts[5]]);
        $supId = (int) $pdo->lastInsertId();
        $sync = supplierSyncProducts($pdo, $supId);
        step('home', $from_id);
        $syncMsg = !empty($sync['ok'])
            ? "✅ همگام‌سازی اولیه انجام شد: <b>{$sync['synced']}</b> محصول دریافت شد."
            : "⚠️ تأمین‌کننده ذخیره شد اما خطا در همگام‌سازی: " . htmlspecialchars((string) ($sync['error'] ?? ''), ENT_QUOTES, 'UTF-8');
        sendmessage($from_id, $syncMsg, shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_import_backup') {
        step('shopadm_step_import_backup', $from_id);
        sendmessage(
            $from_id,
            "📥 <b>ایمپورت جامع بکاپ</b>\n\n"
            . "هر فایل بکاپی با فرمت <code>.sql</code>، <code>.sql.gz</code>، <code>.zip</code>، <code>.json</code> یا <code>.csv</code> را همینجا به صورت فایل (Document) ارسال کنید.\n\n"
            . "🛡 قبل از ایمپورت، به صورت خودکار یک اسنپ‌شات امنیتی گرفته می‌شود و پس از ایمپورت ساختار جداول به آخرین نسخه ارتقا می‌یابد.\n"
            . "<i>(برای فایل‌های بالای ۲۰ مگابایت از بخش «بکاپ و ایمپورت» در پنل وب یا دستور CLI استفاده کنید.)</i>",
            $backadmin,
            'HTML'
        );
        return true;
    }
    if ($step === 'shopadm_step_import_backup') {
        global $update, $APIKEY;
        $doc = $update['message']['document'] ?? null;
        if (!$doc || empty($doc['file_id'])) {
            sendmessage($from_id, "❌ لطفاً فایل بکاپ را به صورت Document ارسال کنید.", $backadmin, 'HTML');
            return true;
        }
        $fileName = (string) ($doc['file_name'] ?? 'backup.sql');
        $fileInfo = json_decode((string) @file_get_contents("https://api.telegram.org/bot{$APIKEY}/getFile?file_id=" . urlencode((string) $doc['file_id'])), true);
        $tgPath = $fileInfo['result']['file_path'] ?? '';
        if ($tgPath === '') {
            sendmessage($from_id, "❌ خطا در دریافت فایل از تلگرام (احتمالاً حجم فایل بالای ۲۰ مگابایت است؛ از پنل وب استفاده کنید).", shopAdminMenuKeyboard(), 'HTML');
            step('home', $from_id);
            return true;
        }
        $tmpFile = tempnam(sys_get_temp_dir(), 'mirza_imp_');
        $rawBytes = @file_get_contents("https://api.telegram.org/file/bot{$APIKEY}/{$tgPath}");
        if ($rawBytes === false) {
            @unlink($tmpFile);
            sendmessage($from_id, "❌ دانلود فایل بکاپ ناموفق بود.", shopAdminMenuKeyboard(), 'HTML');
            step('home', $from_id);
            return true;
        }
        file_put_contents($tmpFile, $rawBytes);
        $res = backupImportFile($pdo, $tmpFile, $fileName, 'merge', true);
        @unlink($tmpFile);
        step('home', $from_id);

        if (!empty($res['ok'])) {
            $filesList = implode("\n", array_map(fn($x) => '• ' . htmlspecialchars($x, ENT_QUOTES, 'UTF-8'), $res['files'] ?? []));
            $snap = htmlspecialchars((string) ($res['snapshot'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $errNote = !empty($res['errors']) ? ("\n⚠️ هشدارها: " . count($res['errors'])) : '';
            sendmessage(
                $from_id,
                "✅ <b>ایمپورت بکاپ با موفقیت انجام شد!</b>\n\n"
                . "🛡 اسنپ‌شات امنیتی: <code>{$snap}</code>\n"
                . "📊 تعداد عملیات موفق: <b>" . (int) $res['executed'] . "</b>\n\n"
                . "{$filesList}{$errNote}",
                shopAdminMenuKeyboard(),
                'HTML'
            );
        } else {
            sendmessage(
                $from_id,
                "❌ خطا در ایمپورت بکاپ: " . htmlspecialchars((string) ($res['error'] ?? 'Unknown error'), ENT_QUOTES, 'UTF-8'),
                shopAdminMenuKeyboard(),
                'HTML'
            );
        }
        return true;
    }

    if ($datain === 'shopadm_sync_sups') {
        $sups = $pdo->query("SELECT id, name FROM shop_suppliers WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($sups)) {
            sendmessage($from_id, "هیچ تأمین‌کننده فعالی ثبت نشده است.", shopAdminMenuKeyboard(), 'HTML');
            return true;
        }
        $report = "🔄 <b>نتیجه همگام‌سازی تأمین‌کننده‌ها:</b>\n\n";
        foreach ($sups as $s) {
            $res = supplierSyncProducts($pdo, (int) $s['id']);
            $safeSupName = htmlspecialchars((string) $s['name'], ENT_QUOTES, 'UTF-8');
            if (!empty($res['ok'])) {
                $report .= "✅ <b>{$safeSupName}</b>: {$res['synced']} محصول به‌روزرسانی شد.\n";
            } else {
                $report .= "❌ <b>{$safeSupName}</b>: " . htmlspecialchars((string) ($res['error'] ?? ''), ENT_QUOTES, 'UTF-8') . "\n";
            }
        }
        sendmessage($from_id, $report, shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if ($datain === 'shopadm_manual_list') {
        $orders = $pdo->query("SELECT * FROM shop_orders WHERE status = 'manual_pending' ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($orders)) {
            sendmessage($from_id, "✅ هیچ سفارش دستی در انتظار انجام نیست.", shopAdminMenuKeyboard(), 'HTML');
            return true;
        }
        foreach ($orders as $o) {
            $kb = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => '✅ تحویل و تکمیل', 'callback_data' => 'shopadm_fulfill_' . $o['order_code'], 'style' => 'success'],
                        ['text' => '❌ لغو و استرداد', 'callback_data' => 'shopadm_refund_' . $o['order_code'], 'style' => 'danger'],
                    ],
                    [
                        ['text' => '🔙 بازگشت به منوی فروشگاه', 'callback_data' => 'shopadm_home', 'style' => 'primary'],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE);
            sendmessage(
                $from_id,
                "⏳ <code>{$o['order_code']}</code> | <b>" . htmlspecialchars($o['product_name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
                . "👤 User: <code>{$o['user_id']}</code> | 💰 " . number_format((int) $o['total_price']) . "\n"
                . "📝 Input: <pre>" . htmlspecialchars((string) $o['customer_input'], ENT_QUOTES, 'UTF-8') . "</pre>",
                $kb,
                'HTML'
            );
        }
        return true;
    }

    if (preg_match('/^shopadm_fulfill_(SHP-[A-F0-9]+)$/', $datain, $m)) {
        update("user", "Processing_value", $m[1], "id", $from_id);
        step('shopadm_step_fulfill', $from_id);
        sendmessage($from_id, "✅ اطلاعات تحویل برای سفارش <code>{$m[1]}</code> را ارسال کنید تا به کاربر تحویل داده شود:", $backadmin, 'HTML');
        return true;
    }
    if ($step === 'shopadm_step_fulfill' && $text !== '') {
        $orderCode = (string) ($user['Processing_value'] ?? '');
        $done = shopCompleteManualOrder($pdo, $orderCode, $text);
        step('home', $from_id);
        if (!$done) {
            sendmessage($from_id, "❌ سفارش پیدا نشد یا قبلاً تکمیل شده است.", shopAdminMenuKeyboard(), 'HTML');
            return true;
        }
        $buyer = select("user", "*", "id", $done['user_id'], "select") ?: [];
        sendmessage($done['user_id'], shopT('order_completed', $buyer, [
            'code' => $done['order_code'],
            'name' => htmlspecialchars($done['product_name'], ENT_QUOTES, 'UTF-8'),
            'price' => number_format((int) $done['total_price']),
            'delivery' => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
        ]), null, 'HTML');
        sendmessage($from_id, "✅ سفارش <code>{$orderCode}</code> تکمیل و برای کاربر ارسال شد.", shopAdminMenuKeyboard(), 'HTML');
        return true;
    }

    if (preg_match('/^shopadm_refund_(SHP-[A-F0-9]+)$/', $datain, $m)) {
        $orderCode = $m[1];
        $oStmt = $pdo->prepare("SELECT * FROM shop_orders WHERE order_code = ? LIMIT 1");
        $oStmt->execute([$orderCode]);
        $order = $oStmt->fetch(PDO::FETCH_ASSOC);
        if ($order && shopRefundOrder($pdo, $orderCode, 'Refunded by admin')) {
            $buyer = select("user", "*", "id", $order['user_id'], "select") ?: [];
            sendmessage($order['user_id'], shopT('order_failed_refunded', $buyer, [
                'error' => 'Cancelled by admin',
                'price' => number_format((int) $order['total_price']),
            ]), null, 'HTML');
            sendmessage($from_id, "✅ سفارش <code>{$orderCode}</code> لغو و مبلغ به کیف پول کاربر برگشت داده شد.", shopAdminMenuKeyboard(), 'HTML');
        } else {
            sendmessage($from_id, "❌ امکان لغو این سفارش وجود ندارد.", shopAdminMenuKeyboard(), 'HTML');
        }
        return true;
    }

    return false;
}
