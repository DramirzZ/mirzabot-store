<?php
declare(strict_types=1);

/**
 * Admin Quick Account (/quickaccount) for administrator & Seller roles.
 * Features:
 * - 1-tap "Send to Myself" OR 4-way smart user search
 * - Panel -> Category-grouped & paginated plans (plus custom GB|Days|Price)
 * - Batch quantity selector (1..50) + Random username generator toggle (mv_xxxxxx)
 * - Billing Mode (admin_quick_free | wallet_deduct | manual_paid) with rollback & clean link/QR delivery
 */

function quick_account_allowed_role(string $role): bool
{
    return in_array(strtolower(trim($role)), ['administrator', 'seller'], true);
}

function quick_account_handle(
    PDO $pdo,
    array $adminRule,
    array $user,
    string $fromId,
    string $text,
    string $datain,
    $messageId,
    $keyboardadmin,
    $backadmin
): bool {
    $role = (string) ($adminRule['rule'] ?? '');
    if (!quick_account_allowed_role($role)) {
        return false;
    }

    global $setting, $textbotlang, $ManagePanel;
    $step = (string) ($user['step'] ?? 'home');
    $triggerLabels = ['/quickaccount', '⚡ ساخت اکانت فوری', '⚡ Quick Account'];

    // Entry trigger
    if (in_array(trim($text), $triggerLabels, true) || $datain === 'qa_start') {
        update('user', 'Processing_value', '{}', 'id', $fromId);
        step('qa_search_user', $fromId);
        $msg = "⚡ <b>ساخت اکانت فوری (Quick Account)</b>\n\n"
            . "می‌تونی با دکمه زیر مستقیم <b>برای خودت</b> بسازی (تکی یا تعدادی با اسم رندوم)، یا کاربر مقصد را با یکی از روش‌های زیر ارسال کنی:\n"
            . "• آیدی عددی تلگرام (مثلاً <code>123456789</code>)\n"
            . "• یوزرنیم تلگرام (مثلاً <code>@username</code>)\n"
            . "• نام کاربری سرویس قبلی یا نام سفارشی";
        $selfKb = json_encode([
            'inline_keyboard' => [
                [['text' => '👤 ارسال برای خودم (سریع)', 'callback_data' => 'qa_user_' . $fromId, 'style' => 'success']],
                [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']],
            ],
        ], JSON_UNESCAPED_UNICODE);
        sendmessage($fromId, $msg, $selfKb, 'HTML');
        return true;
    }

    if ($datain === 'qa_cancel') {
        step('home', $fromId);
        update('user', 'Processing_value', '0', 'id', $fromId);
        Editmessagetext($fromId, $messageId, '❌ عملیات ساخت اکانت فوری لغو شد.', null);
        return true;
    }

    // Step 1: 4-way smart search
    if ($step === 'qa_search_user' && $datain === '' && $text !== '') {
        $q = trim($text);
        $qClean = ltrim($q, '@');
        $like = '%' . $qClean . '%';
        $matches = [];
        try {
            $st = $pdo->prepare("
                SELECT u.id, u.username, u.Balance, u.namecustom, u.lang
                FROM user u
                WHERE u.id = :exact
                   OR LOWER(u.username) = LOWER(:exactU)
                   OR u.username LIKE :like1
                   OR u.namecustom LIKE :like2
                   OR EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.username LIKE :like3)
                LIMIT 8
            ");
            $st->execute([
                ':exact'  => $qClean,
                ':exactU' => $qClean,
                ':like1'  => $like,
                ':like2'  => $like,
                ':like3'  => $like,
            ]);
            $matches = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('quick_account search error: ' . $e->getMessage());
        }

        if (empty($matches)) {
            sendmessage($fromId, "❌ کاربری با مشخصات «" . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . "» پیدا نشد. دوباره ارسال کنید یا بازگشت بزنید.", $backadmin, 'HTML');
            return true;
        }

        $kbRows = [];
        foreach ($matches as $m) {
            $uLbl = (string) $m['id'];
            if (!empty($m['username']) && $m['username'] !== 'none') {
                $uLbl .= ' (@' . $m['username'] . ')';
            }
            $uLbl .= ' · 💰 ' . number_format((int) ($m['Balance'] ?? 0));
            $kbRows[] = [['text' => $uLbl, 'callback_data' => 'qa_user_' . $m['id'], 'style' => 'primary']];
        }
        $kbRows[] = [['text' => '👤 ارسال برای خودم', 'callback_data' => 'qa_user_' . $fromId, 'style' => 'success']];
        $kbRows[] = [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']];
        sendmessage($fromId, "👤 کاربر مقصد را انتخاب کنید (" . count($matches) . " نتیجه):", json_encode(['inline_keyboard' => $kbRows], JSON_UNESCAPED_UNICODE), 'HTML');
        return true;
    }

    // Step 2: Pick panel
    if (preg_match('/^qa_user_(\d+)$/', $datain, $m)) {
        $targetId = $m[1];
        $targetUser = select('user', '*', 'id', $targetId, 'select');
        if (!$targetUser) {
            Editmessagetext($fromId, $messageId, '❌ کاربر یافت نشد.', null);
            return true;
        }
        $isSelf = ($targetId === $fromId);
        $state = [
            'target_id'    => $targetId,
            'qty'          => 1,
            'random_names' => $isSelf ? 1 : 0,
        ];
        update('user', 'Processing_value', json_encode($state), 'id', $fromId);
        step('qa_pick_panel', $fromId);

        $panels = $pdo->query("SELECT id, name_panel, type, status FROM marzban_panel WHERE type != 'Manualsale' ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($panels as $pl) {
            $badge = ($pl['status'] === 'active') ? '🟢' : '⚪';
            $rows[] = [['text' => "{$badge} {$pl['name_panel']} ({$pl['type']})", 'callback_data' => 'qa_panel_' . (int) $pl['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']];
        $selfTag = $isSelf ? ' (خودت)' : '';
        Editmessagetext(
            $fromId,
            $messageId,
            "👤 کاربر مقصد: <code>{$targetId}</code>{$selfTag} (@" . htmlspecialchars((string) ($targetUser['username'] ?? '-'), ENT_QUOTES, 'UTF-8') . ")\n💰 موجودی کیف‌پول: <b>" . number_format((int) ($targetUser['Balance'] ?? 0)) . "</b> تومان\n\n🖥 پنل مقصد را انتخاب کنید:",
            json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)
        );
        return true;
    }

    // Step 3: Panel selected -> show Categories for this panel (+ Custom Plan)
    if (preg_match('/^qa_panel_(\d+)$/', $datain, $m)) {
        $panelId = (int) $m[1];
        $panel = select('marzban_panel', '*', 'id', $panelId, 'select');
        if (!$panel) {
            Editmessagetext($fromId, $messageId, '❌ پنل یافت نشد.', null);
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id'])) {
            return true;
        }
        $state['panel_id'] = $panelId;
        $state['panel_name'] = (string) $panel['name_panel'];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_plan', $fromId);

        $cStmt = $pdo->prepare("
            SELECT DISTINCT c.id, c.remark, COUNT(p.id) AS cnt
            FROM product p
            INNER JOIN category c ON LOWER(TRIM(c.remark)) = LOWER(TRIM(p.category))
            WHERE (p.Location = ? OR p.Location = '/all')
            GROUP BY c.id, c.remark
            ORDER BY c.parent_id ASC, c.id ASC
        ");
        $cStmt->execute([$panel['name_panel']]);
        $cats = $cStmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [
            [['text' => '🎛 پلن دلخواه (حجم | روز | قیمت)', 'callback_data' => 'qa_custom_plan', 'style' => 'success']],
        ];
        if (!empty($cats)) {
            $pair = [];
            foreach ($cats as $c) {
                $pair[] = ['text' => $c['remark'] . ' (' . (int) $c['cnt'] . ')', 'callback_data' => 'qa_cat_' . (int) $c['id'] . '_1', 'style' => 'primary'];
                if (count($pair) === 2) {
                    $rows[] = $pair;
                    $pair = [];
                }
            }
            if (!empty($pair)) {
                $rows[] = $pair;
            }
        }
        $rows[] = [['text' => '📋 همه پلن‌های این پنل (صفحه‌بندی)', 'callback_data' => 'qa_cat_0_1']];
        $rows[] = [['text' => '🔙 تغییر پنل', 'callback_data' => 'qa_user_' . $state['target_id'], 'style' => 'danger']];

        Editmessagetext(
            $fromId,
            $messageId,
            "🖥 پنل: <b>" . htmlspecialchars((string) $panel['name_panel'], ENT_QUOTES, 'UTF-8') . "</b>\n📦 دسته‌بندی سرویس را انتخاب کنید:",
            json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)
        );
        return true;
    }

    // Step 3a: Category selected (or paginated list) -> show 10 plans per page
    if (preg_match('/^qa_cat_(\d+)_(\d+)$/', $datain, $m)) {
        $catId = (int) $m[1];
        $page = max(1, (int) $m[2]);
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['panel_name'])) {
            return true;
        }
        $panelName = (string) $state['panel_name'];
        $catRemark = '';
        if ($catId > 0) {
            $cr = select('category', 'remark', 'id', $catId, 'select');
            $catRemark = is_array($cr) ? (string) ($cr['remark'] ?? '') : '';
        }

        $where = "(Location = ? OR Location = '/all')";
        $params = [$panelName];
        if ($catRemark !== '') {
            $where .= " AND LOWER(TRIM(category)) = LOWER(TRIM(?))";
            $params[] = $catRemark;
        }
        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM product WHERE {$where}");
        $cntSt->execute($params);
        $total = (int) $cntSt->fetchColumn();
        $perPage = 10;
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $st = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time, status_product FROM product WHERE {$where} ORDER BY display_order, id LIMIT {$perPage} OFFSET {$offset}");
        $st->execute($params);
        $prods = $st->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($prods as $pr) {
            $dis = (($pr['status_product'] ?? '') === 'disable' || ($pr['status_product'] ?? '') === 'inactive') ? '🔒 ' : '';
            $lbl = $dis . mb_substr((string) $pr['name_product'], 0, 28) . ' · ' . number_format((int) $pr['price_product']);
            $rows[] = [['text' => $lbl, 'callback_data' => 'qa_plan_' . (int) $pr['id'], 'style' => 'primary']];
        }
        if ($totalPages > 1) {
            $nav = [];
            if ($page > 1) {
                $nav[] = ['text' => '◀️ قبلی', 'callback_data' => "qa_cat_{$catId}_" . ($page - 1), 'style' => 'primary'];
            }
            $nav[] = ['text' => "📄 {$page}/{$totalPages}", 'callback_data' => "qa_cat_{$catId}_{$page}"];
            if ($page < $totalPages) {
                $nav[] = ['text' => 'بعدی ▶️', 'callback_data' => "qa_cat_{$catId}_" . ($page + 1), 'style' => 'primary'];
            }
            $rows[] = $nav;
        }
        $rows[] = [['text' => '🔙 بازگشت به دسته‌بندی‌ها', 'callback_data' => 'qa_panel_' . (int) ($state['panel_id'] ?? 0)]];

        $hdr = "🖥 پنل: <b>" . htmlspecialchars($panelName, ENT_QUOTES, 'UTF-8') . "</b>"
            . ($catRemark !== '' ? " · <b>" . htmlspecialchars($catRemark, ENT_QUOTES, 'UTF-8') . "</b>" : '')
            . "\n📦 پلن مورد نظر را انتخاب کنید (صفحه {$page} از {$totalPages}):";
        Editmessagetext($fromId, $messageId, $hdr, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
        return true;
    }

    // Step 3b: Custom plan prompt
    if ($datain === 'qa_custom_plan') {
        step('qa_custom_input', $fromId);
        Editmessagetext(
            $fromId,
            $messageId,
            "🎛 مشخصات پلن دلخواه را با فرمت زیر ارسال کنید:\n<code>حجم_گیگ | مدت_روز | قیمت_تومان</code>\n\nمثال: <code>50 | 30 | 120000</code>\n(برای حجم یا زمان نامحدود عدد <code>0</code> بگذارید)",
            null
        );
        return true;
    }

    if ($step === 'qa_custom_input' && $datain === '' && $text !== '') {
        $norm = strtr(trim($text), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        $parts = array_map('trim', explode('|', $norm));
        if (count($parts) < 3 || !is_numeric($parts[0]) || !is_numeric($parts[1]) || !is_numeric($parts[2])) {
            sendmessage($fromId, '❌ فرمت نامعتبر است. مثال صحیح: <code>50 | 30 | 120000</code>', $backadmin, 'HTML');
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name'])) {
            step('home', $fromId);
            return true;
        }
        $vol = max(0, (float) $parts[0]);
        $days = max(0, (int) $parts[1]);
        $price = max(0, (int) $parts[2]);
        $state['plan'] = [
            'code'  => 'quickcustom',
            'name'  => "اکانت فوری ({$vol}GB / {$days}d)",
            'vol'   => (string) $vol,
            'days'  => $days,
            'price' => $price,
        ];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_qty', $fromId);
        quick_account_send_qty_step($fromId, null, $state, false);
        return true;
    }

    // Step 4: Existing plan selected -> choose Quantity & Random Username option
    if (preg_match('/^qa_plan_(\d+)$/', $datain, $m)) {
        $prod = select('product', '*', 'id', (int) $m[1], 'select');
        if (!$prod) {
            Editmessagetext($fromId, $messageId, '❌ پلن یافت نشد.', null);
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name'])) {
            return true;
        }
        $state['plan'] = [
            'code'  => (string) $prod['code_product'],
            'name'  => (string) $prod['name_product'],
            'vol'   => (string) ($prod['Volume_constraint'] ?? '0'),
            'days'  => (int) ($prod['Service_time'] ?? 30),
            'price' => max(0, (int) ($prod['price_product'] ?? 0)),
        ];
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_qty', $fromId);
        quick_account_send_qty_step($fromId, $messageId, $state, true);
        return true;
    }

    // Toggle random username generation
    if ($datain === 'qa_togrand') {
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['plan'])) {
            return true;
        }
        $state['random_names'] = empty($state['random_names']) ? 1 : 0;
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        quick_account_send_qty_step($fromId, $messageId, $state, true);
        return true;
    }

    // Custom quantity input prompt
    if ($datain === 'qa_qty_custom') {
        step('qa_qty_input', $fromId);
        Editmessagetext($fromId, $messageId, "🔢 تعداد اکانت مورد نظر را ارسال کنید (بین <code>1</code> تا <code>50</code>):", null);
        return true;
    }

    if ($step === 'qa_qty_input' && $datain === '' && $text !== '') {
        $norm = strtr(trim($text), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        if (!ctype_digit($norm) || (int) $norm < 1 || (int) $norm > 50) {
            sendmessage($fromId, '❌ لطفاً عددی بین 1 تا 50 وارد کنید.', $backadmin, 'HTML');
            return true;
        }
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['plan'])) {
            step('home', $fromId);
            return true;
        }
        $state['qty'] = (int) $norm;
        if ($state['qty'] > 1) {
            $state['random_names'] = 1;
        }
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_billing', $fromId);
        quick_account_send_billing_step($fromId, null, $state, false);
        return true;
    }

    // Preset quantity picked -> go to billing step
    if (preg_match('/^qa_qty_(\d+)$/', $datain, $m)) {
        $qty = max(1, min(50, (int) $m[1]));
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['plan'])) {
            return true;
        }
        $state['qty'] = $qty;
        if ($qty > 1 && !isset($state['random_names'])) {
            $state['random_names'] = 1;
        }
        update('user', 'Processing_value', json_encode($state, JSON_UNESCAPED_UNICODE), 'id', $fromId);
        step('qa_pick_billing', $fromId);
        quick_account_send_billing_step($fromId, $messageId, $state, true);
        return true;
    }

    // Step 5: Execute billing mode + create 1..N users on panel with rollback
    if (preg_match('/^qa_bill_(admin_quick_free|wallet_deduct|manual_paid)$/', $datain, $m)) {
        $billingMode = $m[1];
        $state = json_decode((string) ($user['Processing_value'] ?? '{}'), true);
        if (!is_array($state) || empty($state['target_id']) || empty($state['panel_name']) || empty($state['plan'])) {
            Editmessagetext($fromId, $messageId, '❌ اطلاعات نشست منقضی شده است. دوباره /quickaccount را بزنید.', null);
            step('home', $fromId);
            return true;
        }
        $targetUser = select('user', '*', 'id', $state['target_id'], 'select');
        $panel = select('marzban_panel', '*', 'name_panel', $state['panel_name'], 'select');
        if (!$targetUser || !$panel) {
            Editmessagetext($fromId, $messageId, '❌ کاربر یا پنل یافت نشد.', null);
            step('home', $fromId);
            return true;
        }

        $plan = $state['plan'];
        $qty = max(1, min(50, (int) ($state['qty'] ?? 1)));
        $useRandomNames = !empty($state['random_names']) || $qty > 1;
        $unitPrice = ($billingMode === 'admin_quick_free') ? 0 : max(0, (int) $plan['price']);
        $totalPrice = $unitPrice * $qty;
        $volGb = (float) $plan['vol'];
        $days = max(0, (int) $plan['days']);
        $dataLimitBytes = $volGb > 0 ? (int) round($volGb * pow(1024, 3)) : 0;
        $expireTs = $days > 0 ? strtotime('+' . $days . ' day') : 0;

        $deducted = false;
        if ($billingMode === 'wallet_deduct' && $totalPrice > 0) {
            $dec = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?");
            $dec->execute([$totalPrice, $targetUser['id'], $totalPrice]);
            if ($dec->rowCount() === 0) {
                Editmessagetext($fromId, $messageId, '❌ موجودی کیف‌پول کاربر برای کسر مبلغ کل <b>' . number_format($totalPrice) . '</b> تومان کافی نیست.', null);
                step('home', $fromId);
                return true;
            }
            $deducted = true;
            clearSelectCache('user');
        }

        $createCode = ($plan['code'] === 'quickcustom') ? 'usertest' : (string) $plan['code'];
        $createdItems = [];
        $failedCount = 0;
        $lastErr = '';

        for ($i = 1; $i <= $qty; $i++) {
            $idInvoice = bin2hex(random_bytes(4));
            if ($useRandomNames) {
                $svcUsername = 'mv_' . strtolower(bin2hex(random_bytes(3)));
            } else {
                $svcUsername = strtolower(generateUsername(
                    $targetUser['id'],
                    $panel['MethodUsername'],
                    $targetUser['username'] ?? '',
                    $idInvoice,
                    null,
                    $panel['namecustom'] ?? '',
                    $targetUser['namecustom'] ?? ''
                ));
            }
            $apiRes = $ManagePanel->createUser($panel['name_panel'], $createCode, $svcUsername, [
                'expire'     => $expireTs,
                'data_limit' => $dataLimitBytes,
                'from_id'    => (string) $targetUser['id'],
                'username'   => (string) ($targetUser['username'] ?? ''),
                'type'       => 'buy',
                'note'       => "QuickAccount by {$fromId} ({$billingMode})",
            ]);
            if (!is_array($apiRes) || empty($apiRes['username'])) {
                $failedCount++;
                $lastErr = is_string($apiRes['msg'] ?? null) ? $apiRes['msg'] : json_encode($apiRes['msg'] ?? 'Panel API Error', JSON_UNESCAPED_UNICODE);
                continue;
            }
            $finalUser = (string) $apiRes['username'];
            $subUrl = (string) ($apiRes['subscription_url'] ?? '');
            $notif = json_encode(['volume' => false, 'time' => false]);
            $ins = $pdo->prepare("
                INSERT INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, refral, notifctions, issued_by_admin_id, billing_mode)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $targetUser['id'],
                $idInvoice,
                $finalUser,
                (string) time(),
                $panel['name_panel'],
                $plan['name'],
                (string) $unitPrice,
                (string) $plan['vol'],
                (string) $days,
                null,
                $targetUser['affiliates'] ?? '0',
                $notif,
                $fromId,
                $billingMode,
            ]);
            $createdItems[] = [
                'invoice' => $idInvoice,
                'username' => $finalUser,
                'sub' => $subUrl,
            ];
        }

        if (empty($createdItems)) {
            if ($deducted) {
                $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$totalPrice, $targetUser['id']]);
                clearSelectCache('user');
            }
            Editmessagetext($fromId, $messageId, "❌ خطا در ساخت سرویس روی پنل (تراکنش برگردانده شد):\n<code>" . htmlspecialchars($lastErr, ENT_QUOTES, 'UTF-8') . "</code>", null);
            step('home', $fromId);
            return true;
        }
        // Refund partial failures if wallet_deduct
        if ($deducted && $failedCount > 0 && $unitPrice > 0) {
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$failedCount * $unitPrice, $targetUser['id']]);
            clearSelectCache('user');
        }

        if (is_file(__DIR__ . '/MaintenanceGuard.php')) {
            require_once __DIR__ . '/MaintenanceGuard.php';
        }
        $uLang = (string) ($targetUser['lang'] ?? 'fa');
        $volLabel = $volGb > 0 ? ($plan['vol'] . ' GB') : '∞';
        $isSelf = ((string) $targetUser['id'] === (string) $fromId);

        if (count($createdItems) === 1) {
            $it = $createdItems[0];
            $uText = quick_account_user_delivery_text($uLang, $it['username'], $plan['name'], $volLabel, $days, $it['sub']);
            $btnSvcLabel = function_exists('bot_t') ? bot_t('onboard_nudge_btn', $uLang) : '⚡ مدیریت سرویس من';
            $uKb = json_encode(['inline_keyboard' => [[['text' => $btnSvcLabel, 'callback_data' => 'product_' . $it['invoice'], 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);

            $sentPhoto = false;
            if ($it['sub'] !== '' && function_exists('generateQRCode')) {
                $qrPath = generateQRCode($it['sub'], dirname(__DIR__) . '/images.jpg');
                if ($qrPath && is_file($qrPath)) {
                    $pRes = telegram('sendPhoto', [
                        'chat_id'      => $targetUser['id'],
                        'photo'        => new CURLFile($qrPath),
                        'caption'      => $uText,
                        'reply_markup' => $uKb,
                        'parse_mode'   => 'HTML',
                    ]);
                    @unlink($qrPath);
                    $sentPhoto = !empty($pRes['ok']);
                }
            }
            if (!$sentPhoto) {
                sendmessage($targetUser['id'], $uText, $uKb, 'HTML');
            }
        } else {
            // Batch delivery: clean chunked list of all usernames + subscription links
            $chunks = array_chunk($createdItems, 10);
            $idx = 1;
            foreach ($chunks as $chunk) {
                $lines = [];
                foreach ($chunk as $it) {
                    $lines[] = "<b>{$idx}.</b> <code>" . htmlspecialchars($it['username'], ENT_QUOTES, 'UTF-8') . "</code>\n<code>" . htmlspecialchars($it['sub'], ENT_QUOTES, 'UTF-8') . "</code>";
                    $idx++;
                }
                $batchMsg = "✅ <b>" . count($createdItems) . " اکانت (" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . ") ساخته شد:</b>\n\n" . implode("\n\n", $lines);
                sendmessage($targetUser['id'], $batchMsg, null, 'HTML');
                if (!$isSelf) {
                    sendmessage($fromId, $batchMsg, null, 'HTML');
                }
            }
        }

        // Confirmation card for admin
        $modeLabel = match ($billingMode) {
            'admin_quick_free' => '🎁 رایگان ادمین',
            'wallet_deduct'    => '💳 کسر از کیف‌پول',
            default            => '💵 پرداخت دستی ثبت‌شده',
        };
        $admCard = "✅ <b>اکانت فوری ساخته و ارسال شد!</b>\n\n"
            . "👤 کاربر: <code>{$targetUser['id']}</code> (@" . htmlspecialchars((string) ($targetUser['username'] ?? '-'), ENT_QUOTES, 'UTF-8') . ")\n"
            . "🔢 تعداد ساخته‌شده: <b>" . count($createdItems) . "</b>" . ($failedCount > 0 ? " (ناموفق: {$failedCount})" : '') . "\n"
            . "🖥 پنل: <b>" . htmlspecialchars((string) $panel['name_panel'], ENT_QUOTES, 'UTF-8') . "</b>\n"
            . "📦 پلن: <b>" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . "</b> ({$volLabel} · {$days}d)\n"
            . "💰 مالی: {$modeLabel} — <b>" . number_format($unitPrice * count($createdItems)) . " تومان</b>";
        $admKb = count($createdItems) === 1
            ? json_encode(['inline_keyboard' => [[['text' => '⚙️ مدیریت این سرویس', 'callback_data' => 'manageinvoice_' . $createdItems[0]['invoice'], 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE)
            : null;
        Editmessagetext($fromId, $messageId, $admCard, $admKb);
        step('home', $fromId);
        update('user', 'Processing_value', '0', 'id', $fromId);
        return true;
    }

    return false;
}

function quick_account_send_qty_step(string $fromId, $messageId, array $state, bool $edit): void
{
    $plan = $state['plan'];
    $randOn = !empty($state['random_names']);
    $randLbl = $randOn ? '🎲 نام کاربری رندوم: روشن ✅' : '👤 نام کاربری رندوم: خاموش ⚪';
    $kb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '1️⃣ یک عدد', 'callback_data' => 'qa_qty_1', 'style' => 'success'],
                ['text' => '2️⃣ دو عدد', 'callback_data' => 'qa_qty_2', 'style' => 'primary'],
                ['text' => '3️⃣ سه عدد', 'callback_data' => 'qa_qty_3', 'style' => 'primary'],
            ],
            [
                ['text' => '4️⃣ چهار عدد', 'callback_data' => 'qa_qty_4', 'style' => 'primary'],
                ['text' => '5️⃣ پنج عدد', 'callback_data' => 'qa_qty_5', 'style' => 'primary'],
                ['text' => '🔟 ده عدد', 'callback_data' => 'qa_qty_10', 'style' => 'primary'],
            ],
            [['text' => '🔢 تعداد دلخواه (۱ تا ۵۰)', 'callback_data' => 'qa_qty_custom', 'style' => 'primary']],
            [['text' => $randLbl, 'callback_data' => 'qa_togrand', 'style' => $randOn ? 'success' : 'primary']],
            [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $txt = "🔢 <b>انتخاب تعداد اکانت</b>\n\n"
        . "📦 پلن: <b>" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "🖥 پنل: <b>" . htmlspecialchars((string) $state['panel_name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "💰 قیمت هر عدد: <b>" . number_format((int) $plan['price']) . " تومان</b>\n\n"
        . "چند عدد اکانت ساخته شود؟ 👇";
    if ($edit && $messageId) {
        Editmessagetext($fromId, $messageId, $txt, $kb);
    } else {
        sendmessage($fromId, $txt, $kb, 'HTML');
    }
}

function quick_account_send_billing_step(string $fromId, $messageId, array $state, bool $edit): void
{
    $plan = $state['plan'];
    $qty = max(1, (int) ($state['qty'] ?? 1));
    $totalFmt = number_format((int) $plan['price'] * $qty);
    $randTag = !empty($state['random_names']) || $qty > 1 ? '🎲 رندوم (mv_xxxxxx)' : '👤 معمولی';
    $kb = json_encode([
        'inline_keyboard' => [
            [['text' => '🎁 رایگان ادمین (۰ تومان)', 'callback_data' => 'qa_bill_admin_quick_free', 'style' => 'success']],
            [['text' => "💳 کسر از کیف‌پول کاربر ({$totalFmt} ت)", 'callback_data' => 'qa_bill_wallet_deduct', 'style' => 'primary']],
            [['text' => "💵 ثبت دستی پرداخت‌شده ({$totalFmt} ت)", 'callback_data' => 'qa_bill_manual_paid', 'style' => 'primary']],
            [['text' => '🔙 انصراف', 'callback_data' => 'qa_cancel', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $txt = "⚡ <b>تایید نهایی اکانت فوری</b>\n\n"
        . "👤 کاربر مقصد: <code>{$state['target_id']}</code>\n"
        . "🖥 پنل: <b>" . htmlspecialchars((string) $state['panel_name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "📦 پلن: <b>" . htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8') . "</b>\n"
        . "🔢 تعداد: <b>{$qty} عدد</b> | نام‌گذاری: {$randTag}\n"
        . "📊 حجم: <b>" . ((float) $plan['vol'] > 0 ? $plan['vol'] . ' GB' : 'نامحدود') . "</b> · ⏳ <b>" . ((int) $plan['days'] > 0 ? $plan['days'] . ' روز' : 'نامحدود') . "</b>\n"
        . "💰 جمع کل: <b>{$totalFmt} تومان</b>\n\nحالت مالی را انتخاب کنید:";
    if ($edit && $messageId) {
        Editmessagetext($fromId, $messageId, $txt, $kb);
    } else {
        sendmessage($fromId, $txt, $kb, 'HTML');
    }
}

function quick_account_user_delivery_text(string $lang, string $svcUser, string $planName, string $volLabel, int $days, string $subUrl): string
{
    $l = in_array(strtolower($lang), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower($lang) : 'fa';
    $uEsc = htmlspecialchars($svcUser, ENT_QUOTES, 'UTF-8');
    $pEsc = htmlspecialchars($planName, ENT_QUOTES, 'UTF-8');
    $sEsc = htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8');
    $dStr = $days > 0 ? "{$days}" : '∞';
    return match ($l) {
        'en' => "✅ <b>Your service is ready!</b>\n\n🔑 Service: <code>{$uEsc}</code>\n📦 Plan: <b>{$pEsc}</b>\n📊 Volume: <b>{$volLabel}</b> · ⏳ <b>{$dStr}d</b>\n\n🔗 Subscription Link:\n<code>{$sEsc}</code>",
        'ar' => "✅ <b>خدمتك جاهزة الآن!</b>\n\n🔑 الخدمة: <code>{$uEsc}</code>\n📦 الباقة: <b>{$pEsc}</b>\n📊 الحجم: <b>{$volLabel}</b> · ⏳ <b>{$dStr} يوم</b>\n\n🔗 رابط الاشتراك:\n<code>{$sEsc}</code>",
        'ru' => "✅ <b>Ваш сервис готов!</b>\n\n🔑 Сервис: <code>{$uEsc}</code>\n📦 Тариф: <b>{$pEsc}</b>\n📊 Трафик: <b>{$volLabel}</b> · ⏳ <b>{$dStr} дн.</b>\n\n🔗 Ссылка подписки:\n<code>{$sEsc}</code>",
        'zh' => "✅ <b>您的服务已开通！</b>\n\n🔑 服务名：<code>{$uEsc}</code>\n📦 套餐：<b>{$pEsc}</b>\n📊 流量：<b>{$volLabel}</b> · ⏳ <b>{$dStr} 天</b>\n\n🔗 订阅链接：\n<code>{$sEsc}</code>",
        default => "✅ <b>سرویس شما با موفقیت فعال شد!</b>\n\n🔑 نام سرویس: <code>{$uEsc}</code>\n📦 پلن: <b>{$pEsc}</b>\n📊 حجم: <b>{$volLabel}</b> · ⏳ <b>{$dStr} روز</b>\n\n🔗 لینک اتصال:\n<code>{$sEsc}</code>",
    };
}
