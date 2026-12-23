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

$syncLayoutStyle = static function (string $sec, string $key, string $style): void {
    if (!in_array($sec, ['main', 'shop', 'wallet'], true)) {
        return;
    }
    $def = $sec === 'main'
        ? menuDefaultMainKeyboard()
        : ($sec === 'shop' ? menuDefaultShopKeyboard() : menuDefaultWalletKeyboard());
    $rows = menuLayoutLoad($sec, $def);
    $changed = false;
    foreach ($rows as &$row) {
        if (!is_array($row)) {
            continue;
        }
        foreach ($row as &$btn) {
            if (($btn['text'] ?? '') === $key) {
                if ($style === '') {
                    unset($btn['style']);
                } else {
                    $btn['style'] = $style;
                }
                $changed = true;
            }
        }
    }
    unset($row, $btn);
    if ($changed) {
        menuLayoutSave($sec, $rows);
    }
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

    if ($action === 'quick_style') {
        $sec = (string) ($payload['section'] ?? '');
        $key = trim((string) ($payload['key'] ?? ''));
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));
        $allowedSecs = ['main', 'shop', 'wallet', 'payment', 'vpn_cat', 'vpn_prod', 'shop_cat', 'shop_prod'];
        if (!in_array($sec, $allowedSecs, true) || $key === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Invalid style section or key']);
            exit;
        }
        $styles = menuStylesLoad();
        if (!isset($styles[$sec]) || !is_array($styles[$sec])) {
            $styles[$sec] = [];
        }
        $prev = is_array($styles[$sec][$key] ?? null) ? $styles[$sec][$key] : [];
        $prev['style'] = $style;
        $styles[$sec][$key] = $prev;
        menuStylesSave($styles);
        $syncLayoutStyle($sec, $key, $style);
        echo json_encode(['ok' => true, 'style' => $style]);
        exit;
    }

    if ($action === 'toggle_visibility') {
        $nodeType = (string) ($payload['nodeType'] ?? '');
        $sec = (string) ($payload['section'] ?? '');
        $key = trim((string) ($payload['key'] ?? ''));
        $id = (int) ($payload['id'] ?? 0);
        $visible = !empty($payload['visible']);

        if ($nodeType === 'button') {
            if (!in_array($sec, ['main', 'shop', 'wallet', 'payment'], true) || $key === '') {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Invalid button target']);
                exit;
            }
            $styles = menuStylesLoad();
            if (!isset($styles[$sec]) || !is_array($styles[$sec])) {
                $styles[$sec] = [];
            }
            $prev = is_array($styles[$sec][$key] ?? null) ? $styles[$sec][$key] : [];
            if ($visible) {
                unset($prev['hidden']);
            } else {
                $prev['hidden'] = true;
            }
            $styles[$sec][$key] = $prev;
            menuStylesSave($styles);
            echo json_encode(['ok' => true, 'visible' => $visible]);
            exit;
        }

        if ($nodeType === 'vpn_cat' && $id > 0) {
            $styles = menuStylesLoad();
            if (!isset($styles['vpn_cat']) || !is_array($styles['vpn_cat'])) {
                $styles['vpn_cat'] = [];
            }
            $prev = is_array($styles['vpn_cat'][(string) $id] ?? null) ? $styles['vpn_cat'][(string) $id] : [];
            if ($visible) {
                unset($prev['hidden']);
            } else {
                $prev['hidden'] = true;
            }
            $styles['vpn_cat'][(string) $id] = $prev;
            menuStylesSave($styles);
            echo json_encode(['ok' => true, 'visible' => $visible]);
            exit;
        }

        if ($nodeType === 'shop_cat' && $id > 0) {
            $pdo->prepare("UPDATE shop_categories SET is_active = ? WHERE id = ?")->execute([$visible ? 1 : 0, $id]);
            echo json_encode(['ok' => true, 'visible' => $visible]);
            exit;
        }

        if ($nodeType === 'vpn_product' && $id > 0) {
            $status = $visible ? 'active' : 'disable';
            $pdo->prepare("UPDATE product SET status_product = ? WHERE id = ?")->execute([$status, $id]);
            $styles = menuStylesLoad();
            if (!isset($styles['vpn_prod']) || !is_array($styles['vpn_prod'])) {
                $styles['vpn_prod'] = [];
            }
            $prev = is_array($styles['vpn_prod'][(string) $id] ?? null) ? $styles['vpn_prod'][(string) $id] : [];
            if ($visible) {
                unset($prev['hidden']);
            } else {
                $prev['hidden'] = true;
            }
            $styles['vpn_prod'][(string) $id] = $prev;
            menuStylesSave($styles);
            echo json_encode(['ok' => true, 'visible' => $visible]);
            exit;
        }

        if ($nodeType === 'shop_product' && $id > 0) {
            $pdo->prepare("UPDATE shop_products SET is_active = ? WHERE id = ?")->execute([$visible ? 1 : 0, $id]);
            echo json_encode(['ok' => true, 'visible' => $visible]);
            exit;
        }

        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Invalid visibility target']);
        exit;
    }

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
        $prev = is_array($styles[$sec][$key] ?? null) ? $styles[$sec][$key] : [];
        $prev['label'] = $label;
        $prev['style'] = $style;
        $styles[$sec][$key] = $prev;
        menuStylesSave($styles);

        if (in_array($sec, ['main', 'shop', 'wallet'], true)) {
            $def = $sec === 'main' ? menuDefaultMainKeyboard() : ($sec === 'shop' ? menuDefaultShopKeyboard() : menuDefaultWalletKeyboard());
            $rows = menuLayoutLoad($sec, $def);
            $foundR = -1;
            $foundC = -1;
            foreach ($rows as $ri => &$row) {
                if (!is_array($row)) {
                    continue;
                }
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
        $style = menuStyleNormalize((string) ($payload['style'] ?? ''));
        if ($id <= 0 || $name === '' || !in_array($table, ['category', 'shop_categories'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'پارامترهای دسته‌بندی نامعتبر است']);
            exit;
        }
        if ($parentId === $id) {
            $parentId = 0;
        }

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
        if (!isset($styles[$styleSec]) || !is_array($styles[$styleSec])) {
            $styles[$styleSec] = [];
        }
        $prev = is_array($styles[$styleSec][(string) $id] ?? null) ? $styles[$styleSec][(string) $id] : [];
        $prev['style'] = $style;
        $styles[$styleSec][(string) $id] = $prev;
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
        if (!isset($styles['vpn_prod']) || !is_array($styles['vpn_prod'])) {
            $styles['vpn_prod'] = [];
        }
        $prev = is_array($styles['vpn_prod'][(string) $id] ?? null) ? $styles['vpn_prod'][(string) $id] : [];
        $prev['style'] = $style;
        if ($status === 'active') {
            unset($prev['hidden']);
        }
        $styles['vpn_prod'][(string) $id] = $prev;
        menuStylesSave($styles);

        echo json_encode(['ok' => true, 'volStr' => $volStr, 'minVol' => $minVol, 'maxVol' => $maxVol]);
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
        if (!isset($styles['shop_prod']) || !is_array($styles['shop_prod'])) {
            $styles['shop_prod'] = [];
        }
        $prev = is_array($styles['shop_prod'][(string) $id] ?? null) ? $styles['shop_prod'][(string) $id] : [];
        $prev['style'] = $style;
        $styles['shop_prod'][(string) $id] = $prev;
        menuStylesSave($styles);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'add_product') {
        $kind = (string) ($payload['kind'] ?? '');
        $name = trim((string) ($payload['name'] ?? ''));
        $price = max(0, (int) ($payload['price'] ?? 0));
        if ($name === '' || !in_array($kind, ['vpn_product', 'shop_product'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'نام محصول الزامی است']);
            exit;
        }
        if ($kind === 'vpn_product') {
            $loc = trim((string) ($payload['Location'] ?? ''));
            if ($loc === '') {
                $loc = (string) ($pdo->query("SELECT name_panel FROM marzban_panel WHERE status = 'active' ORDER BY display_order, id LIMIT 1")->fetchColumn() ?: '/all');
            }
            $cat = trim((string) ($payload['category'] ?? ''));
            $vol = $parseDecimalVol($payload['Volume_constraint'] ?? '30');
            $days = max(0, (int) ($payload['Service_time'] ?? 30));
            $code = 'fp_' . bin2hex(random_bytes(4));
            $pdo->prepare("INSERT INTO product (code_product, name_product, price_product, Volume_constraint, Location, Service_time, agent, category, status_product, display_order, limit_ip, is_custom_volume, min_volume, max_volume) VALUES (?, ?, ?, ?, ?, ?, 'f', ?, 'active', 0, 0, 0, 0, 0)")
                ->execute([$code, $name, $price, $vol, $loc, $days, $cat !== '' ? $cat : null]);
            $nid = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE product SET display_order = ? WHERE id = ?")->execute([$nid, $nid]);
            echo json_encode([
                'ok' => true,
                'item' => [
                    'id' => $nid, 'name_product' => $name, 'price_product' => $price,
                    'Volume_constraint' => $vol, 'Service_time' => $days, 'Location' => $loc,
                    'agent' => 'f', 'note' => '', 'category' => $cat, 'limit_ip' => 0,
                    'status_product' => 'active', 'is_custom_volume' => 0, 'min_volume' => 0, 'max_volume' => 0,
                    'style' => '', 'hidden' => false,
                ],
            ]);
            exit;
        }
        $catId = max(1, (int) ($payload['category_id'] ?? 1));
        $pdo->prepare("INSERT INTO shop_products (category_id, name, description, product_type, price, is_active) VALUES (?, ?, '', 'stock', ?, 1)")
            ->execute([$catId, $name, $price]);
        $nid = (int) $pdo->lastInsertId();
        echo json_encode([
            'ok' => true,
            'item' => [
                'id' => $nid, 'category_id' => $catId, 'name' => $name, 'description' => '',
                'product_type' => 'stock', 'price' => $price, 'is_active' => 1, 'style' => '', 'hidden' => false,
            ],
        ]);
        exit;
    }

    if ($action === 'delete_node') {
        $kind = (string) ($payload['kind'] ?? '');
        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0 || !in_array($kind, ['vpn_cat', 'shop_cat', 'vpn_product', 'shop_product'], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'شناسه نامعتبر است']);
            exit;
        }
        $styles = menuStylesLoad();
        if ($kind === 'vpn_cat') {
            $remStmt = $pdo->prepare("SELECT remark FROM category WHERE id = ? LIMIT 1");
            $remStmt->execute([$id]);
            $oldRemark = (string) ($remStmt->fetchColumn() ?: '');
            $pdo->prepare("UPDATE category SET parent_id = 0 WHERE parent_id = ?")->execute([$id]);
            if ($oldRemark !== '') {
                $pdo->prepare("UPDATE product SET category = NULL WHERE category = ?")->execute([$oldRemark]);
            }
            $pdo->prepare("DELETE FROM category WHERE id = ? LIMIT 1")->execute([$id]);
            unset($styles['vpn_cat'][(string) $id]);
        } elseif ($kind === 'shop_cat') {
            $pdo->prepare("UPDATE shop_categories SET parent_id = 0 WHERE parent_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM shop_categories WHERE id = ? LIMIT 1")->execute([$id]);
            unset($styles['shop_cat'][(string) $id]);
        } elseif ($kind === 'vpn_product') {
            $pdo->prepare("DELETE FROM product WHERE id = ? LIMIT 1")->execute([$id]);
            unset($styles['vpn_prod'][(string) $id]);
        } elseif ($kind === 'shop_product') {
            $pdo->prepare("DELETE FROM shop_stock_items WHERE product_id = ? AND is_sold = 0")->execute([$id]);
            $pdo->prepare("DELETE FROM shop_products WHERE id = ? LIMIT 1")->execute([$id]);
            unset($styles['shop_prod'][(string) $id]);
        }
        menuStylesSave($styles);
        echo json_encode(['ok' => true, 'deleted_id' => $id, 'kind' => $kind]);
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
        if (!is_array($row)) {
            continue;
        }
        $rOut = [];
        foreach ($row as $ci => $btn) {
            $k = (string) ($btn['text'] ?? '');
            if (!isset($catalog[$k])) {
                continue;
            }
            $savedLabel = $allStyles[$sec][$k]['label'] ?? '';
            $style = array_key_exists('style', $btn)
                ? menuStyleNormalize((string) $btn['style'])
                : menuStyleNormalize((string) ($allStyles[$sec][$k]['style'] ?? ''));
            $rOut[] = [
                'section' => $sec,
                'key' => $k,
                'label' => $savedLabel !== '' ? $savedLabel : $catalog[$k],
                'style' => $style,
                'hidden' => menuBtnIsHidden($sec, $k),
                'row' => $ri,
                'col' => $ci,
                'rowLen' => count($row),
            ];
        }
        if ($rOut) {
            $out[] = $rOut;
        }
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
    $payItems[] = [
        'section' => 'payment',
        'key' => $pk,
        'label' => $cfg['text'],
        'style' => $cfg['style'],
        'hidden' => menuBtnIsHidden('payment', $pk),
    ];
}

$vpnPanels = db_fetchAll($pdo, "SELECT name_panel, type, status FROM marzban_panel WHERE status = 'active' ORDER BY display_order, id");
$vpnCats = db_fetchAll($pdo, "SELECT id, remark, parent_id, display_order FROM category ORDER BY display_order, id");
foreach ($vpnCats as &$vc) {
    $vc['style'] = menuStyleNormalize((string) ($allStyles['vpn_cat'][(string) $vc['id']]['style'] ?? ''));
    $vc['hidden'] = menuBtnIsHidden('vpn_cat', (string) $vc['id']);
}
unset($vc);

$vpnProds = db_fetchAll($pdo, "SELECT p.id, p.name_product, p.price_product, p.Volume_constraint, p.Service_time, p.Location, p.agent, p.note, p.category, p.limit_ip, p.status_product, p.is_custom_volume, p.min_volume, p.max_volume FROM product p WHERE p.Location = '/all' OR EXISTS (SELECT 1 FROM marzban_panel mp WHERE mp.name_panel = p.Location AND mp.status = 'active') ORDER BY p.display_order, p.id");
foreach ($vpnProds as &$vp) {
    $vp['style'] = menuStyleNormalize((string) ($allStyles['vpn_prod'][(string) $vp['id']]['style'] ?? ''));
    $vp['hidden'] = ($vp['status_product'] === 'disable') || menuBtnIsHidden('vpn_prod', (string) $vp['id']);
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

if (isset($_GET['ajax']) && $_GET['ajax'] === 'tree_data') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($treeData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$pageTitle = panelShopT('nav_flow');
$pageLede = $panelLang === 'fa'
    ? 'طراحی، شخصی‌سازی رنگ و کنترل نمایش/عدم‌نمایش تمام منوها، دسته‌ها و بسته‌ها به صورت آنی و بدون رفرش صفحه'
    : 'Design, recolor in real-time, and toggle visibility across every menu, category, subcategory, and package.';
$activeNav = 'flow';
include __DIR__ . '/inc/layout_head.php';
?>

<style>
/* Studio Toolbar */
.fc-bar{
  display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
  margin-bottom:16px;padding:10px 14px;border-radius:16px;
  background:linear-gradient(180deg,rgba(19,22,31,.92),rgba(13,15,22,.92));
  border:1px solid rgba(255,255,255,.08);backdrop-filter:blur(14px);
  box-shadow:0 8px 30px rgba(0,0,0,.38);
}
.fc-filters{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.fc-pill{
  padding:7px 13px;border-radius:10px;border:1px solid rgba(255,255,255,.08);
  background:rgba(255,255,255,.03);color:#94A3B8;font-size:.77rem;font-weight:600;
  transition:all .18s cubic-bezier(.22,1,.36,1);display:inline-flex;align-items:center;gap:6px;
}
.fc-pill:hover{border-color:rgba(255,255,255,.2);color:#F1F5F9;background:rgba(255,255,255,.06)}
.fc-pill.active{
  background:linear-gradient(135deg,#E11D48,#9F1239);color:#fff;border-color:rgba(255,255,255,.18);
  box-shadow:0 4px 18px rgba(225,29,72,.35);
}
.fc-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.fc-search-wrap{position:relative;min-width:210px}
.fc-search-wrap svg{position:absolute;right:11px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:#64748B;pointer-events:none}
.fc-search{
  width:100%;padding:7px 34px 7px 12px;border-radius:10px;border:1px solid rgba(255,255,255,.09);
  background:#090B11;color:#E2E8F0;font-size:.78rem;transition:border-color .16s,box-shadow .16s;
}
.fc-search:focus{outline:none;border-color:#E11D48;box-shadow:0 0 0 3px rgba(225,29,72,.18)}

/* Main Workspace Grid */
.fc-shell{display:grid;grid-template-columns:1fr 405px;gap:16px;align-items:start}
@media(max-width:1240px){.fc-shell{grid-template-columns:1fr}}

/* Obsidian Dot-Grid Viewport */
.fc-canvas-wrap{position:relative;border-radius:20px;overflow:hidden;border:1px solid rgba(255,255,255,.09);box-shadow:0 18px 50px rgba(0,0,0,.55)}
.fc-viewport{
  position:relative;overflow:auto;height:77vh;min-height:600px;
  background-color:#07090F;
  background-image:
    radial-gradient(ellipse 68% 36% at 50% 0%, rgba(225,29,72,.13), transparent 72%),
    radial-gradient(ellipse 40% 25% at 85% 90%, rgba(99,102,241,.09), transparent 70%),
    radial-gradient(rgba(148,163,184,.085) 1px, transparent 0);
  background-size:100% 100%, 100% 100%, 24px 24px;
  padding:32px 44px 78px;cursor:grab;user-select:none;
}
.fc-viewport.grabbing{cursor:grabbing}
.fc-stage{position:relative;display:inline-flex;flex-direction:column;align-items:center;min-width:100%;transform-origin:top center;transition:transform .16s cubic-bezier(.22,1,.36,1)}
.fc-svg{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;z-index:1;overflow:visible}

/* Floating Canvas HUD */
.fc-hud{
  position:absolute;bottom:14px;left:14px;z-index:15;
  display:flex;align-items:center;gap:4px;padding:5px 7px;border-radius:12px;
  background:rgba(12,15,24,.88);border:1px solid rgba(255,255,255,.11);
  backdrop-filter:blur(12px);box-shadow:0 8px 26px rgba(0,0,0,.55);
}
.fc-hud-btn{
  height:30px;padding:0 9px;border-radius:8px;border:1px solid transparent;
  background:transparent;color:#CBD5E1;font-size:.75rem;font-weight:600;
  display:inline-flex;align-items:center;gap:4px;transition:all .15s;
}
.fc-hud-btn:hover{background:rgba(255,255,255,.08);color:#fff;border-color:rgba(255,255,255,.12)}
.fc-hud-sep{width:1px;height:18px;background:rgba(255,255,255,.1);margin:0 2px}
.fc-legend{
  position:absolute;top:12px;left:14px;z-index:14;display:flex;gap:10px;align-items:center;
  padding:5px 11px;border-radius:99px;background:rgba(10,12,19,.82);
  border:1px solid rgba(255,255,255,.07);backdrop-filter:blur(10px);font-size:.69rem;color:#94A3B8;
}
.fc-legend i{display:inline-block;width:7px;height:7px;border-radius:50%;margin-left:4px;vertical-align:middle}

/* Top-down Tree Layout */
.org-branch{position:relative;display:flex;flex-direction:column;align-items:center;z-index:2}
.org-kids{display:flex;flex-direction:row;align-items:flex-start;justify-content:center;gap:24px;margin-top:48px}
.org-kids.vertical{flex-direction:column;align-items:center;gap:28px;margin-top:34px}
.org-branch.collapsed > .org-kids,
.org-branch.collapsed > .org-stack{display:none}

/* Color Psychology Nodes */
.fc-node{
  --node-accent:#6366F1;
  --node-bg:linear-gradient(180deg, rgba(21,25,38,.95) 0%, rgba(12,15,23,.97) 100%);
  position:relative;min-width:184px;max-width:262px;padding:12px 14px 13px;border-radius:14px;
  border:1px solid rgba(255,255,255,.11);background:var(--node-bg);
  backdrop-filter:blur(12px);color:#F1F5F9;cursor:pointer;text-align:center;
  box-shadow:0 12px 28px rgba(0,0,0,.52), inset 0 1px 0 rgba(255,255,255,.06);
  transition:transform .16s cubic-bezier(.22,1,.36,1), border-color .16s, box-shadow .18s, opacity .18s, filter .18s;
  overflow:visible;
}
.fc-node::before{
  content:"";position:absolute;top:0;left:16px;right:16px;height:3px;border-radius:0 0 4px 4px;
  background:var(--node-accent);box-shadow:0 0 12px var(--node-accent);opacity:.9;
}
.fc-node:hover{transform:translateY(-2px);border-color:rgba(255,255,255,.26);box-shadow:0 16px 34px rgba(0,0,0,.68)}
.fc-node.selected{
  border-color:#FB375F !important;
  box-shadow:0 0 0 2px rgba(244,63,94,.42), 0 0 32px rgba(244,63,94,.32) !important;
}
.fc-node.search-hit,.stack-item.search-hit{
  box-shadow:0 0 0 2px #F59E0B, 0 0 24px rgba(245,158,11,.45) !important;
}

/* Semantic Type Psychology */
.nd-root{
  --node-accent:#FB7185;
  background:linear-gradient(135deg,#F43F5E 0%,#9F1239 100%) !important;
  border-color:rgba(255,255,255,.28) !important;color:#fff;padding:15px 30px;min-width:240px;border-radius:18px;
  box-shadow:0 0 42px rgba(244,63,94,.42), 0 14px 32px rgba(0,0,0,.62);
}
.nd-root::before{display:none}
.nd-root .fc-title{font-size:1.02rem;font-weight:800;letter-spacing:.01em}
.nd-msg{--node-accent:#F59E0B;--node-bg:linear-gradient(180deg, rgba(245,158,11,.13), rgba(19,16,12,.96));border-color:rgba(245,158,11,.32)}
.nd-cat{--node-accent:#8B5CF6;--node-bg:linear-gradient(180deg, rgba(139,92,246,.15), rgba(16,15,27,.96));border-color:rgba(139,92,246,.35)}
.nd-subcat{--node-accent:#0EA5E9;--node-bg:linear-gradient(180deg, rgba(14,165,233,.14), rgba(12,19,29,.96));border-color:rgba(14,165,233,.34)}

/* Telegram Button Color Overrides (Instant Visual Feedback) */
.fc-node.st-primary,.stack-item.st-primary{
  --node-accent:#3B82F6;
  background:linear-gradient(180deg, rgba(37,99,235,.32), rgba(13,22,43,.97)) !important;
  border-color:#3B82F6 !important;color:#EFF6FF;
}
.fc-node.st-success,.stack-item.st-success{
  --node-accent:#22C55E;
  background:linear-gradient(180deg, rgba(22,163,74,.31), rgba(11,26,18,.97)) !important;
  border-color:#22C55E !important;color:#ECFDF5;
}
.fc-node.st-danger,.stack-item.st-danger{
  --node-accent:#EF4444;
  background:linear-gradient(180deg, rgba(220,38,38,.31), rgba(33,12,16,.97)) !important;
  border-color:#EF4444 !important;color:#FEF2F2;
}

/* Hidden State */
.fc-node.is-hidden,.stack-item.is-hidden{
  opacity:.46 !important;border-style:dashed !important;border-color:rgba(148,163,184,.32) !important;
  filter:saturate(.38);
}

/* Top bar of node: kicker + quick visibility eye button */
.fc-node-top{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:5px;min-height:18px}
.fc-kicker{font-size:.66rem;color:#94A3B8;font-weight:600;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fc-color-dot{width:7px;height:7px;border-radius:50%;display:inline-block;flex-shrink:0}
.dot-default{background:#475569}.dot-primary{background:#3B82F6;box-shadow:0 0 8px #3B82F6}.dot-success{background:#22C55E;box-shadow:0 0 8px #22C55E}.dot-danger{background:#EF4444;box-shadow:0 0 8px #EF4444}

.fc-eye-btn{
  width:24px;height:22px;border-radius:7px;border:1px solid rgba(255,255,255,.1);
  background:rgba(255,255,255,.04);color:#94A3B8;display:inline-flex;align-items:center;justify-content:center;
  cursor:pointer;flex-shrink:0;transition:all .14s;padding:0;
}
.fc-eye-btn:hover{background:rgba(255,255,255,.12);color:#fff;border-color:rgba(255,255,255,.24)}
.fc-eye-btn.is-off{background:rgba(239,68,68,.15);border-color:rgba(239,68,68,.4);color:#FCA5A5}
.fc-eye-btn svg{width:13px;height:13px;pointer-events:none}

.fc-title{font-size:.86rem;font-weight:700;line-height:1.45;word-break:break-word}
.fc-sub{font-size:.71rem;color:#94A3B8;margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fc-node.st-primary .fc-sub,.fc-node.st-success .fc-sub,.fc-node.st-danger .fc-sub{color:rgba(255,255,255,.76)}
.fc-hidden-tag{
  display:inline-flex;align-items:center;gap:3px;margin-top:5px;padding:1px 7px;border-radius:99px;
  font-size:.63rem;font-weight:700;background:rgba(239,68,68,.18);color:#FCA5A5;border:1px solid rgba(239,68,68,.35);
}

.fc-tog{
  position:absolute;bottom:-12px;left:50%;transform:translateX(-50%);z-index:4;
  padding:1px 9px;border-radius:99px;border:1px solid rgba(255,255,255,.16);
  background:#121520;color:#CBD5E1;font-size:.66rem;font-weight:700;
  box-shadow:0 4px 10px rgba(0,0,0,.45);transition:all .15s;
}
.fc-tog:hover{border-color:#E11D48;color:#fff;background:#E11D48}

/* Stacked Product Cards */
.org-stack{
  margin-top:36px;position:relative;display:flex;flex-direction:column;gap:7px;min-width:236px;max-width:274px;
  padding:9px;border-radius:16px;border:1px solid rgba(255,255,255,.1);
  background:linear-gradient(180deg, rgba(16,19,28,.96), rgba(10,12,18,.98));
  box-shadow:0 16px 34px rgba(0,0,0,.6);
}
.stack-item{
  padding:9px 10px;border-radius:11px;border:1px solid rgba(255,255,255,.08);
  background:rgba(255,255,255,.032);cursor:pointer;text-align:right;transition:all .15s;
}
.stack-item:hover{border-color:rgba(255,255,255,.26);background:rgba(255,255,255,.065);transform:translateX(-2px)}
.stack-item.selected{border-color:#FB375F !important;box-shadow:0 0 0 2px rgba(244,63,94,.38)}
.stack-name{font-size:.79rem;font-weight:700;display:flex;justify-content:space-between;gap:6px;align-items:center}
.stack-title-txt{display:inline-flex;align-items:center;gap:5px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.stack-meta{font-size:.69rem;color:#94A3B8;margin-top:4px;display:flex;justify-content:space-between;align-items:center;gap:6px}
.stack-price{color:#34D399;font-weight:700}

/* Sticky Studio Inspector */
.fc-ins{
  position:sticky;top:80px;max-height:77vh;display:flex;flex-direction:column;
  border-radius:20px;border:1px solid rgba(255,255,255,.09);
  background:linear-gradient(180deg, rgba(16,18,27,.97), rgba(11,13,19,.98));
  box-shadow:0 18px 46px rgba(0,0,0,.58);overflow:hidden;
}
.fc-ins-head{
  padding:14px 16px;border-bottom:1px solid rgba(255,255,255,.07);
  display:flex;justify-content:space-between;align-items:flex-start;gap:10px;
  background:rgba(255,255,255,.02);
}
.fc-ins .card-body{overflow-y:auto;padding:15px 16px;flex:1}
.fc-ins-foot{
  padding:12px 16px;border-top:1px solid rgba(255,255,255,.08);
  background:rgba(10,12,18,.95);display:none;gap:8px;flex-direction:column;
}

/* Remove ugly numeric spinners inside inspector */
.fc-ins input[type=number]::-webkit-outer-spin-button,
.fc-ins input[type=number]::-webkit-inner-spin-button{-webkit-appearance:none;margin:0}
.fc-ins input[type=number]{-moz-appearance:textfield}

/* Inspector Swatches */
.cpills{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
.cpill{
  position:relative;padding:9px 4px;border-radius:11px;border:1.5px solid rgba(255,255,255,.09);
  background:#11141E;color:#CBD5E1;font-size:.73rem;font-weight:600;
  display:flex;flex-direction:column;align-items:center;gap:6px;cursor:pointer;transition:all .16s;
}
.cpill:hover{border-color:rgba(255,255,255,.25);transform:translateY(-1px)}
.cpill .sw{width:22px;height:22px;border-radius:50%;border:2px solid rgba(255,255,255,.22);transition:transform .15s}
.cpill.active{border-color:#F43F5E;background:rgba(244,63,94,.14);color:#fff;box-shadow:0 0 16px rgba(244,63,94,.22)}
.cpill.active .sw{transform:scale(1.1);box-shadow:0 0 0 2px #fff}

/* Visibility Switch Pill */
.vis-pill{
  display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border-radius:99px;
  font-size:.73rem;font-weight:700;cursor:pointer;border:1px solid rgba(34,197,94,.38);
  background:rgba(34,197,94,.14);color:#86EFAC;transition:all .15s;white-space:nowrap;
}
.vis-pill.is-off{
  border-color:rgba(239,68,68,.42);background:rgba(239,68,68,.14);color:#FCA5A5;
}
.vis-pill svg{width:14px;height:14px}

.mv-grid{display:grid;grid-template-columns:1fr 1fr;gap:7px}
.ins-grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.ins-sec{
  padding:11px 12px;border-radius:12px;border:1px solid rgba(255,255,255,.06);
  background:rgba(255,255,255,.02);display:flex;flex-direction:column;gap:9px;
}
.ins-sec-title{font-size:.72rem;font-weight:700;color:#94A3B8;letter-spacing:.01em}

.switch-row{
  display:flex;align-items:center;justify-content:space-between;gap:10px;
  padding:9px 11px;border-radius:11px;border:1px solid rgba(255,255,255,.07);
  background:rgba(255,255,255,.025);cursor:pointer;font-size:.8rem;font-weight:600;
}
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
        <div class="fc-search-wrap">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <input type="text" id="fcSearch" class="fc-search" placeholder="جستجو در منو، دسته یا بسته...">
        </div>
        <a href="keyboard.php" class="btn btn-primary btn-sm">🎨 چیدمان جدولی</a>
    </div>
</div>

<div class="fc-shell fade-up">
    <div class="fc-canvas-wrap">
        <div class="fc-legend">
            <span><i style="background:#F43F5E"></i>شروع</span>
            <span><i style="background:#6366F1"></i>دکمه منو</span>
            <span><i style="background:#8B5CF6"></i>دسته</span>
            <span><i style="background:#0EA5E9"></i>زیردسته</span>
            <span><i style="background:#F59E0B"></i>پیام</span>
            <span><i style="background:#10B981"></i>بسته/محصول</span>
        </div>

        <div class="fc-viewport" id="fcViewport">
            <div class="fc-stage" id="fcStage">
                <svg class="fc-svg" id="fcSvg"></svg>
                <div id="fcRootHost"></div>
            </div>
        </div>

        <div class="fc-hud">
            <button type="button" class="fc-hud-btn" onclick="setZoom(-0.1)" title="کوچک‌نمایی">➖</button>
            <span id="zoomLbl" style="font-size:.74rem;color:#94A3B8;min-width:38px;text-align:center;font-weight:700">90%</span>
            <button type="button" class="fc-hud-btn" onclick="setZoom(0.1)" title="بزرگ‌نمایی">➕</button>
            <span class="fc-hud-sep"></span>
            <button type="button" class="fc-hud-btn" onclick="centerView()">🎯 وسط‌چین</button>
            <button type="button" class="fc-hud-btn" onclick="expandAll(true)">📂 باز همه</button>
            <button type="button" class="fc-hud-btn" onclick="expandAll(false)">📁 بستن همه</button>
        </div>
    </div>

    <div class="fc-ins">
        <div class="fc-ins-head">
            <div style="min-width:0">
                <div class="card-title" id="insTitle">🎛 بازرس و استودیو زنده</div>
                <div class="card-subtitle" id="insSub">روی هر گره یا آیکون چشم کلیک کنید</div>
            </div>
            <div id="insHeadAction"></div>
        </div>
        <div class="card-body" id="insBody">
            <div style="padding:26px 8px;text-align:center;color:#94A3B8;font-size:.83rem;line-height:2.05">
                🖱 <b>با کشیدن موس</b> روی بوم حرکت کنید.<br><br>
                روی هر بخش از نمودار کلیک کنید تا <b>بدون رفرش صفحه</b>:<br>
                • <b>رنگ تلگرامی</b> هر دکمه، دسته یا بسته را درجا عوض کنید<br>
                • با دکمه <b>👁 نمایش / عدم‌نمایش</b>، هر بخش را سریع در ربات روشن یا خاموش کنید<br>
                • <b>تمام مشخصات بسته‌های VPN و فروشگاه</b> را ویرایش کنید
            </div>
        </div>
        <div class="fc-ins-foot" id="insFoot"></div>
    </div>
</div>

<script>
(function(){
    var CSRF = <?= json_encode(csrf_token()) ?>;
    var DATA = <?= json_encode($treeData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var activeBranch = 'all';
    var zoom = 0.9;
    var selectedUid = '';
    var searchTerm = '';
    var collapsedMap = {};
    var NODE_MAP = {};

    var SVG_EYE_ON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    var SVG_EYE_OFF = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>';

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
            showToast('تغییرات اعمال شد ✅', 'success');
            if (cb) cb(j);
        })
        .catch(function(){ showToast('خطای ارتباط با سرور', 'error'); });
    }

    function colorSwatchesHtml(curStyle) {
        return '<div class="cpills">'
            + [['', 'پیش‌فرض', '#334155'], ['primary', 'آبی', '#2563EB'], ['success', 'سبز', '#16A34A'], ['danger', 'قرمز', '#DC2626']].map(function(c){
                return '<div class="cpill' + ((curStyle || '') === c[0] ? ' active' : '') + '" data-st="' + c[0] + '"><span class="sw" style="background:' + c[2] + '"></span><span>' + c[1] + '</span></div>';
            }).join('')
            + '</div>';
    }

    function bindSwatches(container, initial, onChange) {
        var cur = initial || '';
        container.querySelectorAll('.cpill').forEach(function(el){
            el.onclick = function(){
                cur = el.getAttribute('data-st') || '';
                container.querySelectorAll('.cpill').forEach(function(x){ x.classList.toggle('active', x === el); });
                if (onChange) onChange(cur);
            };
        });
        return function(){ return cur; };
    }

    function styleMetaForNode(node) {
        if (node.type === 'button') return { section: node.raw.section, key: node.raw.key };
        if (node.type === 'cat' || node.type === 'subcat') return { section: node.table === 'category' ? 'vpn_cat' : 'shop_cat', key: String(node.raw.id) };
        if (node.type === 'vpn_product') return { section: 'vpn_prod', key: String(node.raw.id) };
        if (node.type === 'shop_product') return { section: 'shop_prod', key: String(node.raw.id) };
        return null;
    }

    function visPayloadForNode(node, nextVisible) {
        if (node.type === 'button') return { action: 'toggle_visibility', nodeType: 'button', section: node.raw.section, key: node.raw.key, visible: nextVisible ? 1 : 0 };
        if (node.type === 'cat' || node.type === 'subcat') return { action: 'toggle_visibility', nodeType: node.table === 'category' ? 'vpn_cat' : 'shop_cat', id: node.raw.id, visible: nextVisible ? 1 : 0 };
        if (node.type === 'vpn_product') return { action: 'toggle_visibility', nodeType: 'vpn_product', id: node.raw.id, visible: nextVisible ? 1 : 0 };
        if (node.type === 'shop_product') return { action: 'toggle_visibility', nodeType: 'shop_product', id: node.raw.id, visible: nextVisible ? 1 : 0 };
        return null;
    }

    function applyInstantColor(node, newStyle) {
        node.style = newStyle;
        if (node.raw) node.raw.style = newStyle;
        var card = document.getElementById('card-' + node.uid);
        if (card) {
            card.classList.remove('st-primary', 'st-success', 'st-danger');
            if (newStyle) card.classList.add('st-' + newStyle);
            var dot = card.querySelector('.fc-color-dot');
            if (dot) {
                dot.className = 'fc-color-dot dot-' + (newStyle || 'default');
            }
        }
        var target = styleMetaForNode(node);
        if (target) {
            api({ action: 'quick_style', section: target.section, key: target.key, style: newStyle });
        }
    }

    function updateVisibilityDom(node, isVisible) {
        node.hidden = !isVisible;
        node.active = isVisible;
        if (node.type === 'button') node.raw.hidden = !isVisible;
        else if (node.type === 'cat' || node.type === 'subcat') {
            if (node.table === 'category') node.raw.hidden = !isVisible;
            else node.raw.is_active = isVisible ? 1 : 0;
        } else if (node.type === 'vpn_product') {
            node.raw.status_product = isVisible ? 'active' : 'disable';
            node.raw.hidden = !isVisible;
        } else if (node.type === 'shop_product') {
            node.raw.is_active = isVisible ? 1 : 0;
        }

        var card = document.getElementById('card-' + node.uid);
        if (card) {
            card.classList.toggle('is-hidden', !isVisible);
            var eyeBtn = card.querySelector('.fc-eye-btn');
            if (eyeBtn) {
                eyeBtn.classList.toggle('is-off', !isVisible);
                eyeBtn.innerHTML = isVisible ? SVG_EYE_ON : SVG_EYE_OFF;
                eyeBtn.title = isVisible ? 'مخفی کردن در ربات' : 'نمایش دادن در ربات';
            }
            var hTag = card.querySelector('.fc-hidden-tag');
            if (!isVisible && !hTag && node.type !== 'vpn_product' && node.type !== 'shop_product') {
                var tag = document.createElement('div');
                tag.className = 'fc-hidden-tag';
                tag.textContent = 'مخفی در ربات';
                card.appendChild(tag);
            } else if (isVisible && hTag) {
                hTag.remove();
            }
        }
        if (selectedUid === node.uid) {
            renderHeaderVisPill(node);
            var vpStat = document.getElementById('vp_status');
            if (vpStat) vpStat.value = isVisible ? 'active' : 'disable';
            var spAct = document.getElementById('sp_active');
            if (spAct) spAct.checked = isVisible;
            var scAct = document.getElementById('insCatActive');
            if (scAct) scAct.checked = isVisible;
        }
    }

    function toggleNodeVisibility(node) {
        var nextVisible = !!node.hidden;
        var payload = visPayloadForNode(node, nextVisible);
        if (!payload) return;
        updateVisibilityDom(node, nextVisible);
        api(payload);
    }

    function formatVpnVolumeLabel(p) {
        if (Number(p.is_custom_volume) === 1) {
            return 'دلخواه ' + parseFloat(p.min_volume) + '-' + parseFloat(p.max_volume) + ' GB';
        }
        var v = Number(p.Volume_constraint || 0);
        if (v <= 0) return 'نامحدود';
        return v < 1 ? Math.round(v * 1024) + ' MB' : parseFloat(v) + ' GB';
    }

    function buildShopCatTree(parentId) {
        var nodes = [];
        DATA.shopCats.filter(function(c){ return Number(c.parent_id || 0) === Number(parentId); }).forEach(function(c){
            var subCats = buildShopCatTree(c.id);
            var prods = DATA.shopProds.filter(function(p){ return Number(p.category_id) === Number(c.id); }).map(function(p){
                var act = Number(p.is_active) === 1;
                return {
                    uid: 'sprod-' + p.id,
                    type: 'shop_product',
                    label: p.name,
                    style: p.style || '',
                    hidden: !act,
                    active: act,
                    meta: Number(p.price).toLocaleString('en-US') + ' ت',
                    right: 'موجودی: ' + p.stock_display,
                    raw: p
                };
            });
            var catVis = Number(c.is_active) === 1;
            nodes.push({
                uid: 'scat-' + c.id,
                type: Number(parentId) > 0 ? 'subcat' : 'cat',
                table: 'shop_categories',
                kicker: Number(parentId) > 0 ? '📂 زیردسته فروشگاه' : '📁 دسته فروشگاه',
                label: c.name,
                sub: prods.length + ' محصول' + (subCats.length ? ' • ' + subCats.length + ' زیردسته' : ''),
                style: c.style || '',
                hidden: !catVis,
                active: catVis,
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
            var isTestProd = function(p) {
                var nm = String(p.name_product || '').replace(/<[^>]*>/g, '').toLowerCase();
                var hasT = nm.indexOf('تست') >= 0 || nm.indexOf('test') >= 0;
                return hasT && (Number(p.price_product) <= 0 || (Number(p.Service_time) <= 3 && Number(p.Volume_constraint) <= 2));
            };
            var prods = DATA.vpnProds.filter(function(p){ return !isTestProd(p) && String(p.category || '').trim() === String(c.remark || '').trim(); }).map(function(p){
                var act = p.status_product !== 'disable' && !p.hidden;
                return {
                    uid: 'vprod-' + p.id,
                    type: 'vpn_product',
                    label: p.name_product,
                    style: p.style || '',
                    hidden: !act,
                    active: act,
                    meta: Number(p.price_product).toLocaleString('en-US') + ' ت' + (Number(p.is_custom_volume) === 1 ? ' /GB' : ''),
                    right: formatVpnVolumeLabel(p) + ' • ' + (Number(p.Service_time) === 0 ? 'نامحدود' : p.Service_time + ' روز'),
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
                hidden: !!c.hidden,
                active: !c.hidden,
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
            raw: m, hidden: false, active: true, vertical: true, children: [], products: []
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
                        label: sb.label, sub: 'سطر ' + (sb.row + 1), style: sb.style || '', hidden: !!sb.hidden, active: !sb.hidden,
                        raw: sb, vertical: false, children: kids, products: []
                    });
                });
            });
        } else if (b.key === 'text_sell') {
            vertical = false;
            var msgCat = msgNode('users.sell.selectCategory');
            msgCat.vertical = false;
            msgCat.children = buildVpnCatTree(0);
            var isTestProd = function(p) {
                var nm = String(p.name_product || '').replace(/<[^>]*>/g, '').toLowerCase();
                var hasT = nm.indexOf('تست') >= 0 || nm.indexOf('test') >= 0;
                return hasT && (Number(p.price_product) <= 0 || (Number(p.Service_time) <= 3 && Number(p.Volume_constraint) <= 2));
            };
            msgCat.products = DATA.vpnProds.filter(function(p){ return !isTestProd(p) && !p.category; }).map(function(p){
                var act = p.status_product !== 'disable' && !p.hidden;
                return { uid: 'vprod-' + p.id, type: 'vpn_product', label: p.name_product, style: p.style || '', hidden: !act, active: act, meta: Number(p.price_product).toLocaleString('en-US') + ' ت', right: formatVpnVolumeLabel(p), raw: p };
            });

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
                            return { uid: 'btn-pay-' + pb.key, type: 'button', kicker: '💳 درگاه پرداخت', label: pb.label, sub: pb.key, style: pb.style || '', hidden: !!pb.hidden, active: !pb.hidden, raw: pb, vertical: true, children: [], products: [] };
                        });
                    }
                    children.push({ uid: 'btn-wallet-' + wb.key, type: 'button', kicker: '🏦 دکمه کیف پول', label: wb.label, sub: 'سطر ' + (wb.row + 1), style: wb.style || '', hidden: !!wb.hidden, active: !wb.hidden, raw: wb, vertical: true, children: kids, products: [] });
                });
            });
        } else if (b.key === 'text_usertest') {
            var isTestProd2 = function(p) {
                var nm = String(p.name_product || '').replace(/<[^>]*>/g, '').toLowerCase();
                var hasT = nm.indexOf('تست') >= 0 || nm.indexOf('test') >= 0;
                return hasT && (Number(p.price_product) <= 0 || (Number(p.Service_time) <= 3 && Number(p.Volume_constraint) <= 2));
            };
            var testNode = {
                uid: 'vcat-test-accounts',
                type: 'cat',
                table: 'category',
                kicker: '🧪 بخش اکانت تست',
                label: 'پلن‌های اکانت تست',
                sub: 'جداشده از دسته‌بندی‌های فروش',
                style: '',
                hidden: false,
                active: true,
                raw: { id: 0, remark: 'اکانت تست' },
                vertical: false,
                children: [],
                products: DATA.vpnProds.filter(isTestProd2).map(function(p){
                    var act = p.status_product !== 'disable' && !p.hidden;
                    return { uid: 'vprod-' + p.id, type: 'vpn_product', label: p.name_product, style: p.style || '', hidden: !act, active: act, meta: '🧪 تست', right: formatVpnVolumeLabel(p), raw: p };
                })
            };
            children = [testNode, msgNode('users.usertest.unavailable')];
        } else if (b.key === 'text_help' || b.key === 'text_support') {
            children = [msgNode('textbot.rules')];
        }

        return {
            uid: 'btn-main-' + b.key, type: 'button',
            kicker: 'سطر ' + (b.row + 1) + (b.rowLen > 1 ? ' (کنار هم)' : ''),
            label: b.label, sub: b.key, style: b.style || '', hidden: !!b.hidden, active: !b.hidden,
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
            raw: DATA.messages['textbot.start'], hidden: false, active: true, vertical: false, children: topBranches, products: []
        };
    }

    function matchesSearch(text) {
        return searchTerm !== '' && String(text || '').toLowerCase().indexOf(searchTerm) >= 0;
    }

    function isToggleableType(t) {
        return ['button', 'cat', 'subcat', 'vpn_product', 'shop_product'].indexOf(t) >= 0;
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
        ) + (node.style ? ' st-' + node.style : '')
          + (node.hidden ? ' is-hidden' : '')
          + (selectedUid === node.uid ? ' selected' : '')
          + (matchesSearch(node.label + ' ' + (node.sub || '')) ? ' search-hit' : '');

        var dotHtml = isToggleableType(node.type)
            ? '<span class="fc-color-dot dot-' + (node.style || 'default') + '"></span>'
            : '';

        var topHtml = '<div class="fc-node-top"><div class="fc-kicker">' + dotHtml + esc(node.kicker || '') + '</div>';
        if (isToggleableType(node.type)) {
            topHtml += '<button type="button" class="fc-eye-btn' + (node.hidden ? ' is-off' : '') + '" title="' + (node.hidden ? 'نمایش دادن در ربات' : 'مخفی کردن در ربات') + '">'
                + (node.hidden ? SVG_EYE_OFF : SVG_EYE_ON)
                + '</button>';
        }
        topHtml += '</div>';

        card.innerHTML = topHtml
            + '<div class="fc-title">' + esc(node.label) + '</div>'
            + (node.sub ? '<div class="fc-sub">' + esc(node.sub) + '</div>' : '')
            + (node.hidden ? '<div class="fc-hidden-tag">مخفی در ربات</div>' : '');

        var eyeBtn = card.querySelector('.fc-eye-btn');
        if (eyeBtn) {
            eyeBtn.onclick = function(e){
                e.stopPropagation();
                toggleNodeVisibility(node);
            };
        }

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
                row.className = 'stack-item' + (p.style ? ' st-' + p.style : '') + (p.hidden ? ' is-hidden' : '') + (selectedUid === p.uid ? ' selected' : '') + (matchesSearch(p.label) ? ' search-hit' : '');
                row.innerHTML = '<div class="stack-name">'
                    + '<span class="stack-title-txt"><span class="fc-color-dot dot-' + (p.style || 'default') + '"></span><span>📦 ' + esc(p.label) + '</span></span>'
                    + '<button type="button" class="fc-eye-btn' + (p.hidden ? ' is-off' : '') + '" title="' + (p.hidden ? 'نمایش دادن در ربات' : 'مخفی کردن در ربات') + '">' + (p.hidden ? SVG_EYE_OFF : SVG_EYE_ON) + '</button>'
                    + '</div>'
                    + '<div class="stack-meta"><span class="stack-price">' + esc(p.meta) + '</span><span>' + esc(p.right) + '</span></div>';

                row.querySelector('.fc-eye-btn').onclick = function(e){
                    e.stopPropagation();
                    toggleNodeVisibility(p);
                };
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
            var dy = Math.max(24, (p2.top - p1.bottom) * 0.54);
            var d = 'M ' + p1.cx + ' ' + p1.bottom + ' C ' + p1.cx + ' ' + (p1.bottom + dy) + ', ' + p2.cx + ' ' + (p2.top - dy) + ', ' + p2.cx + ' ' + p2.top;
            var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', d);
            path.setAttribute('fill', 'none');
            path.setAttribute('stroke', accent ? 'rgba(244,63,94,.52)' : 'rgba(148,163,184,.24)');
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
            if (stack) addCurve(p1, relPos(stack), false);
        });
    }

    function renderHeaderVisPill(node) {
        var host = document.getElementById('insHeadAction');
        host.innerHTML = '';
        if (!node || !isToggleableType(node.type)) return;
        var pill = document.createElement('button');
        pill.type = 'button';
        pill.className = 'vis-pill' + (node.hidden ? ' is-off' : '');
        pill.innerHTML = (node.hidden ? SVG_EYE_OFF + '<span>مخفی در ربات</span>' : SVG_EYE_ON + '<span>نمایش فعال</span>');
        pill.onclick = function(){ toggleNodeVisibility(node); };
        host.appendChild(pill);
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
        document.getElementById('insHeadAction').innerHTML = '';
        var body = document.getElementById('insBody');
        var foot = document.getElementById('insFoot');
        body.innerHTML = '<div class="ins-sec"><div class="field"><label>نام زیردسته</label><input type="text" id="newSubName" class="input" placeholder="مثلاً بسته ویژه گیمینگ"></div></div>';
        foot.style.display = 'flex';
        foot.innerHTML = '<button type="button" class="btn btn-primary" id="saveNewSubBtn" style="width:100%">💾 ساخت زیردسته</button>';
        document.getElementById('saveNewSubBtn').onclick = function(){
            var name = document.getElementById('newSubName').value.trim();
            if (!name) { showToast('نام زیردسته الزامی است', 'error'); return; }
            api({ action: 'add_subcategory', table: table, parent_id: parentId, name: name }, function(res){
                var nid = Number(res.id || 0);
                if (table === 'category') {
                    DATA.vpnCats.push({ id: nid, remark: name, parent_id: Number(parentId || 0), display_order: nid, style: '', hidden: false });
                    collapsedMap['vcat-' + parentId] = false;
                    selectedUid = 'vcat-' + nid;
                } else {
                    DATA.shopCats.push({ id: nid, name: name, parent_id: Number(parentId || 0), sort_order: nid, is_active: 1, style: '', hidden: false });
                    collapsedMap['scat-' + parentId] = false;
                    selectedUid = 'scat-' + nid;
                }
                renderAll();
            });
        };
    }

    function openAddProduct(kind, catNameOrId, parentLabel) {
        var isVpn = kind === 'vpn_product';
        document.getElementById('insTitle').textContent = isVpn ? '➕ بسته VPN جدید' : '➕ محصول فروشگاه جدید';
        document.getElementById('insSub').textContent = 'داخل دسته: ' + parentLabel;
        document.getElementById('insHeadAction').innerHTML = '';
        var body = document.getElementById('insBody');
        var foot = document.getElementById('insFoot');
        var locOpts = '<option value="/all">همه پنل‌ها (/all)</option>' + DATA.vpnPanels.map(function(pl){
            return '<option value="' + esc(pl.name_panel) + '">' + esc(pl.name_panel) + '</option>';
        }).join('');
        body.innerHTML = '<div class="ins-sec" style="display:flex;flex-direction:column;gap:10px">'
            + '<div class="field"><label>نام محصول / بسته</label><input type="text" id="np_name" class="input" placeholder="مثلاً 30 گیگ یک‌ماهه"></div>'
            + '<div class="ins-grid2">'
            + '  <div class="field"><label>قیمت (تومان)</label><input type="number" id="np_price" class="input" value="100000"></div>'
            + (isVpn ? '  <div class="field"><label>پنل</label><select id="np_loc" class="select">' + locOpts + '</select></div>' : '')
            + '</div>'
            + (isVpn ? '<div class="ins-grid2"><div class="field"><label>حجم (GB)</label><input type="number" step="any" id="np_vol" class="input" value="30"></div><div class="field"><label>مدت (روز)</label><input type="number" id="np_days" class="input" value="30"></div></div>' : '')
            + '</div>';
        foot.style.display = 'flex';
        foot.innerHTML = '<button type="button" class="btn btn-primary" id="saveNewProdBtn" style="width:100%">💾 ساخت و نمایش آنی روی درخت</button>';
        document.getElementById('saveNewProdBtn').onclick = function(){
            var nm = document.getElementById('np_name').value.trim();
            if (!nm) { showToast('نام محصول الزامی است', 'error'); return; }
            var payload = { action: 'add_product', kind: kind, name: nm, price: Number(document.getElementById('np_price').value || 0) };
            if (isVpn) {
                payload.category = catNameOrId;
                payload.Location = document.getElementById('np_loc').value;
                payload.Volume_constraint = document.getElementById('np_vol').value;
                payload.Service_time = Number(document.getElementById('np_days').value || 30);
            } else {
                payload.category_id = Number(catNameOrId || 1);
            }
            api(payload, function(res){
                if (res && res.item) {
                    if (isVpn) {
                        DATA.vpnProds.push(res.item);
                        selectedUid = 'vprod-' + res.item.id;
                    } else {
                        DATA.shopProds.push(res.item);
                        selectedUid = 'sprod-' + res.item.id;
                    }
                    renderAll();
                }
            });
        };
    }

    function deleteNodeLive(kind, id, label) {
        if (!window.confirm('آیا از حذف «' + label + '» مطمئن هستید؟ این عملیات برگشت‌پذیر نیست.')) return;
        api({ action: 'delete_node', kind: kind, id: id }, function(){
            if (kind === 'vpn_cat') {
                var removed = DATA.vpnCats.find(function(x){ return Number(x.id) === Number(id); });
                DATA.vpnCats = DATA.vpnCats.filter(function(x){ return Number(x.id) !== Number(id); });
                DATA.vpnCats.forEach(function(x){ if (Number(x.parent_id) === Number(id)) x.parent_id = 0; });
                if (removed) DATA.vpnProds.forEach(function(p){ if (p.category === removed.remark) p.category = ''; });
            } else if (kind === 'shop_cat') {
                DATA.shopCats = DATA.shopCats.filter(function(x){ return Number(x.id) !== Number(id); });
                DATA.shopCats.forEach(function(x){ if (Number(x.parent_id) === Number(id)) x.parent_id = 0; });
            } else if (kind === 'vpn_product') {
                DATA.vpnProds = DATA.vpnProds.filter(function(x){ return Number(x.id) !== Number(id); });
            } else if (kind === 'shop_product') {
                DATA.shopProds = DATA.shopProds.filter(function(x){ return Number(x.id) !== Number(id); });
            }
            selectedUid = null;
            document.getElementById('insTitle').textContent = 'حذف شد ✅';
            document.getElementById('insSub').textContent = label;
            document.getElementById('insHeadAction').innerHTML = '';
            document.getElementById('insBody').innerHTML = '<div class="ins-empty">آیتم با موفقیت حذف شد. روی هر گره دیگر کلیک کنید.</div>';
            document.getElementById('insFoot').style.display = 'none';
            renderAll();
        });
    }

    function openInspector(node) {
        var titleEl = document.getElementById('insTitle');
        var subEl = document.getElementById('insSub');
        var body = document.getElementById('insBody');
        var foot = document.getElementById('insFoot');
        renderHeaderVisPill(node);

        if (node.type === 'root' || node.type === 'message') {
            var m = node.raw;
            titleEl.textContent = node.type === 'root' ? '🤖 پیام خوش‌آمد (/start)' : '💬 ویرایش متن پیام';
            subEl.textContent = m.key;
            body.innerHTML = '<div class="ins-sec"><div class="field"><label>متن پیام در ربات</label><textarea id="insMsgVal" class="textarea" rows="11">' + esc(m.text) + '</textarea></div></div>';
            foot.style.display = 'flex';
            foot.innerHTML = '<button type="button" class="btn btn-primary" id="insSaveMsg" style="width:100%">💾 ذخیره متن پیام</button>';
            document.getElementById('insSaveMsg').onclick = function(){
                var val = document.getElementById('insMsgVal').value;
                api({ action: 'save_bottext', key: m.key, value: val }, function(){
                    m.text = val; node.sub = val.replace(/\s+/g,' ').trim() || '—'; renderAll();
                });
            };
            return;
        }

        if (node.type === 'button') {
            var b = node.raw;
            titleEl.textContent = '🔘 ویرایش دکمه منو';
            subEl.textContent = b.section + ' • ' + b.key;
            var moveHtml = b.section !== 'payment'
                ? '<div class="ins-sec"><div class="ins-sec-title">چیدمان و جایگاه</div><div class="mv-grid">'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="up">⬆️ سطر بالاتر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="down">⬇️ سطر پایین‌تر</button>'
                    + '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="merge_prev">◀️ کنار دکمه قبل</button>'
                    + (b.rowLen > 1 ? '<button type="button" class="btn btn-ghost btn-sm mv-op" data-mv="split_row">↩️ سطر جدا</button>' : '')
                    + '</div></div>'
                : '';

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="ins-sec"><div class="field"><label>متن دکمه</label><input type="text" id="insBtnLabel" class="input" value="' + esc(b.label) + '"></div></div>'
                + '<div class="ins-sec"><div class="ins-sec-title">رنگ دکمه (تغییر آنی روی درخت)</div>' + colorSwatchesHtml(node.style || '') + '</div>'
                + moveHtml
                + '</div>';
            foot.style.display = 'flex';
            foot.innerHTML = '<button type="button" class="btn btn-primary" id="insSaveBtn" style="width:100%">💾 ذخیره متن و تنظیمات دکمه</button>';

            var getStyle = bindSwatches(body, node.style || '', function(st){ applyInstantColor(node, st); });
            body.querySelectorAll('.mv-op').forEach(function(mb){
                mb.onclick = function(){
                    api({ action: 'save_button', section: b.section, key: b.key, label: document.getElementById('insBtnLabel').value.trim(), style: getStyle(), move: mb.getAttribute('data-mv') }, function(){
                        fetch('flow.php?ajax=tree_data', { credentials: 'same-origin' })
                            .then(function(r){ return r.json(); })
                            .then(function(fresh){
                                if (fresh && fresh.mainRows) {
                                    Object.keys(fresh).forEach(function(k){ DATA[k] = fresh[k]; });
                                    renderAll();
                                }
                            });
                    });
                };
            });
            document.getElementById('insSaveBtn').onclick = function(){
                var lbl = document.getElementById('insBtnLabel').value.trim();
                var st = getStyle();
                api({ action: 'save_button', section: b.section, key: b.key, label: lbl, style: st }, function(){
                    b.label = lbl; b.style = st; renderAll();
                });
            };
            return;
        }

        if (node.type === 'cat' || node.type === 'subcat') {
            var c = node.raw;
            var isVpn = node.table === 'category';
            var list = isVpn ? DATA.vpnCats : DATA.shopCats;
            titleEl.textContent = isVpn ? '📁 ویرایش دسته VPN' : '🛒 ویرایش دسته فروشگاه';
            subEl.textContent = 'شناسه #' + c.id;
            var parentOpts = '<option value="0">— دسته اصلی —</option>' + list.filter(function(x){ return Number(x.id) !== Number(c.id); }).map(function(x){
                return '<option value="' + x.id + '"' + (Number(c.parent_id || 0) === Number(x.id) ? ' selected' : '') + '>' + esc(isVpn ? x.remark : x.name) + '</option>';
            }).join('');

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="ins-sec">'
                + '  <div class="field"><label>نام دسته</label><input type="text" id="insCatName" class="input" value="' + esc(isVpn ? c.remark : c.name) + '"></div>'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>دسته والد</label><select id="insCatParent" class="select">' + parentOpts + '</select></div>'
                + '    <div class="field"><label>ترتیب نمایش</label><input type="number" id="insCatSort" class="input" value="' + esc(isVpn ? (c.display_order || 0) : (c.sort_order || 0)) + '"></div>'
                + '  </div>'
                + (isVpn ? '' : '<label class="switch-row"><span>دسته فعال و قابل مشاهده باشد</span><input type="checkbox" id="insCatActive"' + (Number(c.is_active) === 1 ? ' checked' : '') + '></label>')
                + '</div>'
                + '<div class="ins-sec"><div class="ins-sec-title">رنگ دکمه در تلگرام (تغییر آنی)</div>' + colorSwatchesHtml(node.style || '') + '</div>'
                + (Number(c.id) > 0 ? '<div class="ins-grid2"><button type="button" class="btn btn-ghost btn-sm" id="insAddSub">➕ زیردسته جدید</button><button type="button" class="btn btn-ghost btn-sm" id="insAddProd">➕ محصول جدید</button></div>' : '')
                + '</div>';
            foot.style.display = 'flex';
            foot.style.gap = '8px';
            foot.innerHTML = (Number(c.id) > 0
                ? '<button type="button" class="btn btn-primary" id="insSaveCat" style="flex:1">💾 ذخیره تغییرات</button><button type="button" class="btn btn-no" id="insDelCat">🗑 حذف</button>'
                : '<button type="button" class="btn btn-primary" id="insSaveCat" style="width:100%">💾 ذخیره تغییرات دسته</button>');

            var getStyle = bindSwatches(body, node.style || '', function(st){ applyInstantColor(node, st); });
            document.getElementById('insSaveCat').onclick = function(){
                var newName = document.getElementById('insCatName').value.trim();
                var newParent = Number(document.getElementById('insCatParent').value || 0);
                var newSort = Number(document.getElementById('insCatSort').value || 0);
                var isAct = isVpn ? 1 : (document.getElementById('insCatActive').checked ? 1 : 0);
                var st = getStyle();
                api({
                    action: 'save_category', table: node.table, id: c.id,
                    name: newName, parent_id: newParent, sort_order: newSort, is_active: isAct, style: st
                }, function(){
                    if (isVpn) {
                        var oldName = c.remark;
                        c.remark = newName; c.parent_id = newParent; c.display_order = newSort; c.style = st;
                        if (oldName !== newName) {
                            DATA.vpnProds.forEach(function(pr){ if (pr.category === oldName) pr.category = newName; });
                        }
                    } else {
                        c.name = newName; c.parent_id = newParent; c.sort_order = newSort; c.is_active = isAct; c.style = st;
                    }
                    renderAll();
                });
            };
            var addSubEl = document.getElementById('insAddSub');
            if (addSubEl) addSubEl.onclick = function(){ openAddSubcategory(node.table, c.id, isVpn ? c.remark : c.name); };
            var addProdEl = document.getElementById('insAddProd');
            if (addProdEl) addProdEl.onclick = function(){ openAddProduct(isVpn ? 'vpn_product' : 'shop_product', isVpn ? c.remark : c.id, isVpn ? c.remark : c.name); };
            var delCatEl = document.getElementById('insDelCat');
            if (delCatEl) delCatEl.onclick = function(){ deleteNodeLive(isVpn ? 'vpn_cat' : 'shop_cat', c.id, isVpn ? c.remark : c.name); };
            return;
        }

        if (node.type === 'vpn_product') {
            var p = node.raw;
            titleEl.textContent = '📦 ویرایش بسته VPN';
            subEl.textContent = 'شناسه #' + p.id + ' • ' + p.name_product;
            var isCustom = Number(p.is_custom_volume || 0) === 1;
            var locOpts = '<option value="/all"' + (p.Location === '/all' ? ' selected' : '') + '>همه پنل‌ها (/all)</option>'
                + DATA.vpnPanels.map(function(pl){ return '<option value="' + esc(pl.name_panel) + '"' + (p.Location === pl.name_panel ? ' selected' : '') + '>' + esc(pl.name_panel) + '</option>'; }).join('');
            var catOpts = '<option value="">بدون دسته</option>' + DATA.vpnCats.map(function(vc){
                return '<option value="' + esc(vc.remark) + '"' + (String(p.category || '') === String(vc.remark) ? ' selected' : '') + '>' + esc(vc.remark) + '</option>';
            }).join('');

            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="ins-sec">'
                + '  <div class="field"><label>نام بسته / محصول</label><input type="text" id="vp_name" class="input" value="' + esc(p.name_product) + '"></div>'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>قیمت (تومان' + (isCustom ? ' / GB' : '') + ')</label><input type="number" id="vp_price" class="input" value="' + esc(p.price_product) + '"></div>'
                + '    <div class="field"><label>مدت اعتبار (روز)</label><input type="number" id="vp_time" class="input" value="' + esc(p.Service_time) + '"></div>'
                + '  </div>'
                + '</div>'
                + '<div class="ins-sec">'
                + '  <label class="switch-row"><span>حجم دلخواه (قیمت به ازای هر گیگ)</span><input type="checkbox" id="vp_custom"' + (isCustom ? ' checked' : '') + '></label>'
                + '  <div id="vp_fixed_wrap" style="' + (isCustom ? 'display:none' : '') + '"><div class="field"><label>حجم ثابت (GB — مثلاً 0.125)</label><input type="number" step="any" id="vp_vol" class="input" value="' + esc(p.Volume_constraint) + '"></div></div>'
                + '  <div id="vp_range_wrap" class="ins-grid2" style="' + (isCustom ? '' : 'display:none') + '">'
                + '    <div class="field"><label>حداقل (GB)</label><input type="number" step="any" id="vp_min" class="input" value="' + esc(p.min_volume || 0) + '"></div>'
                + '    <div class="field"><label>حداکثر (GB)</label><input type="number" step="any" id="vp_max" class="input" value="' + esc(p.max_volume || 0) + '"></div>'
                + '  </div>'
                + '</div>'
                + '<div class="ins-sec">'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>پنل / لوکیشن</label><select id="vp_loc" class="select">' + locOpts + '</select></div>'
                + '    <div class="field"><label>دسته‌بندی</label><select id="vp_cat" class="select">' + catOpts + '</select></div>'
                + '  </div>'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>نوع کاربر</label><select id="vp_agent" class="select"><option value="f"' + (p.agent==='f'?' selected':'') + '>عادی (f)</option><option value="n"' + (p.agent==='n'?' selected':'') + '>نماینده (n)</option><option value="n2"' + (p.agent==='n2'?' selected':'') + '>نماینده پیشرفته (n2)</option></select></div>'
                + '    <div class="field"><label>وضعیت نمایش</label><select id="vp_status" class="select"><option value="active"' + (p.status_product!=='disable'?' selected':'') + '>فعال</option><option value="disable"' + (p.status_product==='disable'?' selected':'') + '>ناموجود / مخفی</option></select></div>'
                + '  </div>'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>محدودیت کاربر/IP</label><input type="number" id="vp_ip" class="input" value="' + esc(p.limit_ip || 0) + '"></div>'
                + '    <div class="field"><label>یادداشت کوتاه</label><input type="text" id="vp_note" class="input" value="' + esc(p.note || '') + '"></div>'
                + '  </div>'
                + '</div>'
                + '<div class="ins-sec"><div class="ins-sec-title">رنگ دکمه محصول در تلگرام (تغییر آنی)</div>' + colorSwatchesHtml(node.style || '') + '</div>'
                + '</div>';
            foot.style.display = 'flex';
            foot.style.gap = '8px';
            foot.innerHTML = '<button type="button" class="btn btn-primary" id="vp_save" style="flex:1">💾 ذخیره بسته</button><button type="button" class="btn btn-no" id="vp_del">🗑 حذف</button>';
            document.getElementById('vp_del').onclick = function(){ deleteNodeLive('vpn_product', p.id, p.name_product); };

            var cbCustom = document.getElementById('vp_custom');
            cbCustom.onchange = function(){
                document.getElementById('vp_fixed_wrap').style.display = cbCustom.checked ? 'none' : '';
                document.getElementById('vp_range_wrap').style.display = cbCustom.checked ? '' : 'none';
            };
            var getStyle = bindSwatches(body, node.style || '', function(st){ applyInstantColor(node, st); });
            document.getElementById('vp_save').onclick = function(){
                var payload = {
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
                };
                api(payload, function(res){
                    p.name_product = payload.name_product;
                    p.price_product = payload.price_product;
                    p.Service_time = payload.Service_time;
                    p.is_custom_volume = payload.is_custom_volume;
                    p.Volume_constraint = res.volStr || payload.Volume_constraint;
                    p.min_volume = res.minVol || payload.min_volume;
                    p.max_volume = res.maxVol || payload.max_volume;
                    p.Location = payload.Location;
                    p.category = payload.category;
                    p.agent = payload.agent;
                    p.status_product = payload.status_product;
                    p.hidden = payload.status_product === 'disable';
                    p.limit_ip = payload.limit_ip;
                    p.note = payload.note;
                    p.style = payload.style;
                    renderAll();
                });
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
            body.innerHTML = '<div style="display:flex;flex-direction:column;gap:12px">'
                + '<div class="ins-sec">'
                + '  <div class="field"><label>نام محصول</label><input type="text" id="sp_name" class="input" value="' + esc(sp.name) + '"></div>'
                + '  <div class="ins-grid2">'
                + '    <div class="field"><label>قیمت (تومان)</label><input type="number" id="sp_price" class="input" value="' + esc(sp.price) + '"></div>'
                + '    <div class="field"><label>دسته‌بندی</label><select id="sp_cat" class="select">' + sCatOpts + '</select></div>'
                + '  </div>'
                + '  <div class="field"><label>توضیحات</label><textarea id="sp_desc" class="textarea" rows="3">' + esc(sp.description || '') + '</textarea></div>'
                + '  <label class="switch-row"><span>محصول فعال و قابل خرید باشد</span><input type="checkbox" id="sp_active"' + (Number(sp.is_active) === 1 ? ' checked' : '') + '></label>'
                + '</div>'
                + '<div class="ins-sec"><div class="ins-sec-title">رنگ دکمه در تلگرام (تغییر آنی)</div>' + colorSwatchesHtml(node.style || '') + '</div>'
                + '</div>';
            foot.style.display = 'flex';
            foot.style.gap = '8px';
            foot.innerHTML = '<button type="button" class="btn btn-primary" id="sp_save" style="flex:1">💾 ذخیره محصول</button><button type="button" class="btn btn-no" id="sp_del">🗑 حذف</button>';
            document.getElementById('sp_del').onclick = function(){ deleteNodeLive('shop_product', sp.id, sp.name); };
            var getStyle = bindSwatches(body, node.style || '', function(st){ applyInstantColor(node, st); });
            document.getElementById('sp_save').onclick = function(){
                var payload = {
                    action: 'save_shop_product', id: sp.id,
                    name: document.getElementById('sp_name').value.trim(),
                    price: Number(document.getElementById('sp_price').value || 0),
                    category_id: Number(document.getElementById('sp_cat').value || 1),
                    description: document.getElementById('sp_desc').value,
                    is_active: document.getElementById('sp_active').checked ? 1 : 0,
                    style: getStyle()
                };
                api(payload, function(){
                    sp.name = payload.name;
                    sp.price = payload.price;
                    sp.category_id = payload.category_id;
                    sp.description = payload.description;
                    sp.is_active = payload.is_active;
                    sp.style = payload.style;
                    renderAll();
                });
            };
        }
    }

    function renderAll() {
        var vp = document.getElementById('fcViewport');
        var prevL = vp.scrollLeft, prevT = vp.scrollTop;
        NODE_MAP = {};
        var host = document.getElementById('fcRootHost');
        host.innerHTML = '';
        host.appendChild(renderOrgNode(buildTreeModel()));
        document.getElementById('fcStage').style.transform = 'scale(' + zoom + ')';
        document.getElementById('zoomLbl').textContent = Math.round(zoom * 100) + '%';
        requestAnimationFrame(function(){
            drawConnections();
            vp.scrollLeft = prevL;
            vp.scrollTop = prevT;
        });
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

    var searchInput = document.getElementById('fcSearch');
    if (searchInput) {
        searchInput.addEventListener('input', function(){
            searchTerm = searchInput.value.trim().toLowerCase();
            renderAll();
            if (searchTerm !== '') {
                var hit = document.querySelector('.search-hit');
                if (hit) hit.scrollIntoView({ inline: 'center', block: 'center', behavior: 'smooth' });
            }
        });
    }

    // Mouse drag-to-pan
    var vp = document.getElementById('fcViewport');
    var dragging = false, sx = 0, sy = 0, sl = 0, stTop = 0;
    vp.addEventListener('mousedown', function(e){
        if (e.target.closest('.fc-node,.stack-item,.fc-tog,.fc-eye-btn')) return;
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
