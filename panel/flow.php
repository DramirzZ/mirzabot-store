<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/schema.php';
require_once __DIR__ . '/../shop/i18n.php';
require_once __DIR__ . '/../shop/service.php';
require_once __DIR__ . '/../shop/menu_styles.php';
require_auth();
shopEnsureSchema($pdo);

try {
    $c = $pdo->query("SHOW COLUMNS FROM category LIKE 'parent_id'")->fetch();
    if (!$c) {
        $pdo->exec("ALTER TABLE category ADD COLUMN parent_id INT NOT NULL DEFAULT 0 AFTER remark");
    }
} catch (Throwable $e) {
}

$langCode = in_array($panelLang, ['fa', 'en', 'ru', 'zh', 'ar'], true) ? $panelLang : 'fa';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['_csrf'] ?? ''));
    if (!csrf_check_value($csrf) || !is_array($payload)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF or payload']);
        exit;
    }

    $action = (string) ($payload['action'] ?? '');

    if ($action === 'save_button') {
        $sec = (string) ($payload['section'] ?? '');
        $key = trim((string) ($payload['key'] ?? ''));
        $label = trim((string) ($payload['label'] ?? ''));
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));
        $move = (string) ($payload['move'] ?? '');
        if (!in_array($sec, ['main', 'shop', 'wallet', 'payment'], true) || $key === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Invalid button section/key']);
            exit;
        }
        $styles = menuStylesLoad();
        if (!isset($styles[$sec]) || !is_array($styles[$sec])) {
            $styles[$sec] = [];
        }
        $styles[$sec][$key] = ['label' => $label, 'style' => $style];
        menuStylesSave($styles);

        if (in_array($sec, ['main', 'shop', 'wallet'], true)) {
            $def = $sec === 'main' ? menuDefaultMainKeyboard() : ($sec === 'shop' ? menuDefaultShopKeyboard() : menuDefaultWalletKeyboard());
            $rows = menuLayoutLoad($sec, $def);
            $foundR = -1;
            $foundC = -1;
            foreach ($rows as $ri => &$row) {
                if (!is_array($row)) continue;
                foreach ($row as $ci => &$btn) {
                    if (($btn['text'] ?? '') === $key) {
                        $btn['style'] = $style;
                        if ($style === '') {
                            unset($btn['style']);
                        }
                        $foundR = (int) $ri;
                        $foundC = (int) $ci;
                    }
                }
            }
            unset($row, $btn);

            if ($foundR >= 0 && $move !== '') {
                $item = $rows[$foundR][$foundC];
                if ($move === 'up' && $foundR > 0) {
                    array_splice($rows[$foundR], $foundC, 1);
                    array_splice($rows, $foundR - 1, 0, [[$item]]);
                } elseif ($move === 'down' && $foundR < count($rows) - 1) {
                    array_splice($rows[$foundR], $foundC, 1);
                    array_splice($rows, $foundR + 1, 0, [[$item]]);
                } elseif ($move === 'merge_prev' && $foundR > 0) {
                    array_splice($rows[$foundR], $foundC, 1);
                    $rows[$foundR - 1][] = $item;
                } elseif ($move === 'split_row' && count($rows[$foundR]) > 1) {
                    array_splice($rows[$foundR], $foundC, 1);
                    array_splice($rows, $foundR + 1, 0, [[$item]]);
                }
                $rows = array_values(array_filter($rows, fn($r) => is_array($r) && count($r) > 0));
            }
            menuLayoutSave($sec, $rows);
        }

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'save_bottext') {
        $textKey = trim((string) ($payload['key'] ?? ''));
        $textVal = str_replace("\r\n", "\n", (string) ($payload['value'] ?? ''));
        $allowedKeys = [
            'textbot.start', 'textbot.selectLocation', 'textbot.preInvoice', 'textbot.afterPay',
            'textbot.rules', 'users.sell.selectCategory', 'users.sell.serviceSelect', 'users.usertest.unavailable',
        ];
        if (!in_array($textKey, $allowedKeys, true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'کلید پیام نامعتبر است']);
            exit;
        }
        $overrideFile = dirname(__DIR__) . '/lang/override/' . $langCode . '.php';
        $overrideTexts = is_file($overrideFile) ? include $overrideFile : [];
        if (!is_array($overrideTexts)) {
            $overrideTexts = [];
        }
        $segments = explode('.', $textKey);
        if (trim($textVal) === '') {
            $node = &$overrideTexts;
            $last = array_pop($segments);
            foreach ($segments as $seg) {
                if (!isset($node[$seg]) || !is_array($node[$seg])) {
                    $node = null;
                    break;
                }
                $node = &$node[$seg];
            }
            if (is_array($node)) {
                unset($node[$last]);
            }
            unset($node);
        } else {
            $node = &$overrideTexts;
            foreach ($segments as $seg) {
                if (!isset($node[$seg]) || !is_array($node[$seg])) {
                    $node[$seg] = [];
                }
                $node = &$node[$seg];
            }
            $node = $textVal;
            unset($node);
        }
        $overrideDir = dirname($overrideFile);
        $saved = (is_dir($overrideDir) || @mkdir($overrideDir, 0755, true))
            && @file_put_contents($overrideFile, "<?php\n\nreturn " . var_export($overrideTexts, true) . ";\n", LOCK_EX) !== false;
        if ($saved && function_exists('opcache_invalidate')) {
            opcache_invalidate($overrideFile, true);
        }
        echo json_encode(['ok' => $saved, 'error' => $saved ? null : 'خطا در نوشتن فایل override']);
        exit;
    }

    if ($action === 'save_category') {
        $table = (string) ($payload['table'] ?? '');
        $id = (int) ($payload['id'] ?? 0);
        $name = trim((string) ($payload['name'] ?? ''));
        $parentId = max(0, (int) ($payload['parent_id'] ?? 0));
        $sortOrder = (int) ($payload['sort_order'] ?? 0);
        if ($id <= 0 || $name === '' || !in_array($table, ['category', 'shop_categories'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'پارامترهای دسته‌بندی نامعتبر است']);
            exit;
        }
        if ($parentId === $id) {
            $parentId = 0;
        }
        if ($table === 'category') {
            $oldName = (string) ($pdo->query("SELECT remark FROM category WHERE id = " . (int) $id)->fetchColumn() ?: '');
            $pdo->prepare("UPDATE category SET remark = ?, parent_id = ?, display_order = ? WHERE id = ?")
                ->execute([$name, $parentId, $sortOrder, $id]);
            if ($oldName !== '' && $oldName !== $name) {
                $pdo->prepare("UPDATE product SET category = ? WHERE category = ?")->execute([$name, $oldName]);
            }
        } else {
            $active = !empty($payload['is_active']) ? 1 : 0;
            $pdo->prepare("UPDATE shop_categories SET name = ?, parent_id = ?, sort_order = ?, is_active = ? WHERE id = ?")
                ->execute([$name, $parentId, $sortOrder, $active, $id]);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'add_subcategory') {
        $table = (string) ($payload['table'] ?? '');
        $name = trim((string) ($payload['name'] ?? ''));
        $parentId = max(0, (int) ($payload['parent_id'] ?? 0));
        if ($name === '' || !in_array($table, ['category', 'shop_categories'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'نام زیردسته الزامی است']);
            exit;
        }
        if ($table === 'category') {
            $pdo->prepare("INSERT INTO category (remark, parent_id) VALUES (?, ?)")->execute([$name, $parentId]);
            $nid = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE category SET display_order = ? WHERE id = ?")->execute([$nid, $nid]);
        } else {
            $pdo->prepare("INSERT INTO shop_categories (name, parent_id, is_active) VALUES (?, ?, 1)")->execute([$name, $parentId]);
            $nid = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE shop_categories SET sort_order = ? WHERE id = ?")->execute([$nid, $nid]);
        }
        echo json_encode(['ok' => true, 'id' => $nid]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit;
}

// Build live tree payload
$botLang = languagechange(null, $langCode);
$fakeUser = ['lang' => $langCode];
$allStyles = menuStylesLoad();

$resolveText = static function (string $dotKey) use ($botLang): string {
    $cur = $botLang;
    foreach (explode('.', $dotKey) as $seg) {
        if (!is_array($cur) || !array_key_exists($seg, $cur)) {
            return '';
        }
        $cur = $cur[$seg];
    }
    return is_string($cur) ? $cur : '';
};

$botMessages = [];
foreach ([
    'textbot.start' => 'پیام خوش‌آمد (/start)',
    'textbot.selectLocation' => 'پیام انتخاب لوکیشن/پنل',
    'users.sell.selectCategory' => 'پیام انتخاب دسته‌بندی VPN',
    'users.sell.serviceSelect' => 'پیام انتخاب محصول/سرویس',
    'textbot.preInvoice' => 'متن پیش‌فاکتور خرید',
    'textbot.afterPay' => 'پیام تحویل سرویس بعد از خرید',
    'users.usertest.unavailable' => 'پیام خطا/محدودیت اکانت تست',
    'textbot.rules' => 'متن قوانین استفاده',
] as $mk => $mTitle) {
    $botMessages[$mk] = ['key' => $mk, 'title' => $mTitle, 'text' => $resolveText($mk)];
}

$mainCatalog = [
    'text_shop' => shopT('btn_shop', $fakeUser),
    'text_shop_orders' => shopT('btn_orders', $fakeUser),
    'text_sell' => customEmojiLabelText($botLang['textbot']['sell'] ?? '🔐 خرید اشتراک'),
    'text_extend' => customEmojiLabelText($botLang['textbot']['extend'] ?? '♻️ تمدید سرویس'),
    'text_usertest' => customEmojiLabelText($botLang['textbot']['userTest'] ?? '🔑 اکانت تست'),
    'text_wheel_luck' => customEmojiLabelText($botLang['textbot']['wheelLuck'] ?? '🎲 گردونه شانس'),
    'text_Purchased_services' => customEmojiLabelText($botLang['textbot']['purchasedServices'] ?? '🛍 سرویس‌های من'),
    'accountwallet' => customEmojiLabelText($botLang['textbot']['accountWallet'] ?? '🏦 کیف پول + شارژ'),
    'text_affiliates' => customEmojiLabelText($botLang['textbot']['affiliates'] ?? '👥 زیرمجموعه‌گیری'),
    'text_Tariff_list' => customEmojiLabelText($botLang['textbot']['tariffList'] ?? '💵 تعرفه اشتراک‌ها'),
    'text_support' => customEmojiLabelText($botLang['textbot']['support'] ?? '☎️ پشتیبانی'),
    'text_help' => customEmojiLabelText($botLang['textbot']['help'] ?? '📚 آموزش'),
    'text_agentpanel' => customEmojiLabelText($botLang['textbot']['agentPanel'] ?? '🧑‍💼 پنل نمایندگی'),
    'text_requestagent' => customEmojiLabelText($botLang['textbot']['requestAgent'] ?? '📝 درخواست نمایندگی'),
];
$shopCatalog = [
    'btn_shop' => shopT('btn_shop', $fakeUser),
    'btn_orders' => shopT('btn_orders', $fakeUser),
    'btn_recover' => shopT('btn_recover', $fakeUser),
    'btn_apikey' => shopT('btn_apikey', $fakeUser),
];
$walletCatalog = [
    'discount' => customEmojiLabelText($botLang['textbot']['discount'] ?? '🎁 کد هدیه'),
    'addBalance' => customEmojiLabelText($botLang['textbot']['addBalance'] ?? '💳 شارژ حساب'),
    'changeButton' => customEmojiLabelText($botLang['language']['changeButton'] ?? '🌏 تغییر زبان'),
    'backbtn' => customEmojiLabelText($botLang['users']['backbtn'] ?? '🔙 بازگشت'),
];

$hydrateRows = static function (string $sec, array $rows, array $catalog) use ($allStyles): array {
    $out = [];
    foreach ($rows as $ri => $row) {
        if (!is_array($row)) continue;
        $rOut = [];
        foreach ($row as $ci => $btn) {
            $k = (string) ($btn['text'] ?? '');
            if (!isset($catalog[$k])) continue;
            $savedLabel = $allStyles[$sec][$k]['label'] ?? '';
            $style = array_key_exists('style', $btn)
                ? menuStyleNormalize((string) $btn['style'])
                : menuStyleNormalize((string) ($allStyles[$sec][$k]['style'] ?? ''));
            $rOut[] = [
                'section' => $sec,
                'key' => $k,
                'label' => $savedLabel !== '' ? $savedLabel : $catalog[$k],
                'style' => $style,
                'row' => $ri,
                'col' => $ci,
                'rowLen' => count($row),
            ];
        }
        if ($rOut) $out[] = $rOut;
    }
    return $out;
};

$mainRows = $hydrateRows('main', menuLayoutLoad('main', menuDefaultMainKeyboard()), $mainCatalog);
$shopRows = $hydrateRows('shop', menuLayoutLoad('shop', menuDefaultShopKeyboard()), $shopCatalog);
$walletRows = $hydrateRows('wallet', menuLayoutLoad('wallet', menuDefaultWalletKeyboard()), $walletCatalog);

$payItems = [];
foreach ([
    'tetrapay' => [$botLang['textbot']['tetrapay'] ?? '💳 درگاه تتراپی (TetraPay)', 'primary'],
    'zarinPal' => [customEmojiLabelText($botLang['textbot']['zarinPal'] ?? '💳 زرین‌پال'), ''],
    'variza' => [customEmojiLabelText($botLang['textbot']['variza'] ?? '💳 واریزا'), ''],
    'starTelegram' => [customEmojiLabelText($botLang['textbot']['starTelegram'] ?? '⭐ Telegram Stars'), 'success'],
] as $pk => [$pDef, $pSt]) {
    $cfg = menuBtnConfig('payment', $pk, $pDef, $pSt);
    $payItems[] = ['section' => 'payment', 'key' => $pk, 'label' => $cfg['text'], 'style' => $cfg['style']];
}

// VPN categories & products
$vpnPanels = db_fetchAll($pdo, "SELECT name_panel, type, status FROM marzban_panel ORDER BY display_order, id");
$vpnCats = db_fetchAll($pdo, "SELECT id, remark, parent_id, display_order FROM category ORDER BY display_order, id");
$vpnProds = db_fetchAll($pdo, "SELECT id, name_product, price_product, Volume_constraint, Service_time, category, Location, status_product, is_custom_volume, min_volume, max_volume FROM product ORDER BY display_order, id");

// Shop categories & products
$shopCats = $pdo->query("SELECT id, name, parent_id, sort_order, is_active FROM shop_categories ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
$shopProds = $pdo->query("SELECT p.id, p.category_id, p.name, p.product_type, p.price, p.supplier_stock, p.is_active, (SELECT COUNT(*) FROM shop_stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS local_stock FROM shop_products p ORDER BY p.id ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($shopProds as &$sp) {
    $sp['stock_display'] = $sp['product_type'] === 'manual' ? '∞' : ($sp['product_type'] === 'supplier_api' ? (int) $sp['supplier_stock'] : (int) $sp['local_stock']);
}
unset($sp);

$treeData = [
    'mainRows' => $mainRows,
    'shopRows' => $shopRows,
    'walletRows' => $walletRows,
    'payItems' => $payItems,
    'messages' => $botMessages,
    'vpnPanels' => $vpnPanels,
    'vpnCats' => $vpnCats,
    'vpnProds' => $vpnProds,
    'shopCats' => $shopCats,
    'shopProds' => $shopProds,
];

$pageTitle = $panelLang === 'fa' ? 'نقشه درختی فروشگاه و فلوچارت ربات' : 'Visual Store Flow & Bot Tree';
$pageLede = $panelLang === 'fa'
    ? 'نمایش درختی تمام مسیرها، منوها، زیردسته‌ها، متن پیام‌ها و محصولات؛ روی هر گره کلیک کنید تا رنگ، متن، ترتیب یا والد آن را زنده ویرایش کنید.'
    : 'Interactive tree diagram of every bot menu, message, category, subcategory, and product with live inline editing.';
$activeNav = 'flow';
include __DIR__ . '/inc/layout_head.php';
?>

<style>
.fl-shell{display:grid;grid-template-columns:1fr 370px;gap:18px;align-items:start}
@media(max-width:1180px){.fl-shell{grid-template-columns:1fr}}
.fl-bar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;background:var(--sf);border:1px solid var(--bd);border-radius:14px;padding:10px 14px}
.fl-filters{display:flex;gap:6px;flex-wrap:wrap}
.fl-pill{padding:7px 13px;border-radius:9px;border:1px solid var(--bd);background:var(--sf2);color:var(--mute);font-size:.78rem;font-weight:600;transition:all .16s}
.fl-pill:hover{border-color:var(--bds);color:var(--text)}
.fl-pill.active{background:var(--grad);color:#fff;border-color:transparent;box-shadow:0 4px 16px var(--acg)}
.fl-tools{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.fl-canvas-wrap{background:radial-gradient(circle at 20% 0%,rgba(225,29,72,.08),transparent 45%),#08090D;border:1px solid var(--bd);border-radius:18px;padding:22px;overflow:auto;min-height:620px;max-height:78vh;position:relative;background-image:radial-gradient(rgba(255,255,255,.04) 1px,transparent 0),radial-gradient(circle at 50% 0%,rgba(225,29,72,.08),transparent 55%);background-size:22px 22px,100% 100%}
.fl-zoom-stage{transform-origin:top right;transition:transform .16s ease}
html[dir="ltr"] .fl-zoom-stage{transform-origin:top left}

/* Tree lines (RTL aware via logical properties) */
.tr-root{list-style:none;margin:0;padding:0}
.tr-children{list-style:none;margin:10px 0 6px;padding:0;padding-inline-start:26px;position:relative}
.tr-children::before{content:"";position:absolute;top:0;bottom:14px;inset-inline-start:10px;width:2px;background:linear-gradient(180deg,rgba(225,29,72,.45),rgba(255,255,255,.1))}
.tr-item{position:relative;margin:8px 0}
.tr-item::before{content:"";position:absolute;top:19px;inset-inline-start:-16px;width:16px;height:2px;background:rgba(255,255,255,.14)}
.tr-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.tr-toggle{width:22px;height:22px;border-radius:7px;border:1px solid var(--bds);background:var(--sf2);color:var(--text2);font-size:11px;display:grid;place-items:center;flex-shrink:0;transition:all .15s}
.tr-toggle:hover{border-color:var(--ac);color:#fff;background:var(--acs)}
.tr-item.collapsed > .tr-children{display:none}
.tr-item.collapsed > .tr-row .tr-toggle{transform:rotate(-90deg)}
html[dir="rtl"] .tr-item.collapsed > .tr-row .tr-toggle{transform:rotate(90deg)}

/* Node cards */
.nd{display:inline-flex;align-items:center;gap:9px;padding:8px 13px;border-radius:12px;border:1.5px solid rgba(255,255,255,.09);background:rgba(18,19,26,.92);color:var(--text);cursor:pointer;transition:transform .14s,box-shadow .16s,border-color .16s;max-width:100%}
.nd:hover{transform:translateY(-1px);border-color:rgba(255,255,255,.24);box-shadow:0 8px 22px rgba(0,0,0,.45)}
.nd.selected{border-color:#FB375F !important;box-shadow:0 0 0 2px rgba(225,29,72,.35),0 10px 26px rgba(225,29,72,.28) !important}
.nd-root{background:var(--grad);border-color:transparent;color:#fff;font-weight:800;padding:10px 18px;box-shadow:0 8px 28px var(--acg)}
.nd-btn{background:#161923}
.nd-btn.st-primary{background:rgba(31,111,235,.22);border-color:#388BFD;color:#dbeafe}
.nd-btn.st-success{background:rgba(31,136,61,.24);border-color:#2DA44E;color:#dcfce7}
.nd-btn.st-danger{background:rgba(207,34,46,.24);border-color:#F85149;color:#fee2e2}
.nd-msg{background:rgba(245,158,11,.08);border-color:rgba(245,158,11,.35);flex-direction:column;align-items:flex-start;gap:4px;max-width:460px}
.nd-msg-pre{font-size:.72rem;color:var(--mute);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:410px}
.nd-cat{background:rgba(139,92,246,.11);border-color:rgba(139,92,246,.34)}
.nd-subcat{background:rgba(56,189,248,.1);border-color:rgba(56,189,248,.3)}
.nd-prod{background:rgba(255,255,255,.03);border-color:rgba(255,255,255,.08);padding:6px 11px;font-size:.79rem}
.nd-panel{background:rgba(34,197,94,.08);border-color:rgba(34,197,94,.28);padding:6px 11px;font-size:.79rem}
.nd-tag{font-size:.66rem;padding:2px 7px;border-radius:99px;background:rgba(255,255,255,.07);color:var(--mute);font-weight:700}
.nd-quick{padding:5px 9px;border-radius:8px;border:1px dashed var(--bds);background:transparent;color:var(--mute);font-size:.72rem}
.nd-quick:hover{border-color:var(--ac);color:#fff;background:var(--acs)}

/* Inspector */
.fl-inspector{position:sticky;top:84px}
.cpills{display:grid;grid-template-columns:repeat(4,1fr);gap:7px}
.cpill{padding:8px 4px;border-radius:9px;border:1.5px solid var(--bd);background:var(--sf2);color:var(--text2);font-size:.74rem;font-weight:600;display:flex;flex-direction:column;align-items:center;gap:5px;cursor:pointer}
.cpill .sw{width:20px;height:20px;border-radius:50%;border:2px solid rgba(255,255,255,.18)}
.cpill.active{border-color:var(--ac);background:var(--acs);color:#fff}
.mv-grid{display:grid;grid-template-columns:1fr 1fr;gap:7px;margin-top:6px}
</style>

<div class="fl-bar fade-up">
    <div class="fl-filters">
        <button class="fl-pill active" data-branch="all" onclick="setBranch('all', this)">🌳 همه بخش‌ها</button>
        <button class="fl-pill" data-branch="shop" onclick="setBranch('shop', this)">🛒 فروشگاه محصولات</button>
        <button class="fl-pill" data-branch="vpn" onclick="setBranch('vpn', this)">🔐 خرید اشتراک VPN</button>
        <button class="fl-pill" data-branch="wallet" onclick="setBranch('wallet', this)">🏦 کیف پول و درگاه‌ها</button>
        <button class="fl-pill" data-branch="other" onclick="setBranch('other', this)">⚡ سایر منوها</button>
    </div>
    <div class="fl-tools">
        <button class="btn btn-ghost btn-sm" onclick="expandAll(true)">📂 باز کردن همه</button>
        <button class="btn btn-ghost btn-sm" onclick="expandAll(false)">📁 بستن همه</button>
        <button class="btn btn-ghost btn-sm" onclick="setZoom(-0.1)">➖</button>
        <span id="zoomLbl" style="font-size:.76rem;color:var(--mute);min-width:42px;text-align:center">100%</span>
        <button class="btn btn-ghost btn-sm" onclick="setZoom(0.1)">➕</button>
        <a href="keyboard.php" class="btn btn-primary btn-sm">🎨 چیدمان جدولی</a>
    </div>
</div>

<div class="fl-shell fade-up">
    <div class="fl-canvas-wrap">
        <div id="zoomStage" class="fl-zoom-stage">
            <ul class="tr-root" id="treeHost"></ul>
        </div>
    </div>

    <div class="card fl-inspector">
        <div class="card-head">
            <div>
                <div class="card-title" id="insTitle">🎛 بازرس زنده گره</div>
                <div class="card-subtitle" id="insSub">روی هر دکمه، پیام، دسته‌بندی یا زیردسته در نمودار کلیک کنید</div>
            </div>
        </div>
        <div class="card-body" id="insBody">
            <div style="padding:26px 8px;text-align:center;color:var(--mute);font-size:.84rem;line-height:1.9">
                روی هر گره از درخت سمت راست کلیک کنید تا:<br>
                • متن و رنگ دکمه‌های تلگرام را عوض کنید<br>
                • جایگاه و سطر دکمه را جابجا کنید<br>
                • متن پیام منوی بعدی را ویرایش کنید<br>
                • دسته‌بندی و <b>زیردسته‌بندی</b> جدید بسازید
            </div>
        </div>
    </div>
</div>

<script>
(function(){
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var DATA = <?= json_encode($treeData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var activeBranch = 'all';
    var zoom = 1.0;
    var selectedNodeId = '';
    var collapsedMap = {};

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function api(payload, cb) {
        fetch('flow.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(payload)
        })
        .then(function(r){ return r.json(); })
        .then(function(j){
            if (!j.ok) { showToast(j.error || 'خطا در ذخیره', 'error'); return; }
            showToast('ذخیره شد و روی ربات اعمال شد ✅', 'success');
            if (cb) cb(j);
        })
        .catch(function(){ showToast('خطای ارتباط با سرور', 'error'); });
    }

    function buildShopCatTree(parentId) {
        var nodes = [];
        DATA.shopCats.filter(function(c){ return Number(c.parent_id || 0) === Number(parentId); }).forEach(function(c){
            var subChildren = buildShopCatTree(c.id);
            var prodChildren = DATA.shopProds.filter(function(p){ return Number(p.category_id) === Number(c.id); }).map(function(p){
                return {
                    uid: 'sprod-' + p.id,
                    type: 'product',
                    store: 'shop',
                    label: p.name,
                    badge: Number(p.price).toLocaleString('en-US') + ' ت | موجودی: ' + p.stock_display,
                    active: Number(p.is_active) === 1,
                    raw: p,
                    children: []
                };
            });
            nodes.push({
                uid: 'scat-' + c.id,
                type: Number(parentId) > 0 ? 'subcat' : 'cat',
                table: 'shop_categories',
                label: c.name,
                badge: prodChildren.length + ' محصول' + (subChildren.length ? ' / ' + subChildren.length + ' زیردسته' : ''),
                raw: c,
                children: subChildren.concat(prodChildren)
            });
        });
        return nodes;
    }

    function buildVpnCatTree(parentId) {
        var nodes = [];
        DATA.vpnCats.filter(function(c){ return Number(c.parent_id || 0) === Number(parentId); }).forEach(function(c){
            var subChildren = buildVpnCatTree(c.id);
            var prodChildren = DATA.vpnProds.filter(function(p){ return String(p.category || '').trim() === String(c.remark || '').trim(); }).map(function(p){
                var volTxt = Number(p.is_custom_volume) === 1
                    ? ('دلخواه ' + parseFloat(p.min_volume) + '-' + parseFloat(p.max_volume) + 'GB')
                    : (Number(p.Volume_constraint) <= 0 ? 'نامحدود' : (Number(p.Volume_constraint) < 1 ? Math.round(Number(p.Volume_constraint) * 1024) + 'MB' : p.Volume_constraint + 'GB'));
                return {
                    uid: 'vprod-' + p.id,
                    type: 'product',
                    store: 'vpn',
                    label: p.name_product,
                    badge: Number(p.price_product).toLocaleString('en-US') + ' ت | ' + volTxt,
                    active: p.status_product !== 'disable',
                    raw: p,
                    children: []
                };
            });
            nodes.push({
                uid: 'vcat-' + c.id,
                type: Number(parentId) > 0 ? 'subcat' : 'cat',
                table: 'category',
                label: c.remark,
                badge: prodChildren.length + ' محصول' + (subChildren.length ? ' / ' + subChildren.length + ' زیردسته' : ''),
                raw: c,
                children: subChildren.concat(prodChildren)
            });
        });
        return nodes;
    }

    function msgNode(key) {
        var m = DATA.messages[key] || { key: key, title: key, text: '' };
        return { uid: 'msg-' + key, type: 'message', label: m.title, preview: m.text, raw: m, children: [] };
    }

    function branchForMainKey(k) {
        if (k === 'text_shop') {
            var shopInlineChildren = [];
            DATA.shopRows.forEach(function(r){
                r.forEach(function(b){
                    var sub = [];
                    if (b.key === 'btn_shop') {
                        sub = buildShopCatTree(0);
                    }
                    shopInlineChildren.push({
                        uid: 'btn-shop-' + b.key,
                        type: 'button',
                        section: 'shop',
                        label: b.label,
                        style: b.style,
                        badge: 'سطر ' + (b.row + 1),
                        raw: b,
                        children: sub
                    });
                });
            });
            return shopInlineChildren;
        }
        if (k === 'text_sell') {
            var panelKids = DATA.vpnPanels.map(function(pl){
                return {
                    uid: 'panel-' + pl.name_panel,
                    type: 'panel',
                    label: '🖥 پنل: ' + pl.name_panel,
                    badge: pl.type + (pl.status === 'active' ? ' ✅' : ' ⛔'),
                    children: []
                };
            });
            var vpnTree = buildVpnCatTree(0);
            var uncat = DATA.vpnProds.filter(function(p){ return !p.category; }).map(function(p){
                return { uid: 'vprod-' + p.id, type: 'product', store: 'vpn', label: p.name_product, badge: Number(p.price_product).toLocaleString('en-US') + ' ت', active: true, raw: p, children: [] };
            });
            var msgSelectLoc = msgNode('textbot.selectLocation');
            msgSelectLoc.children = panelKids;
            var msgCats = msgNode('users.sell.selectCategory');
            msgCats.children = vpnTree.concat(uncat);
            var msgPre = msgNode('textbot.preInvoice');
            msgPre.children = [msgNode('textbot.afterPay')];
            return [msgSelectLoc, msgCats, msgNode('users.sell.serviceSelect'), msgPre];
        }
        if (k === 'accountwallet') {
            var wKids = [];
            DATA.walletRows.forEach(function(r){
                r.forEach(function(b){
                    var kids = [];
                    if (b.key === 'addBalance') {
                        kids = DATA.payItems.map(function(pb){
                            return { uid: 'btn-pay-' + pb.key, type: 'button', section: 'payment', label: pb.label, style: pb.style, badge: 'درگاه پرداخت', raw: pb, children: [] };
                        });
                    }
                    wKids.push({ uid: 'btn-wallet-' + b.key, type: 'button', section: 'wallet', label: b.label, style: b.style, badge: 'سطر ' + (b.row + 1), raw: b, children: kids });
                });
            });
            return wKids;
        }
        if (k === 'text_usertest') {
            return [msgNode('users.usertest.unavailable')];
        }
        if (k === 'text_help' || k === 'text_support') {
            return [msgNode('textbot.rules')];
        }
        return [];
    }

    function matchBranch(key) {
        if (activeBranch === 'all') return true;
        if (activeBranch === 'shop') return key === 'text_shop' || key === 'text_shop_orders';
        if (activeBranch === 'vpn') return key === 'text_sell' || key === 'text_extend' || key === 'text_usertest' || key === 'text_Purchased_services' || key === 'text_Tariff_list';
        if (activeBranch === 'wallet') return key === 'accountwallet';
        if (activeBranch === 'other') return !['text_shop','text_shop_orders','text_sell','text_extend','text_usertest','text_Purchased_services','text_Tariff_list','accountwallet'].includes(key);
        return true;
    }

    function buildFullTree() {
        var startMsg = msgNode('textbot.start');
        var mainKids = [];
        DATA.mainRows.forEach(function(r){
            r.forEach(function(b){
                if (!matchBranch(b.key)) return;
                mainKids.push({
                    uid: 'btn-main-' + b.key,
                    type: 'button',
                    section: 'main',
                    label: b.label,
                    style: b.style,
                    badge: 'سطر ' + (b.row + 1) + (b.rowLen > 1 ? ' (کنار هم)' : ' (تکی)'),
                    raw: b,
                    children: branchForMainKey(b.key)
                });
            });
        });
        return {
            uid: 'root',
            type: 'root',
            label: '🤖 ربات و فروشگاه (منوی اصلی /start)',
            children: [startMsg].concat(mainKids)
        };
    }

    var NODE_INDEX = {};
    function renderNode(node) {
        NODE_INDEX[node.uid] = node;
        var li = document.createElement('li');
        li.className = 'tr-item' + (collapsedMap[node.uid] ? ' collapsed' : '');
        var hasKids = node.children && node.children.length > 0;
        var canAddSub = (node.type === 'cat' || node.type === 'subcat');

        var row = document.createElement('div');
        row.className = 'tr-row';

        if (hasKids) {
            var tog = document.createElement('button');
            tog.type = 'button';
            tog.className = 'tr-toggle';
            tog.textContent = '▾';
            tog.onclick = function(e){
                e.stopPropagation();
                collapsedMap[node.uid] = !collapsedMap[node.uid];
                li.classList.toggle('collapsed', !!collapsedMap[node.uid]);
            };
            row.appendChild(tog);
        }

        var box = document.createElement('div');
        box.className = 'nd ' + (
            node.type === 'root' ? 'nd-root' :
            node.type === 'button' ? ('nd-btn' + (node.style ? ' st-' + node.style : '')) :
            node.type === 'message' ? 'nd-msg' :
            node.type === 'cat' ? 'nd-cat' :
            node.type === 'subcat' ? 'nd-subcat' :
            node.type === 'panel' ? 'nd-panel' : 'nd-prod'
        ) + (selectedNodeId === node.uid ? ' selected' : '');

        if (node.type === 'message') {
            var pre = String(node.preview || '').replace(/\s+/g, ' ').trim();
            box.innerHTML = '<div style="display:flex;align-items:center;gap:8px;width:100%"><span>💬 ' + esc(node.label) + '</span><span class="nd-tag">ویرایش متن</span></div>'
                + '<div class="nd-msg-pre">' + esc(pre || '—') + '</div>';
        } else {
            var prefix = node.type === 'cat' ? '📁 ' : (node.type === 'subcat' ? '📂 ' : (node.type === 'product' ? '📦 ' : ''));
            box.innerHTML = '<span>' + prefix + esc(node.label) + '</span>' + (node.badge ? '<span class="nd-tag">' + esc(node.badge) + '</span>' : '');
        }

        box.onclick = function(){
            selectedNodeId = node.uid;
            document.querySelectorAll('.nd.selected').forEach(function(el){ el.classList.remove('selected'); });
            box.classList.add('selected');
            openInspector(node);
        };
        row.appendChild(box);

        if (canAddSub) {
            var qbtn = document.createElement('button');
            qbtn.type = 'button';
            qbtn.className = 'nd-quick';
            qbtn.textContent = '+ زیردسته';
            qbtn.onclick = function(e){
                e.stopPropagation();
                openAddSubcategory(node.table, node.raw.id, node.label);
            };
            row.appendChild(qbtn);
        }

        li.appendChild(row);
        if (hasKids) {
            var ul = document.createElement('ul');
            ul.className = 'tr-children';
            node.children.forEach(function(ch){ ul.appendChild(renderNode(ch)); });
            li.appendChild(ul);
        }
        return li;
    }

    function renderTree() {
        NODE_INDEX = {};
        var host = document.getElementById('treeHost');
        host.innerHTML = '';
        host.appendChild(renderNode(buildFullTree()));
        if (selectedNodeId && NODE_INDEX[selectedNodeId]) {
            openInspector(NODE_INDEX[selectedNodeId]);
        }
    }

    function openAddSubcategory(table, parentId, parentLabel) {
        var titleEl = document.getElementById('insTitle');
        var subEl = document.getElementById('insSub');
        var body = document.getElementById('insBody');
        titleEl.textContent = '➕ افزودن زیردسته جدید';
        subEl.textContent = 'زیرمجموعه: ' + parentLabel;
        body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
            + '<div class="field"><label>نام زیردسته</label><input type="text" id="newSubName" class="input" placeholder="مثلاً سرور آلمان VIP" autofocus></div>'
            + '<button type="button" class="btn btn-primary" id="saveNewSubBtn">💾 ساخت زیردسته و اتصال به درخت</button>'
            + '</div>';
        document.getElementById('saveNewSubBtn').onclick = function(){
            var name = document.getElementById('newSubName').value.trim();
            if (!name) { showToast('نام زیردسته را بنویسید', 'error'); return; }
            api({ action: 'add_subcategory', table: table, parent_id: parentId, name: name }, function(){
                window.location.reload();
            });
        };
    }

    function openInspector(node) {
        var titleEl = document.getElementById('insTitle');
        var subEl = document.getElementById('insSub');
        var body = document.getElementById('insBody');

        if (node.type === 'button') {
            var b = node.raw;
            titleEl.textContent = '🔘 ویرایش دکمه منو';
            subEl.textContent = 'بخش: ' + b.section + ' | شناسه: ' + b.key;
            var curStyle = b.style || '';
            var moveBtns = b.section !== 'payment'
                ? '<div class="field"><label>تغییر چیدمان و سطر دکمه</label><div class="mv-grid">'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="up">⬆️ یک سطر بالاتر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="down">⬇️ یک سطر پایین‌تر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="merge_prev">◀️ کنار دکمه سطر قبل</button>'
                    + (b.rowLen > 1 ? '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="split_row">↩️ سطر مجزا شود</button>' : '')
                    + '</div></div>'
                : '';

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:14px">'
                + '<div class="field"><label>متن دکمه در تلگرام</label><input type="text" id="insBtnLabel" class="input" value="' + esc(b.label) + '"></div>'
                + '<div class="field"><label>رنگ دکمه (Bot API 9.4)</label><div class="cpills">'
                + [['', 'پیش‌فرض', '#2A2D39'], ['primary', 'آبی', '#1F6FEB'], ['success', 'سبز', '#1F883D'], ['danger', 'قرمز', '#CF222E']].map(function(c){
                    return '<div class="cpill' + (curStyle === c[0] ? ' active' : '') + '" data-st="' + c[0] + '"><span class="sw" style="background:' + c[2] + '"></span><span>' + c[1] + '</span></div>';
                }).join('')
                + '</div></div>'
                + moveBtns
                + '<button type="button" class="btn btn-primary" id="insSaveBtn">💾 ذخیره تغییرات دکمه</button>'
                + '</div>';

            body.querySelectorAll('.cpill').forEach(function(p){
                p.onclick = function(){
                    curStyle = p.getAttribute('data-st');
                    body.querySelectorAll('.cpill').forEach(function(x){ x.classList.toggle('active', x === p); });
                };
            });
            body.querySelectorAll('.mv-op').forEach(function(mb){
                mb.onclick = function(){
                    var newLabel = document.getElementById('insBtnLabel').value.trim();
                    api({ action: 'save_button', section: b.section, key: b.key, label: newLabel, style: curStyle, move: mb.getAttribute('data-mv') }, function(){
                        window.location.reload();
                    });
                };
            });
            document.getElementById('insSaveBtn').onclick = function(){
                var newLabel = document.getElementById('insBtnLabel').value.trim();
                api({ action: 'save_button', section: b.section, key: b.key, label: newLabel, style: curStyle }, function(){
                    b.label = newLabel;
                    b.style = curStyle;
                    node.label = newLabel;
                    node.style = curStyle;
                    renderTree();
                });
            };
            return;
        }

        if (node.type === 'message') {
            var m = node.raw;
            titleEl.textContent = '💬 ویرایش متن پیام ربات';
            subEl.textContent = m.title + ' (' + m.key + ')';
            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="field"><label>متن پیام ارسالی به کاربر (از متغیرهای {} داخل متن محافظت کنید)</label>'
                + '<textarea id="insMsgVal" class="textarea" rows="10">' + esc(m.text) + '</textarea></div>'
                + '<button type="button" class="btn btn-primary" id="insSaveMsg">💾 ذخیره متن پیام</button>'
                + '</div>';
            document.getElementById('insSaveMsg').onclick = function(){
                var val = document.getElementById('insMsgVal').value;
                api({ action: 'save_bottext', key: m.key, value: val }, function(){
                    m.text = val;
                    node.preview = val;
                    renderTree();
                });
            };
            return;
        }

        if (node.type === 'cat' || node.type === 'subcat') {
            var c = node.raw;
            var isVpn = node.table === 'category';
            var list = isVpn ? DATA.vpnCats : DATA.shopCats;
            titleEl.textContent = isVpn ? '📁 ویرایش دسته‌بندی VPN' : '🛒 ویرایش دسته‌بندی فروشگاه';
            subEl.textContent = 'شناسه #' + c.id;
            var parentOpts = '<option value="0">— دسته اصلی (سطح اول) —</option>' + list.filter(function(x){ return Number(x.id) !== Number(c.id); }).map(function(x){
                var nm = isVpn ? x.remark : x.name;
                return '<option value="' + x.id + '"' + (Number(c.parent_id || 0) === Number(x.id) ? ' selected' : '') + '>' + esc(nm) + '</option>';
            }).join('');

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="field"><label>نام دسته / زیردسته</label><input type="text" id="insCatName" class="input" value="' + esc(isVpn ? c.remark : c.name) + '"></div>'
                + '<div class="field"><label>دسته والد (تبدیل به زیردسته یا برعکس)</label><select id="insCatParent" class="select">' + parentOpts + '</select></div>'
                + '<div class="field"><label>ترتیب نمایش</label><input type="number" id="insCatSort" class="input" value="' + esc(isVpn ? (c.display_order || 0) : (c.sort_order || 0)) + '"></div>'
                + (isVpn ? '' : '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="insCatActive"' + (Number(c.is_active) === 1 ? ' checked' : '') + '><span>دسته‌بندی فعال باشد</span></label>')
                + '<button type="button" class="btn btn-primary" id="insSaveCat">💾 ذخیره دسته‌بندی</button>'
                + '<button type="button" class="btn btn-ghost" id="insAddSubBtn">➕ افزودن زیردسته جدید داخل همین دسته</button>'
                + '</div>';

            document.getElementById('insSaveCat').onclick = function(){
                var payload = {
                    action: 'save_category',
                    table: node.table,
                    id: c.id,
                    name: document.getElementById('insCatName').value.trim(),
                    parent_id: Number(document.getElementById('insCatParent').value || 0),
                    sort_order: Number(document.getElementById('insCatSort').value || 0),
                    is_active: isVpn ? 1 : (document.getElementById('insCatActive').checked ? 1 : 0)
                };
                api(payload, function(){ window.location.reload(); });
            };
            document.getElementById('insAddSubBtn').onclick = function(){
                openAddSubcategory(node.table, c.id, isVpn ? c.remark : c.name);
            };
            return;
        }

        if (node.type === 'product') {
            var p = node.raw;
            titleEl.textContent = '📦 مشخصات محصول';
            subEl.textContent = node.label;
            var href = node.store === 'vpn' ? 'product.php' : 'shop.php?tab=products';
            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:10px;font-size:.84rem">'
                + '<div>وضعیت: <b>' + (node.active ? '✅ فعال' : '⛔ غیرفعال') + '</b></div>'
                + '<div>مشخصات: <b>' + esc(node.badge) + '</b></div>'
                + '<a href="' + href + '" class="btn btn-primary">✏️ ویرایش کامل این محصول</a>'
                + '</div>';
            return;
        }

        titleEl.textContent = esc(node.label);
        subEl.textContent = node.badge || '';
        body.innerHTML = '<div style="color:var(--mute);font-size:.84rem">این گره فقط برای نمایش ساختار مسیر است. روی دکمه‌ها، پیام‌ها یا دسته‌بندی‌ها کلیک کنید تا ویرایش زنده انجام دهید.</div>';
    }

    window.setBranch = function(branch, btn) {
        activeBranch = branch;
        document.querySelectorAll('.fl-pill').forEach(function(p){ p.classList.toggle('active', p === btn); });
        renderTree();
    };
    window.expandAll = function(open) {
        Object.keys(NODE_INDEX).forEach(function(k){
            if (k !== 'root') collapsedMap[k] = !open;
        });
        renderTree();
    };
    window.setZoom = function(delta) {
        zoom = Math.min(1.25, Math.max(0.65, Math.round((zoom + delta) * 100) / 100));
        document.getElementById('zoomStage').style.transform = 'scale(' + zoom + ')';
        document.getElementById('zoomLbl').textContent = Math.round(zoom * 100) + '%';
    };

    renderTree();
})();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
