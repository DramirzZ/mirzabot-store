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
    $pCol = $pdo->query("SHOW COLUMNS FROM product LIKE 'is_custom_volume'")->fetch();
    if (!$pCol) {
        $pdo->exec("ALTER TABLE product ADD COLUMN is_custom_volume TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN min_volume DECIMAL(12,4) NOT NULL DEFAULT 0, ADD COLUMN max_volume DECIMAL(12,4) NOT NULL DEFAULT 0");
    }
} catch (Throwable $e) {
}

$langCode = in_array($panelLang, ['fa', 'en', 'ru', 'zh', 'ar'], true) ? $panelLang : 'fa';

$parseDecimalVol = static function ($raw): string {
    $s = strtr(trim((string) $raw), [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ',' => '.', '/' => '.', '٫' => '.',
    ]);
    if ($s === '' || !is_numeric($s) || (float) $s <= 0) {
        return '0';
    }
    $clean = rtrim(rtrim(sprintf('%.4f', round((float) $s, 4)), '0'), '.');
    return $clean === '' ? '0' : $clean;
};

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
                        if ($style === '') unset($btn['style']);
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
        if (!is_array($overrideTexts)) $overrideTexts = [];
        $segments = explode('.', $textKey);
        if (trim($textVal) === '') {
            $node = &$overrideTexts;
            $last = array_pop($segments);
            foreach ($segments as $seg) {
                if (!isset($node[$seg]) || !is_array($node[$seg])) { $node = null; break; }
                $node = &$node[$seg];
            }
            if (is_array($node)) unset($node[$last]);
            unset($node);
        } else {
            $node = &$overrideTexts;
            foreach ($segments as $seg) {
                if (!isset($node[$seg]) || !is_array($node[$seg])) $node[$seg] = [];
                $node = &$node[$seg];
            }
            $node = $textVal;
            unset($node);
        }
        $overrideDir = dirname($overrideFile);
        $saved = (is_dir($overrideDir) || @mkdir($overrideDir, 0755, true))
            && @file_put_contents($overrideFile, "<?php\n\nreturn " . var_export($overrideTexts, true) . ";\n", LOCK_EX) !== false;
        if ($saved && function_exists('opcache_invalidate')) opcache_invalidate($overrideFile, true);
        echo json_encode(['ok' => $saved, 'error' => $saved ? null : 'خطا در نوشتن فایل override']);
        exit;
    }

    if ($action === 'save_category') {
        $table = (string) ($payload['table'] ?? '');
        $id = (int) ($payload['id'] ?? 0);
        $name = trim((string) ($payload['name'] ?? ''));
        $parentId = max(0, (int) ($payload['parent_id'] ?? 0));
        $sortOrder = (int) ($payload['sort_order'] ?? 0);
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));
        if ($id <= 0 || $name === '' || !in_array($table, ['category', 'shop_categories'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'پارامترهای دسته‌بندی نامعتبر است']);
            exit;
        }
        if ($parentId === $id) $parentId = 0;

        if ($table === 'category') {
            $oldStmt = $pdo->prepare("SELECT remark FROM category WHERE id = ? LIMIT 1");
            $oldStmt->execute([$id]);
            $oldName = (string) ($oldStmt->fetchColumn() ?: '');
            $pdo->prepare("UPDATE category SET remark = ?, parent_id = ?, display_order = ? WHERE id = ?")
                ->execute([$name, $parentId, $sortOrder, $id]);
            if ($oldName !== '' && $oldName !== $name) {
                $pdo->prepare("UPDATE product SET category = ? WHERE category = ?")->execute([$name, $oldName]);
            }
            $styleSec = 'vpn_cat';
        } else {
            $active = !empty($payload['is_active']) ? 1 : 0;
            $pdo->prepare("UPDATE shop_categories SET name = ?, parent_id = ?, sort_order = ?, is_active = ? WHERE id = ?")
                ->execute([$name, $parentId, $sortOrder, $active, $id]);
            $styleSec = 'shop_cat';
        }

        $styles = menuStylesLoad();
        if (!isset($styles[$styleSec]) || !is_array($styles[$styleSec])) $styles[$styleSec] = [];
        $styles[$styleSec][(string) $id] = ['style' => $style];
        menuStylesSave($styles);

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

    if ($action === 'save_vpn_product') {
        $id = (int) ($payload['id'] ?? 0);
        $name = trim((string) ($payload['name_product'] ?? ''));
        if ($id <= 0 || $name === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'نام محصول الزامی است']);
            exit;
        }
        $isCustom = !empty($payload['is_custom_volume']) ? 1 : 0;
        $minVol = $parseDecimalVol($payload['min_volume'] ?? '0');
        $maxVol = $parseDecimalVol($payload['max_volume'] ?? '0');
        if ($isCustom) {
            if ((float) $minVol <= 0 || (float) $maxVol < (float) $minVol) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'بازه حداقل و حداکثر حجم نامعتبر است']);
                exit;
            }
            $volStr = $minVol;
        } else {
            $volStr = $parseDecimalVol($payload['Volume_constraint'] ?? '0');
        }
        $price = max(0, (int) ($payload['price_product'] ?? 0));
        $time = max(0, (int) ($payload['Service_time'] ?? 0));
        $loc = trim((string) ($payload['Location'] ?? '/all'));
        $cat = trim((string) ($payload['category'] ?? ''));
        $agent = in_array(($payload['agent'] ?? 'f'), ['f', 'n', 'n2'], true) ? $payload['agent'] : 'f';
        $limitIp = max(0, (int) ($payload['limit_ip'] ?? 0));
        $status = ($payload['status_product'] ?? 'active') === 'disable' ? 'disable' : 'active';
        $note = trim((string) ($payload['note'] ?? ''));
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));

        $pdo->prepare("UPDATE product SET name_product=?, price_product=?, Volume_constraint=?, is_custom_volume=?, min_volume=?, max_volume=?, Service_time=?, Location=?, category=?, agent=?, limit_ip=?, status_product=?, note=? WHERE id=?")
            ->execute([$name, $price, $volStr, $isCustom, $minVol, $maxVol, $time, $loc, $cat, $agent, $limitIp, $status, $note, $id]);

        $styles = menuStylesLoad();
        if (!isset($styles['vpn_prod']) || !is_array($styles['vpn_prod'])) $styles['vpn_prod'] = [];
        $styles['vpn_prod'][(string) $id] = ['style' => $style];
        menuStylesSave($styles);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'save_shop_product') {
        $id = (int) ($payload['id'] ?? 0);
        $name = trim((string) ($payload['name'] ?? ''));
        $catId = max(1, (int) ($payload['category_id'] ?? 0));
        $price = max(0, (int) ($payload['price'] ?? 0));
        $desc = trim((string) ($payload['description'] ?? ''));
        $isActive = !empty($payload['is_active']) ? 1 : 0;
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));
        if ($id <= 0 || $name === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'نام محصول الزامی است']);
            exit;
        }
        $pdo->prepare("UPDATE shop_products SET name=?, category_id=?, price=?, description=?, is_active=? WHERE id=?")
            ->execute([$name, $catId, $price, $desc, $isActive, $id]);

        $styles = menuStylesLoad();
        if (!isset($styles['shop_prod']) || !is_array($styles['shop_prod'])) $styles['shop_prod'] = [];
        $styles['shop_prod'][(string) $id] = ['style' => $style];
        menuStylesSave($styles);

        echo json_encode(['ok' => true]);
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
        if (!is_array($cur) || !array_key_exists($seg, $cur)) return '';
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
    'textbot.afterPay' => 'پیام تحویل سرویس',
    'users.usertest.unavailable' => 'پیام محدودیت اکانت تست',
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
                'section' => $sec, 'key' => $k,
                'label' => $savedLabel !== '' ? $savedLabel : $catalog[$k],
                'style' => $style, 'row' => $ri, 'col' => $ci, 'rowLen' => count($row),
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

$vpnPanels = db_fetchAll($pdo, "SELECT name_panel, type, status FROM marzban_panel ORDER BY display_order, id");
$vpnCats = db_fetchAll($pdo, "SELECT id, remark, parent_id, display_order FROM category ORDER BY display_order, id");
foreach ($vpnCats as &$vc) {
    $vc['style'] = menuStyleNormalize((string) ($allStyles['vpn_cat'][(string) $vc['id']]['style'] ?? ''));
}
unset($vc);

$vpnProds = db_fetchAll($pdo, "SELECT id, name_product, price_product, Volume_constraint, Service_time, Location, agent, note, category, limit_ip, status_product, is_custom_volume, min_volume, max_volume FROM product ORDER BY display_order, id");
foreach ($vpnProds as &$vp) {
    $vp['style'] = menuStyleNormalize((string) ($allStyles['vpn_prod'][(string) $vp['id']]['style'] ?? ''));
}
unset($vp);

$shopCats = $pdo->query("SELECT id, name, parent_id, sort_order, is_active FROM shop_categories ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($shopCats as &$sc) {
    $sc['style'] = menuStyleNormalize((string) ($allStyles['shop_cat'][(string) $sc['id']]['style'] ?? ''));
}
unset($sc);

$shopProds = $pdo->query("SELECT p.id, p.category_id, p.name, p.description, p.product_type, p.price, p.supplier_stock, p.is_active, (SELECT COUNT(*) FROM shop_stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS local_stock FROM shop_products p ORDER BY p.id ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($shopProds as &$sp) {
    $sp['stock_display'] = $sp['product_type'] === 'manual' ? '∞' : ($sp['product_type'] === 'supplier_api' ? (int) $sp['supplier_stock'] : (int) $sp['local_stock']);
    $sp['style'] = menuStyleNormalize((string) ($allStyles['shop_prod'][(string) $sp['id']]['style'] ?? ''));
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

$pageTitle = $panelLang === 'fa' ? 'فلوچارت درختی و ویرایش زنده فروشگاه' : 'Top-Down Bot Flowchart & Property Studio';
$pageLede = $panelLang === 'fa'
    ? 'نمای درختی کامل از /start تا تمام منوها، دسته‌ها، زیردسته‌ها و بسته‌ها — با کلیک روی هر گره، رنگ و تمام مشخصاتش را در همین صفحه ویرایش کنید.'
    : 'Top-down visual mind-map from /start to every menu, category, subcategory, and package with live full-property and color editing.';
$activeNav = 'flow';
include __DIR__ . '/inc/layout_head.php';
?>

<style>
.fc-bar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;background:rgba(12,13,18,.92);border:1px solid var(--bd);border-radius:16px;padding:10px 14px;backdrop-filter:blur(12px)}
.fc-filters,.fc-tools{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.fc-pill{padding:7px 13px;border-radius:9px;border:1px solid var(--bd);background:var(--sf2);color:var(--mute);font-size:.78rem;font-weight:600;transition:all .16s}
.fc-pill:hover{border-color:var(--bds);color:var(--text)}
.fc-pill.active{background:var(--grad);color:#fff;border-color:transparent;box-shadow:0 4px 16px var(--acg)}

.fc-shell{display:grid;grid-template-columns:1fr 390px;gap:16px;align-items:start}
@media(max-width:1240px){.fc-shell{grid-template-columns:1fr}}

/* Interactive Org-Chart Viewport */
.fc-viewport{
  position:relative;overflow:auto;height:76vh;min-height:580px;border-radius:20px;
  border:1px solid rgba(255,255,255,.09);
  background-color:#06070B;
  background-image:
    radial-gradient(ellipse 60% 35% at 50% 0%, rgba(225,29,72,.14), transparent 70%),
    radial-gradient(rgba(255,255,255,.055) 1px, transparent 0);
  background-size:100% 100%, 22px 22px;
  padding:28px 34px;cursor:grab;user-select:none;
  box-shadow:inset 0 0 80px rgba(0,0,0,.65);
}
.fc-viewport.grabbing{cursor:grabbing}
.fc-stage{position:relative;display:inline-flex;flex-direction:column;align-items:center;min-width:100%;transform-origin:top center;transition:transform .14s ease}
.fc-svg{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;z-index:1;overflow:visible}

/* Top-down Tree Flex Layout */
.org-branch{position:relative;display:flex;flex-direction:column;align-items:center;z-index:2}
.org-kids{display:flex;flex-direction:row;align-items:flex-start;justify-content:center;gap:22px;margin-top:46px}
.org-kids.vertical{flex-direction:column;align-items:center;gap:26px;margin-top:32px}
.org-branch.collapsed > .org-kids,
.org-branch.collapsed > .org-stack{display:none}

/* Nodes */
.fc-node{
  position:relative;min-width:170px;max-width:255px;padding:11px 14px;border-radius:14px;
  border:1.5px solid rgba(255,255,255,.11);background:rgba(15,17,24,.94);
  backdrop-filter:blur(10px);color:var(--text);cursor:pointer;text-align:center;
  box-shadow:0 10px 26px rgba(0,0,0,.5);transition:transform .16s,border-color .16s,box-shadow .18s;
}
.fc-node:hover{transform:translateY(-2px);border-color:rgba(255,255,255,.28);box-shadow:0 14px 30px rgba(0,0,0,.65)}
.fc-node.selected{border-color:#FB375F !important;box-shadow:0 0 0 2px rgba(225,29,72,.38),0 0 26px rgba(225,29,72,.35) !important}
.fc-node::before,.fc-node::after{content:"";position:absolute;left:50%;transform:translateX(-50%);width:8px;height:8px;border-radius:50%;pointer-events:none;opacity:.65}
.fc-node:not(.nd-root)::before{top:-5px;background:#475569;border:1.5px solid #06070B}
.org-branch.has-kids > .fc-node::after{bottom:-5px;background:#E11D48;border:1.5px solid #06070B}

.nd-root{
  background:linear-gradient(135deg,#FF2A5B 0%,#BE123C 100%);border-color:rgba(255,255,255,.25);
  color:#fff;padding:14px 30px;min-width:230px;border-radius:18px;
  box-shadow:0 0 38px rgba(225,29,72,.45),0 14px 32px rgba(0,0,0,.6);
}
.nd-root .fc-title{font-size:1rem;font-weight:800;letter-spacing:.02em}
.nd-msg{background:linear-gradient(180deg,rgba(245,158,11,.13),rgba(20,17,12,.94));border-color:rgba(245,158,11,.38)}
.nd-cat{background:linear-gradient(180deg,rgba(139,92,246,.15),rgba(17,15,26,.95));border-color:rgba(139,92,246,.42)}
.nd-subcat{background:linear-gradient(180deg,rgba(56,189,248,.13),rgba(13,20,28,.95));border-color:rgba(56,189,248,.38)}
.nd-panel{background:linear-gradient(180deg,rgba(34,197,94,.12),rgba(12,20,16,.95));border-color:rgba(34,197,94,.34)}

/* Telegram Button Color Accents on ANY Node */
.fc-node.st-primary,.stack-item.st-primary{background:linear-gradient(180deg,rgba(31,111,235,.32),rgba(14,24,44,.95)) !important;border-color:#388BFD !important;color:#eff6ff}
.fc-node.st-success,.stack-item.st-success{background:linear-gradient(180deg,rgba(31,136,61,.32),rgba(12,28,19,.95)) !important;border-color:#2DA44E !important;color:#ecfdf5}
.fc-node.st-danger,.stack-item.st-danger{background:linear-gradient(180deg,rgba(207,34,46,.32),rgba(34,13,18,.95)) !important;border-color:#F85149 !important;color:#fef2f2}

.fc-kicker{font-size:.66rem;color:var(--mute);margin-bottom:4px;display:flex;justify-content:center;align-items:center;gap:5px}
.fc-title{font-size:.84rem;font-weight:700;line-height:1.4;word-break:break-word}
.fc-sub{font-size:.71rem;color:var(--mute);margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fc-node.st-primary .fc-sub,.fc-node.st-success .fc-sub,.fc-node.st-danger .fc-sub{color:rgba(255,255,255,.72)}

.fc-tog{
  position:absolute;bottom:-13px;left:50%;transform:translateX(-50%);z-index:4;
  padding:1px 8px;border-radius:99px;border:1px solid var(--bds);background:#12131A;color:var(--text2);font-size:.67rem;font-weight:700;
}
.fc-tog:hover{border-color:var(--ac);color:#fff;background:var(--ac)}

/* Stacked Product Cards (matching sketch) */
.org-stack{
  margin-top:34px;position:relative;display:flex;flex-direction:column;gap:5px;min-width:215px;max-width:255px;
  padding:8px;border-radius:14px;border:1px solid rgba(255,255,255,.1);
  background:rgba(12,13,18,.94);box-shadow:0 12px 28px rgba(0,0,0,.55);
}
.stack-item{
  padding:8px 10px;border-radius:9px;border:1px solid rgba(255,255,255,.08);
  background:rgba(255,255,255,.035);cursor:pointer;text-align:right;transition:all .14s;
}
.stack-item:hover{border-color:rgba(255,255,255,.28);background:rgba(255,255,255,.07)}
.stack-item.selected{border-color:#FB375F !important;box-shadow:0 0 0 2px rgba(225,29,72,.35)}
.stack-item.off{opacity:.52}
.stack-name{font-size:.78rem;font-weight:700;display:flex;justify-content:space-between;gap:6px;align-items:center}
.stack-meta{font-size:.68rem;color:var(--mute);margin-top:2px;display:flex;justify-content:space-between}

/* Inspector */
.fc-ins{position:sticky;top:82px;max-height:76vh;display:flex;flex-direction:column}
.fc-ins .card-body{overflow-y:auto}
.cpills{display:grid;grid-template-columns:repeat(4,1fr);gap:7px}
.cpill{padding:8px 4px;border-radius:9px;border:1.5px solid var(--bd);background:var(--sf2);color:var(--text2);font-size:.74rem;font-weight:600;display:flex;flex-direction:column;align-items:center;gap:5px;cursor:pointer}
.cpill .sw{width:20px;height:20px;border-radius:50%;border:2px solid rgba(255,255,255,.18)}
.cpill.active{border-color:var(--ac);background:var(--acs);color:#fff}
.mv-grid{display:grid;grid-template-columns:1fr 1fr;gap:6px}
.ins-grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
</style>

<div class="fc-bar fade-up">
    <div class="fc-filters">
        <button class="fc-pill active" onclick="setBranch('all', this)">🌳 نمای کامل (/start)</button>
        <button class="fc-pill" onclick="setBranch('shop', this)">🛒 فروشگاه محصولات</button>
        <button class="fc-pill" onclick="setBranch('vpn', this)">🔐 خرید اشتراک VPN</button>
        <button class="fc-pill" onclick="setBranch('wallet', this)">🏦 کیف پول و درگاه‌ها</button>
        <button class="fc-pill" onclick="setBranch('other', this)">⚡ سایر منوها</button>
    </div>
    <div class="fc-tools">
        <button class="btn btn-ghost btn-sm" onclick="expandAll(true)">📂 باز کردن همه</button>
        <button class="btn btn-ghost btn-sm" onclick="expandAll(false)">📁 جمع‌کردن شاخه‌ها</button>
        <button class="btn btn-ghost btn-sm" onclick="setZoom(-0.1)">➖</button>
        <span id="zoomLbl" style="font-size:.76rem;color:var(--mute);min-width:40px;text-align:center">90%</span>
        <button class="btn btn-ghost btn-sm" onclick="setZoom(0.1)">➕</button>
        <button class="btn btn-ghost btn-sm" onclick="centerView()">🎯 وسط‌چین</button>
        <a href="keyboard.php" class="btn btn-primary btn-sm">🎨 چیدمان جدولی</a>
    </div>
</div>

<div class="fc-shell fade-up">
    <div class="fc-viewport" id="fcViewport">
        <div class="fc-stage" id="fcStage">
            <svg class="fc-svg" id="fcSvg"></svg>
            <div id="fcRootHost"></div>
        </div>
    </div>

    <div class="card fc-ins">
        <div class="card-head">
            <div>
                <div class="card-title" id="insTitle">🎛 بازرس و ویرایشگر زنده</div>
                <div class="card-subtitle" id="insSub">روی هر کارت یا بسته (مثل بسته ۱۰ گیگی) کلیک کنید</div>
            </div>
        </div>
        <div class="card-body" id="insBody">
            <div style="padding:26px 8px;text-align:center;color:var(--mute);font-size:.84rem;line-height:2">
                🖱 <b>با کشیدن موس</b> روی بوم حرکت کنید.<br><br>
                روی هر بخش از نمودار کلیک کنید تا همینجا:<br>
                • <b>رنگ دکمه تلگرامی</b> هر دکمه، دسته یا بسته را عوض کنید<br>
                • <b>تمام مشخصات بسته VPN</b> (نام، قیمت، حجم، حجم دلخواه، مدت، پنل، دسته، محدودیت IP، یادداشت) را ویرایش کنید<br>
                • <b>زیردسته‌بندی</b> بسازید و متن پیام‌ها را تغییر دهید
            </div>
        </div>
    </div>
</div>

<script>
(function(){
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var DATA = <?= json_encode($treeData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var activeBranch = 'all';
    var zoom = 0.9;
    var selectedUid = '';
    var collapsedMap = {};
    var NODE_MAP = {};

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
            showToast('تغییرات ذخیره شد ✅', 'success');
            if (cb) cb(j);
        })
        .catch(function(){ showToast('خطای ارتباط با سرور', 'error'); });
    }

    function colorSwatchesHtml(curStyle) {
        return '<div class="cpills">'
            + [['', 'پیش‌فرض', '#2A2D39'], ['primary', 'آبی', '#1F6FEB'], ['success', 'سبز', '#1F883D'], ['danger', 'قرمز', '#CF222E']].map(function(c){
                return '<div class="cpill' + (curStyle === c[0] ? ' active' : '') + '" data-st="' + c[0] + '"><span class="sw" style="background:' + c[2] + '"></span><span>' + c[1] + '</span></div>';
            }).join('')
            + '</div>';
    }

    function bindSwatches(container, initial, onChange) {
        var cur = initial || '';
        container.querySelectorAll('.cpill').forEach(function(el){
            el.onclick = function(){
                cur = el.getAttribute('data-st');
                container.querySelectorAll('.cpill').forEach(function(x){ x.classList.toggle('active', x === el); });
                if (onChange) onChange(cur);
            };
        });
        return function(){ return cur; };
    }

    function buildShopCatTree(parentId) {
        var nodes = [];
        DATA.shopCats.filter(function(c){ return Number(c.parent_id || 0) === Number(parentId); }).forEach(function(c){
            var subCats = buildShopCatTree(c.id);
            var prods = DATA.shopProds.filter(function(p){ return Number(p.category_id) === Number(c.id); }).map(function(p){
                return {
                    uid: 'sprod-' + p.id,
                    type: 'shop_product',
                    label: p.name,
                    style: p.style || '',
                    meta: Number(p.price).toLocaleString('en-US') + ' ت',
                    right: 'موجودی: ' + p.stock_display,
                    active: Number(p.is_active) === 1,
                    raw: p
                };
            });
            nodes.push({
                uid: 'scat-' + c.id,
                type: Number(parentId) > 0 ? 'subcat' : 'cat',
                table: 'shop_categories',
                kicker: Number(parentId) > 0 ? '📂 زیردسته فروشگاه' : '📁 دسته فروشگاه',
                label: c.name,
                sub: prods.length + ' محصول' + (subCats.length ? ' • ' + subCats.length + ' زیردسته' : ''),
                style: c.style || '',
                raw: c,
                vertical: true,
                children: subCats,
                products: prods
            });
        });
        return nodes;
    }

    function buildVpnCatTree(parentId) {
        var nodes = [];
        DATA.vpnCats.filter(function(c){ return Number(c.parent_id || 0) === Number(parentId); }).forEach(function(c){
            var subCats = buildVpnCatTree(c.id);
            var prods = DATA.vpnProds.filter(function(p){ return String(p.category || '').trim() === String(c.remark || '').trim(); }).map(function(p){
                var volTxt = Number(p.is_custom_volume) === 1
                    ? ('دلخواه ' + parseFloat(p.min_volume) + '-' + parseFloat(p.max_volume) + ' GB')
                    : (Number(p.Volume_constraint) <= 0 ? 'نامحدود' : (Number(p.Volume_constraint) < 1 ? Math.round(Number(p.Volume_constraint) * 1024) + ' MB' : parseFloat(p.Volume_constraint) + ' GB'));
                return {
                    uid: 'vprod-' + p.id,
                    type: 'vpn_product',
                    label: p.name_product,
                    style: p.style || '',
                    meta: Number(p.price_product).toLocaleString('en-US') + ' ت' + (Number(p.is_custom_volume) === 1 ? ' /GB' : ''),
                    right: volTxt + ' • ' + (Number(p.Service_time) === 0 ? 'نامحدود' : p.Service_time + ' روز'),
                    active: p.status_product !== 'disable',
                    raw: p
                };
            });
            nodes.push({
                uid: 'vcat-' + c.id,
                type: Number(parentId) > 0 ? 'subcat' : 'cat',
                table: 'category',
                kicker: Number(parentId) > 0 ? '📂 زیردسته VPN' : '📁 دسته VPN',
                label: c.remark,
                sub: prods.length + ' بسته' + (subCats.length ? ' • ' + subCats.length + ' زیردسته' : ''),
                style: c.style || '',
                raw: c,
                vertical: false,
                children: subCats,
                products: prods
            });
        });
        return nodes;
    }

    function msgNode(key) {
        var m = DATA.messages[key] || { key: key, title: key, text: '' };
        return {
            uid: 'msg-' + key, type: 'message', kicker: '💬 متن پیام',
            label: m.title, sub: String(m.text || '').replace(/\s+/g, ' ').trim() || '—',
            raw: m, vertical: true, children: [], products: []
        };
    }

    function buildBranch(b) {
        var children = [];
        var vertical = true;
        if (b.key === 'text_shop') {
            vertical = false;
            DATA.shopRows.forEach(function(r){
                r.forEach(function(sb){
                    var kids = sb.key === 'btn_shop' ? buildShopCatTree(0) : [];
                    children.push({
                        uid: 'btn-shop-' + sb.key, type: 'button', kicker: '🔘 دکمه فروشگاه',
                        label: sb.label, sub: 'سطر ' + (sb.row + 1), style: sb.style || '',
                        raw: sb, vertical: false, children: kids, products: []
                    });
                });
            });
        } else if (b.key === 'text_sell') {
            vertical = false;
            var msgCat = msgNode('users.sell.selectCategory');
            msgCat.vertical = false;
            msgCat.children = buildVpnCatTree(0);
            var uncat = DATA.vpnProds.filter(function(p){ return !p.category; }).map(function(p){
                return { uid: 'vprod-' + p.id, type: 'vpn_product', label: p.name_product, style: p.style || '', meta: Number(p.price_product).toLocaleString('en-US') + ' ت', right: p.Volume_constraint + ' GB', active: p.status_product !== 'disable', raw: p };
            });
            msgCat.products = uncat;

            var msgLoc = msgNode('textbot.selectLocation');
            msgLoc.sub = DATA.vpnPanels.map(function(pl){ return pl.name_panel; }).join(' • ') || 'پنل تعریف نشده';
            var msgPre = msgNode('textbot.preInvoice');
            msgPre.children = [msgNode('textbot.afterPay')];
            children = [msgLoc, msgCat, msgNode('users.sell.serviceSelect'), msgPre];
        } else if (b.key === 'accountwallet') {
            vertical = false;
            DATA.walletRows.forEach(function(r){
                r.forEach(function(wb){
                    var kids = [];
                    if (wb.key === 'addBalance') {
                        kids = DATA.payItems.map(function(pb){
                            return { uid: 'btn-pay-' + pb.key, type: 'button', kicker: '💳 درگاه پرداخت', label: pb.label, sub: pb.key, style: pb.style || '', raw: pb, vertical: true, children: [], products: [] };
                        });
                    }
                    children.push({ uid: 'btn-wallet-' + wb.key, type: 'button', kicker: '🏦 دکمه کیف پول', label: wb.label, sub: 'سطر ' + (wb.row + 1), style: wb.style || '', raw: wb, vertical: true, children: kids, products: [] });
                });
            });
        } else if (b.key === 'text_usertest') {
            children = [msgNode('users.usertest.unavailable')];
        } else if (b.key === 'text_help' || b.key === 'text_support') {
            children = [msgNode('textbot.rules')];
        }

        return {
            uid: 'btn-main-' + b.key, type: 'button',
            kicker: 'سطر ' + (b.row + 1) + (b.rowLen > 1 ? ' (کنار هم)' : ''),
            label: b.label, sub: b.key, style: b.style || '',
            raw: b, vertical: vertical, children: children, products: []
        };
    }

    function matchBranch(key) {
        if (activeBranch === 'all') return true;
        if (activeBranch === 'shop') return key === 'text_shop' || key === 'text_shop_orders';
        if (activeBranch === 'vpn') return ['text_sell','text_extend','text_usertest','text_Purchased_services','text_Tariff_list'].indexOf(key) >= 0;
        if (activeBranch === 'wallet') return key === 'accountwallet';
        return ['text_shop','text_shop_orders','text_sell','text_extend','text_usertest','text_Purchased_services','text_Tariff_list','accountwallet'].indexOf(key) < 0;
    }

    function buildTreeModel() {
        var topBranches = [];
        DATA.mainRows.forEach(function(r){
            r.forEach(function(b){
                if (matchBranch(b.key)) topBranches.push(buildBranch(b));
            });
        });
        return {
            uid: 'root', type: 'root', kicker: 'نقطه شروع ربات',
            label: 'start (/start)', sub: DATA.messages['textbot.start'].text.replace(/\s+/g, ' ').trim(),
            raw: DATA.messages['textbot.start'], vertical: false, children: topBranches, products: []
        };
    }

    function renderOrgNode(node) {
        NODE_MAP[node.uid] = node;
        var hasKids = (node.children && node.children.length > 0) || (node.products && node.products.length > 0);
        var wrap = document.createElement('div');
        wrap.className = 'org-branch' + (hasKids ? ' has-kids' : '') + (collapsedMap[node.uid] ? ' collapsed' : '');

        var card = document.createElement('div');
        card.id = 'card-' + node.uid;
        card.className = 'fc-node ' + (
            node.type === 'root' ? 'nd-root' :
            node.type === 'message' ? 'nd-msg' :
            node.type === 'cat' ? 'nd-cat' :
            node.type === 'subcat' ? 'nd-subcat' : ''
        ) + (node.style ? ' st-' + node.style : '') + (selectedUid === node.uid ? ' selected' : '');

        card.innerHTML = (node.kicker ? '<div class="fc-kicker">' + esc(node.kicker) + '</div>' : '')
            + '<div class="fc-title">' + esc(node.label) + '</div>'
            + (node.sub ? '<div class="fc-sub">' + esc(node.sub) + '</div>' : '');

        card.onclick = function(e){
            e.stopPropagation();
            selectNode(node.uid);
        };

        if (hasKids && node.uid !== 'root') {
            var tog = document.createElement('button');
            tog.type = 'button';
            tog.className = 'fc-tog';
            var cnt = (node.children ? node.children.length : 0) + (node.products ? node.products.length : 0);
            tog.textContent = (collapsedMap[node.uid] ? '▸ ' : '▾ ') + cnt;
            tog.onclick = function(e){
                e.stopPropagation();
                collapsedMap[node.uid] = !collapsedMap[node.uid];
                wrap.classList.toggle('collapsed', !!collapsedMap[node.uid]);
                tog.textContent = (collapsedMap[node.uid] ? '▸ ' : '▾ ') + cnt;
                requestAnimationFrame(drawConnections);
            };
            card.appendChild(tog);
        }

        wrap.appendChild(card);

        if (node.children && node.children.length > 0) {
            var kidsDiv = document.createElement('div');
            kidsDiv.className = 'org-kids' + (node.vertical ? ' vertical' : '');
            node.children.forEach(function(ch){
                kidsDiv.appendChild(renderOrgNode(ch));
            });
            wrap.appendChild(kidsDiv);
        }

        if (node.products && node.products.length > 0) {
            var stack = document.createElement('div');
            stack.id = 'stack-' + node.uid;
            stack.className = 'org-stack';
            node.products.forEach(function(p){
                NODE_MAP[p.uid] = p;
                var row = document.createElement('div');
                row.id = 'card-' + p.uid;
                row.className = 'stack-item' + (p.style ? ' st-' + p.style : '') + (!p.active ? ' off' : '') + (selectedUid === p.uid ? ' selected' : '');
                row.innerHTML = '<div class="stack-name"><span>📦 ' + esc(p.label) + '</span><span>' + (p.active ? '' : '⛔') + '</span></div>'
                    + '<div class="stack-meta"><span>' + esc(p.meta) + '</span><span>' + esc(p.right) + '</span></div>';
                row.onclick = function(e){
                    e.stopPropagation();
                    selectNode(p.uid);
                };
                stack.appendChild(row);
            });
            wrap.appendChild(stack);
        }

        return wrap;
    }

    function drawConnections() {
        var stage = document.getElementById('fcStage');
        var svg = document.getElementById('fcSvg');
        if (!stage || !svg) return;
        svg.innerHTML = '';
        var sRect = stage.getBoundingClientRect();
        svg.setAttribute('width', stage.offsetWidth);
        svg.setAttribute('height', stage.offsetHeight);

        function relPos(el) {
            var r = el.getBoundingClientRect();
            return {
                cx: (r.left - sRect.left + r.width / 2) / zoom,
                top: (r.top - sRect.top) / zoom,
                bottom: (r.bottom - sRect.top) / zoom
            };
        }

        function addCurve(p1, p2, accent) {
            var dy = Math.max(24, (p2.top - p1.bottom) * 0.55);
            var d = 'M ' + p1.cx + ' ' + p1.bottom + ' C ' + p1.cx + ' ' + (p1.bottom + dy) + ', ' + p2.cx + ' ' + (p2.top - dy) + ', ' + p2.cx + ' ' + p2.top;
            var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', d);
            path.setAttribute('fill', 'none');
            path.setAttribute('stroke', accent ? 'rgba(225,29,72,.55)' : 'rgba(148,163,184,.28)');
            path.setAttribute('stroke-width', accent ? '2.2' : '1.6');
            svg.appendChild(path);
        }

        document.querySelectorAll('.org-branch').forEach(function(br){
            if (br.classList.contains('collapsed')) return;
            var parentCard = br.querySelector(':scope > .fc-node');
            if (!parentCard) return;
            var p1 = relPos(parentCard);
            var isRoot = parentCard.classList.contains('nd-root');
            br.querySelectorAll(':scope > .org-kids > .org-branch > .fc-node').forEach(function(childCard){
                addCurve(p1, relPos(childCard), isRoot);
            });
            var stack = br.querySelector(':scope > .org-stack');
            if (stack) {
                addCurve(p1, relPos(stack), false);
            }
        });
    }

    function selectNode(uid) {
        selectedUid = uid;
        document.querySelectorAll('.fc-node.selected, .stack-item.selected').forEach(function(el){ el.classList.remove('selected'); });
        var el = document.getElementById('card-' + uid);
        if (el) el.classList.add('selected');
        if (NODE_MAP[uid]) openInspector(NODE_MAP[uid]);
    }

    function openAddSubcategory(table, parentId, parentLabel) {
        document.getElementById('insTitle').textContent = '➕ زیردسته جدید';
        document.getElementById('insSub').textContent = 'زیرمجموعه: ' + parentLabel;
        var body = document.getElementById('insBody');
        body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
            + '<div class="field"><label>نام زیردسته</label><input type="text" id="newSubName" class="input" placeholder="مثلاً بسته ویژه گیمینگ"></div>'
            + '<button type="button" class="btn btn-primary" id="saveNewSubBtn">💾 ساخت زیردسته</button>'
            + '</div>';
        document.getElementById('saveNewSubBtn').onclick = function(){
            var name = document.getElementById('newSubName').value.trim();
            if (!name) { showToast('نام زیردسته الزامی است', 'error'); return; }
            api({ action: 'add_subcategory', table: table, parent_id: parentId, name: name }, function(){ window.location.reload(); });
        };
    }

    function openInspector(node) {
        var titleEl = document.getElementById('insTitle');
        var subEl = document.getElementById('insSub');
        var body = document.getElementById('insBody');

        if (node.type === 'root' || node.type === 'message') {
            var m = node.raw;
            titleEl.textContent = node.type === 'root' ? '🤖 ویرایش پیام خوش‌آمد (/start)' : '💬 ویرایش متن پیام';
            subEl.textContent = m.key;
            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="field"><label>متن پیام در ربات</label><textarea id="insMsgVal" class="textarea" rows="10">' + esc(m.text) + '</textarea></div>'
                + '<button type="button" class="btn btn-primary" id="insSaveMsg">💾 ذخیره متن پیام</button>'
                + '</div>';
            document.getElementById('insSaveMsg').onclick = function(){
                var val = document.getElementById('insMsgVal').value;
                api({ action: 'save_bottext', key: m.key, value: val }, function(){
                    m.text = val; node.sub = val.replace(/\s+/g,' ').trim(); renderAll();
                });
            };
            return;
        }

        if (node.type === 'button') {
            var b = node.raw;
            titleEl.textContent = '🔘 ویرایش دکمه';
            subEl.textContent = b.section + ' • ' + b.key;
            var moveHtml = b.section !== 'payment'
                ? '<div class="field"><label>چیدمان و جایگاه</label><div class="mv-grid">'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="up">⬆️ سطر بالاتر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="down">⬇️ سطر پایین‌تر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="merge_prev">◀️ کنار دکمه قبل</button>'
                    + (b.rowLen > 1 ? '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="split_row">↩️ سطر جدا</button>' : '')
                    + '</div></div>'
                : '';

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:13px">'
                + '<div class="field"><label>متن دکمه</label><input type="text" id="insBtnLabel" class="input" value="' + esc(b.label) + '"></div>'
                + '<div class="field"><label>رنگ دکمه</label>' + colorSwatchesHtml(b.style || '') + '</div>'
                + moveHtml
                + '<button type="button" class="btn btn-primary" id="insSaveBtn">💾 ذخیره تغییرات</button>'
                + '</div>';

            var getStyle = bindSwatches(body, b.style || '');
            body.querySelectorAll('.mv-op').forEach(function(mb){
                mb.onclick = function(){
                    api({ action: 'save_button', section: b.section, key: b.key, label: document.getElementById('insBtnLabel').value.trim(), style: getStyle(), move: mb.getAttribute('data-mv') }, function(){ window.location.reload(); });
                };
            });
            document.getElementById('insSaveBtn').onclick = function(){
                var lbl = document.getElementById('insBtnLabel').value.trim();
                var st = getStyle();
                api({ action: 'save_button', section: b.section, key: b.key, label: lbl, style: st }, function(){
                    b.label = lbl; b.style = st; node.label = lbl; node.style = st; renderAll();
                });
            };
            return;
        }

        if (node.type === 'cat' || node.type === 'subcat') {
            var c = node.raw;
            var isVpn = node.table === 'category';
            var list = isVpn ? DATA.vpnCats : DATA.shopCats;
            titleEl.textContent = isVpn ? '📁 ویرایش دسته / زیردسته VPN' : '🛒 ویرایش دسته فروشگاه';
            subEl.textContent = 'شناسه #' + c.id;
            var parentOpts = '<option value="0">— دسته اصلی —</option>' + list.filter(function(x){ return Number(x.id) !== Number(c.id); }).map(function(x){
                return '<option value="' + x.id + '"' + (Number(c.parent_id || 0) === Number(x.id) ? ' selected' : '') + '>' + esc(isVpn ? x.remark : x.name) + '</option>';
            }).join('');

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="field"><label>نام دسته</label><input type="text" id="insCatName" class="input" value="' + esc(isVpn ? c.remark : c.name) + '"></div>'
                + '<div class="field"><label>دسته والد</label><select id="insCatParent" class="select">' + parentOpts + '</select></div>'
                + '<div class="field"><label>ترتیب نمایش</label><input type="number" id="insCatSort" class="input" value="' + esc(isVpn ? (c.display_order || 0) : (c.sort_order || 0)) + '"></div>'
                + '<div class="field"><label>رنگ دکمه در تلگرام</label>' + colorSwatchesHtml(c.style || '') + '</div>'
                + (isVpn ? '' : '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="insCatActive"' + (Number(c.is_active) === 1 ? ' checked' : '') + '><span>دسته فعال باشد</span></label>')
                + '<button type="button" class="btn btn-primary" id="insSaveCat">💾 ذخیره دسته</button>'
                + '<button type="button" class="btn btn-ghost" id="insAddSub">➕ ساخت زیردسته جدید داخل همین دسته</button>'
                + '</div>';

            var getStyle = bindSwatches(body, c.style || '');
            document.getElementById('insSaveCat').onclick = function(){
                api({
                    action: 'save_category', table: node.table, id: c.id,
                    name: document.getElementById('insCatName').value.trim(),
                    parent_id: Number(document.getElementById('insCatParent').value || 0),
                    sort_order: Number(document.getElementById('insCatSort').value || 0),
                    is_active: isVpn ? 1 : (document.getElementById('insCatActive').checked ? 1 : 0),
                    style: getStyle()
                }, function(){ window.location.reload(); });
            };
            document.getElementById('insAddSub').onclick = function(){ openAddSubcategory(node.table, c.id, isVpn ? c.remark : c.name); };
            return;
        }

        if (node.type === 'vpn_product') {
            var p = node.raw;
            titleEl.textContent = '📦 ویرایش کامل بسته VPN';
            subEl.textContent = 'شناسه #' + p.id + ' • ' + p.name_product;
            var isCustom = Number(p.is_custom_volume || 0) === 1;
            var locOpts = '<option value="/all"' + (p.Location === '/all' ? ' selected' : '') + '>همه پنل‌ها (/all)</option>'
                + DATA.vpnPanels.map(function(pl){ return '<option value="' + esc(pl.name_panel) + '"' + (p.Location === pl.name_panel ? ' selected' : '') + '>' + esc(pl.name_panel) + '</option>'; }).join('');
            var catOpts = '<option value="">بدون دسته</option>' + DATA.vpnCats.map(function(vc){
                return '<option value="' + esc(vc.remark) + '"' + (String(p.category || '') === String(vc.remark) ? ' selected' : '') + '>' + esc(vc.remark) + '</option>';
            }).join('');

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:11px">'
                + '<div class="field"><label>نام بسته / محصول</label><input type="text" id="vp_name" class="input" value="' + esc(p.name_product) + '"></div>'
                + '<div class="ins-grid2">'
                + '  <div class="field"><label>قیمت (تومان' + (isCustom ? ' / GB' : '') + ')</label><input type="number" id="vp_price" class="input" value="' + esc(p.price_product) + '"></div>'
                + '  <div class="field"><label>مدت اعتبار (روز)</label><input type="number" id="vp_time" class="input" value="' + esc(p.Service_time) + '"></div>'
                + '</div>'
                + '<label style="display:flex;gap:8px;align-items:center;font-size:.82rem"><input type="checkbox" id="vp_custom"' + (isCustom ? ' checked' : '') + '><span>حجم دلخواه (قیمت به ازای هر گیگ)</span></label>'
                + '<div id="vp_fixed_wrap" style="' + (isCustom ? 'display:none' : '') + '"><div class="field"><label>حجم ثابت (GB — مثلاً 0.125)</label><input type="number" step="any" id="vp_vol" class="input" value="' + esc(p.Volume_constraint) + '"></div></div>'
                + '<div id="vp_range_wrap" class="ins-grid2" style="' + (isCustom ? '' : 'display:none') + '">'
                + '  <div class="field"><label>حداقل (GB)</label><input type="number" step="any" id="vp_min" class="input" value="' + esc(p.min_volume || 0) + '"></div>'
                + '  <div class="field"><label>حداکثر (GB)</label><input type="number" step="any" id="vp_max" class="input" value="' + esc(p.max_volume || 0) + '"></div>'
                + '</div>'
                + '<div class="ins-grid2">'
                + '  <div class="field"><label>پنل / لوکیشن</label><select id="vp_loc" class="select">' + locOpts + '</select></div>'
                + '  <div class="field"><label>دسته‌بندی</label><select id="vp_cat" class="select">' + catOpts + '</select></div>'
                + '</div>'
                + '<div class="ins-grid2">'
                + '  <div class="field"><label>نوع کاربر</label><select id="vp_agent" class="select"><option value="f"' + (p.agent==='f'?' selected':'') + '>عادی (f)</option><option value="n"' + (p.agent==='n'?' selected':'') + '>نماینده (n)</option><option value="n2"' + (p.agent==='n2'?' selected':'') + '>نماینده پیشرفته (n2)</option></select></div>'
                + '  <div class="field"><label>وضعیت</label><select id="vp_status" class="select"><option value="active"' + (p.status_product!=='disable'?' selected':'') + '>فعال</option><option value="disable"' + (p.status_product==='disable'?' selected':'') + '>ناموجود / غیرفعال</option></select></div>'
                + '</div>'
                + '<div class="ins-grid2">'
                + '  <div class="field"><label>محدودیت کاربر/IP</label><input type="number" id="vp_ip" class="input" value="' + esc(p.limit_ip || 0) + '"></div>'
                + '  <div class="field"><label>یادداشت کوتاه</label><input type="text" id="vp_note" class="input" value="' + esc(p.note || '') + '"></div>'
                + '</div>'
                + '<div class="field"><label>رنگ دکمه محصول در تلگرام</label>' + colorSwatchesHtml(p.style || '') + '</div>'
                + '<button type="button" class="btn btn-primary" id="vp_save">💾 ذخیره تمام تغییرات محصول</button>'
                + '</div>';

            var cbCustom = document.getElementById('vp_custom');
            cbCustom.onchange = function(){
                document.getElementById('vp_fixed_wrap').style.display = cbCustom.checked ? 'none' : '';
                document.getElementById('vp_range_wrap').style.display = cbCustom.checked ? '' : 'none';
            };
            var getStyle = bindSwatches(body, p.style || '');
            document.getElementById('vp_save').onclick = function(){
                api({
                    action: 'save_vpn_product', id: p.id,
                    name_product: document.getElementById('vp_name').value.trim(),
                    price_product: Number(document.getElementById('vp_price').value || 0),
                    Service_time: Number(document.getElementById('vp_time').value || 0),
                    is_custom_volume: cbCustom.checked ? 1 : 0,
                    Volume_constraint: document.getElementById('vp_vol').value,
                    min_volume: document.getElementById('vp_min').value,
                    max_volume: document.getElementById('vp_max').value,
                    Location: document.getElementById('vp_loc').value,
                    category: document.getElementById('vp_cat').value,
                    agent: document.getElementById('vp_agent').value,
                    status_product: document.getElementById('vp_status').value,
                    limit_ip: Number(document.getElementById('vp_ip').value || 0),
                    note: document.getElementById('vp_note').value,
                    style: getStyle()
                }, function(){ window.location.reload(); });
            };
            return;
        }

        if (node.type === 'shop_product') {
            var sp = node.raw;
            titleEl.textContent = '🛒 ویرایش محصول فروشگاه';
            subEl.textContent = 'شناسه #' + sp.id + ' • ' + sp.product_type;
            var sCatOpts = DATA.shopCats.map(function(sc){
                return '<option value="' + sc.id + '"' + (Number(sp.category_id) === Number(sc.id) ? ' selected' : '') + '>' + esc(sc.name) + '</option>';
            }).join('');
            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:11px">'
                + '<div class="field"><label>نام محصول</label><input type="text" id="sp_name" class="input" value="' + esc(sp.name) + '"></div>'
                + '<div class="ins-grid2">'
                + '  <div class="field"><label>قیمت (تومان)</label><input type="number" id="sp_price" class="input" value="' + esc(sp.price) + '"></div>'
                + '  <div class="field"><label>دسته‌بندی</label><select id="sp_cat" class="select">' + sCatOpts + '</select></div>'
                + '</div>'
                + '<div class="field"><label>توضیحات</label><textarea id="sp_desc" class="textarea" rows="3">' + esc(sp.description || '') + '</textarea></div>'
                + '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="sp_active"' + (Number(sp.is_active) === 1 ? ' checked' : '') + '><span>محصول فعال باشد</span></label>'
                + '<div class="field"><label>رنگ دکمه در تلگرام</label>' + colorSwatchesHtml(sp.style || '') + '</div>'
                + '<button type="button" class="btn btn-primary" id="sp_save">💾 ذخیره تغییرات محصول</button>'
                + '</div>';
            var getStyle = bindSwatches(body, sp.style || '');
            document.getElementById('sp_save').onclick = function(){
                api({
                    action: 'save_shop_product', id: sp.id,
                    name: document.getElementById('sp_name').value.trim(),
                    price: Number(document.getElementById('sp_price').value || 0),
                    category_id: Number(document.getElementById('sp_cat').value || 1),
                    description: document.getElementById('sp_desc').value,
                    is_active: document.getElementById('sp_active').checked ? 1 : 0,
                    style: getStyle()
                }, function(){ window.location.reload(); });
            };
        }
    }

    function renderAll() {
        NODE_MAP = {};
        var host = document.getElementById('fcRootHost');
        host.innerHTML = '';
        host.appendChild(renderOrgNode(buildTreeModel()));
        document.getElementById('fcStage').style.transform = 'scale(' + zoom + ')';
        document.getElementById('zoomLbl').textContent = Math.round(zoom * 100) + '%';
        requestAnimationFrame(drawConnections);
        if (selectedUid && NODE_MAP[selectedUid]) openInspector(NODE_MAP[selectedUid]);
    }

    window.setBranch = function(br, btn) {
        activeBranch = br;
        document.querySelectorAll('.fc-pill').forEach(function(p){ p.classList.toggle('active', p === btn); });
        renderAll();
        setTimeout(centerView, 40);
    };
    window.expandAll = function(open) {
        Object.keys(NODE_MAP).forEach(function(k){ if (k !== 'root') collapsedMap[k] = !open; });
        renderAll();
    };
    window.setZoom = function(delta) {
        zoom = Math.min(1.3, Math.max(0.5, Math.round((zoom + delta) * 100) / 100));
        document.getElementById('fcStage').style.transform = 'scale(' + zoom + ')';
        document.getElementById('zoomLbl').textContent = Math.round(zoom * 100) + '%';
        requestAnimationFrame(drawConnections);
    };
    window.centerView = function() {
        var rootEl = document.querySelector('.nd-root');
        if (rootEl) rootEl.scrollIntoView({ inline: 'center', block: 'nearest' });
    };

    // Mouse drag-to-pan
    var vp = document.getElementById('fcViewport');
    var dragging = false, sx = 0, sy = 0, sl = 0, stTop = 0;
    vp.addEventListener('mousedown', function(e){
        if (e.target.closest('.fc-node,.stack-item,.fc-tog')) return;
        dragging = true; vp.classList.add('grabbing');
        sx = e.pageX; sy = e.pageY; sl = vp.scrollLeft; stTop = vp.scrollTop;
    });
    window.addEventListener('mouseup', function(){ dragging = false; vp.classList.remove('grabbing'); });
    window.addEventListener('mousemove', function(e){
        if (!dragging) return;
        vp.scrollLeft = sl - (e.pageX - sx);
        vp.scrollTop = stTop - (e.pageY - sy);
    });
    window.addEventListener('resize', function(){ requestAnimationFrame(drawConnections); });

    renderAll();
    setTimeout(centerView, 60);
})();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
