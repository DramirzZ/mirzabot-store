<?php
declare(strict_types=1);

/**
 * Smart Non-Buyer Conversion & Campaign Attribution Engine
 * Stages:
 *   1. abandoned_pay  — Unpaid/expired checkout >= 45m ago (high intent)
 *   2. test_to_paid   — Took test account >= 2.5h ago & never bought (15% 24h code)
 *   3. wallet_remind  — Has unused wallet balance & never bought >= 2h after register
 *   4. first_buy_disc — Received wallet_remind >= 24h ago & still no buy (15% 24h code)
 *   5. winback        — Former buyer with expired service >= 3d ago & no active service (10% 48h code)
 */

function conversion_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $mig = __DIR__ . '/../db/migrations/037_conversion_engine.php';
    if (is_file($mig)) {
        $fn = require $mig;
        if (is_callable($fn)) {
            try {
                $fn($pdo);
            } catch (Throwable $e) {
            }
        }
    }
    $done = true;
}

/**
 * Peak Iran purchasing windows (IRST = UTC+3:30):
 *   12:00 - 16:30 and 19:30 - 23:30
 */
function conversion_is_peak_hour_irst(?int $now = null): bool
{
    $ts = ($now ?? time()) + 12600;
    $h = (int) gmdate('G', $ts);
    $m = (int) gmdate('i', $ts);
    $mins = ($h * 60) + $m;
    return ($mins >= 720 && $mins <= 990) || ($mins >= 1170 && $mins <= 1410);
}

function conversion_enabled(): bool
{
    if (!function_exists('config_get')) {
        return true;
    }
    return config_get('setting', 'conversion_engine_enabled', '1') !== '0';
}

function conversion_create_personal_code(PDO $pdo, string $prefix, int $pct, int $ttlHours): string
{
    $pct = max(5, min(50, $pct));
    $code = strtoupper($prefix) . strtoupper(bin2hex(random_bytes(3)));
    $exp = time() + (max(1, $ttlHours) * 3600);
    try {
        $stmt = $pdo->prepare("
            INSERT INTO discountsell (codeDiscount, price, limitDiscount, usedDiscount, usefirst, time, useuser, code_product, code_panel, agent, type)
            VALUES (?, ?, 1, 0, '0', ?, 1, 'all', '/all', 'allusers', 'all')
        ");
        $stmt->execute([$code, (string) $pct, (string) $exp]);
        return $code;
    } catch (Throwable $e) {
        try {
            $stmt2 = $pdo->prepare("
                INSERT INTO DiscountSell (codeDiscount, price, limitDiscount, usedDiscount, usefirst)
                VALUES (?, ?, 1, 0, '0')
            ");
            $stmt2->execute([$code, (string) $pct]);
            return $code;
        } catch (Throwable $e2) {
            return '';
        }
    }
}

/**
 * Attribute paid invoices back to the most recent conversion nudge sent within 14 days prior.
 */
function conversion_attribute_conversions(PDO $pdo): int
{
    conversion_ensure_schema($pdo);
    $now = time();
    $cutoff = $now - (14 * 86400);
    $attributed = 0;

    $stmt = $pdo->prepare("
        SELECT id, user_id, sent_at
        FROM conversion_nudges
        WHERE converted_at = 0 AND sent_at >= ?
        ORDER BY sent_at DESC
        LIMIT 250
    ");
    $stmt->execute([$cutoff]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $invStmt = $pdo->prepare("
        SELECT id_invoice, price_product, time_sell
        FROM invoice
        WHERE id_user = ?
          AND price_product > 0
          AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')
          AND time_sell REGEXP '^[0-9]+$'
          AND CAST(time_sell AS UNSIGNED) >= ?
        ORDER BY CAST(time_sell AS UNSIGNED) ASC
        LIMIT 1
    ");
    $updStmt = $pdo->prepare("
        UPDATE conversion_nudges
        SET converted_at = ?, converted_order_id = ?, converted_amount = ?
        WHERE id = ?
    ");

    foreach ($rows as $n) {
        $invStmt->execute([(string) $n['user_id'], (int) $n['sent_at']]);
        $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
        if ($inv) {
            $updStmt->execute([
                (int) $inv['time_sell'],
                (string) $inv['id_invoice'],
                (int) round((float) $inv['price_product']),
                (int) $n['id'],
            ]);
            $attributed++;
        }
    }

    return $attributed;
}

/**
 * Run one safe, peak-hour-gated conversion batch across all 5 stages (existing + new users).
 *
 * @param callable(string $userId, string $text, string $replyMarkupJson): bool $sendFn
 */
function conversion_run_batch(PDO $pdo, callable $sendFn, int $batchLimit = 15, bool $ignorePeakWindow = false): array
{
    conversion_ensure_schema($pdo);
    $stats = [
        'skipped_reason' => '',
        'attributed' => 0,
        'sent_total' => 0,
        'stages' => [
            'abandoned_pay'  => 0,
            'test_to_paid'   => 0,
            'wallet_remind'  => 0,
            'first_buy_disc' => 0,
            'winback'        => 0,
            'survey_test'    => 0,
            'survey_paid'    => 0,
        ],
    ];

    if (!conversion_enabled()) {
        $stats['skipped_reason'] = 'disabled';
        return $stats;
    }

    $stats['attributed'] = conversion_attribute_conversions($pdo);

    if (!$ignorePeakWindow && !conversion_is_peak_hour_irst()) {
        $stats['skipped_reason'] = 'outside_peak_hours';
        return $stats;
    }

    $now = time();
    $remaining = max(1, min(40, $batchLimit));

    $pctFirst = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_first_buy_pct', '15') : '15')));
    $pctTest  = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_test_pct', '15') : '15')));
    $pctWin   = max(5, min(40, (int) (function_exists('config_get') ? config_get('setting', 'conv_winback_pct', '10') : '10')));

    $recordNudge = $pdo->prepare("
        INSERT IGNORE INTO conversion_nudges (user_id, stage, voucher_code, discount_pct, sent_at)
        VALUES (?, ?, ?, ?, ?)
    ");

    // Helper: ensure user wasn't nudged by ANY other stage in the last 18 hours
    $recentlyNudged = function (string $uid) use ($pdo, $now): bool {
        $chk = $pdo->prepare("SELECT 1 FROM conversion_nudges WHERE user_id = ? AND sent_at > ? LIMIT 1");
        $chk->execute([$uid, $now - (18 * 3600)]);
        return $chk->fetchColumn() !== false;
    };

    // STAGE 1: Abandoned checkout (expire / Unpaid / waiting >= 45m ago, within last 48h)
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT DISTINCT p.id_user
            FROM payment_report p
            INNER JOIN user u ON u.id = p.id_user
            WHERE u.User_Status = 'Active'
              AND p.payment_Status IN ('expire','Unpaid','waiting')
              AND p.time REGEXP '^[0-9]+$'
              AND CAST(p.time AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = p.id_user AND i.price_product > 0 AND CAST(i.time_sell AS UNSIGNED) >= CAST(p.time AS UNSIGNED))
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = p.id_user AND n.stage = 'abandoned_pay')
            ORDER BY CAST(p.time AS UNSIGNED) DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - (48 * 3600), PDO::PARAM_INT);
        $st->bindValue(2, $now - 2700, PDO::PARAM_INT);
        $st->bindValue(3, min($remaining, 5), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $uid = (string) $uid;
            if ($remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $msg = "سلام رفیق 👋\n\nدیدم سفارشت تا مرحله پرداخت رفته ولی کامل نشده. اگر وسط پرداخت یا کارت‌به‌کارت به مشکلی خوردی بگو سریع برات حلش کنم، یا از دکمه پایین راحت ادامه بده 👇";
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🛒 ادامه خرید اشتراک', 'callback_data' => 'buy', 'style' => 'success']],
                [['text' => '💬 پیام به پشتیبانی', 'callback_data' => 'support', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($sendFn($uid, $msg, $kb)) {
                $recordNudge->execute([$uid, 'abandoned_pay', '', 0, $now]);
                $stats['stages']['abandoned_pay']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // STAGE 2: Test-only users who never bought (existing 112 + all new testers >= 2.5h ago)
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT t.id_user, MAX(CAST(t.time_sell AS UNSIGNED)) AS last_test, u.Balance
            FROM invoice t
            INNER JOIN user u ON u.id = t.id_user
            WHERE u.User_Status = 'Active'
              AND (t.price_product = 0 OR t.price_product = '0')
              AND t.time_sell REGEXP '^[0-9]+$'
              AND CAST(t.time_sell AS UNSIGNED) <= ?
              AND NOT EXISTS (SELECT 1 FROM invoice p WHERE p.id_user = t.id_user AND p.price_product > 0)
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = t.id_user AND n.stage = 'test_to_paid')
            GROUP BY t.id_user, u.Balance
            ORDER BY last_test DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - 9000, PDO::PARAM_INT);
        $st->bindValue(2, min($remaining, 5), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (string) $row['id_user'];
            if ($remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CVT', $pctTest, 24);
            $bal = (int) ($row['Balance'] ?? 0);
            $balLine = $bal >= 5000 ? "\nتازه <b>" . number_format($bal) . " تومان</b> هم هنوز توی کیف‌پولت داری که خودش از مبلغ کم میشه!" : '';
            $codeLine = $code !== '' ? "\n\n🎁 کد تخفیف اختصاصی <b>{$pctTest}٪</b> (تا ۲۴ ساعت):\n<code>{$code}</code>" : '';
            $msg = "سلام 👋\n\nاکانت تستت روی نتت چطور بود؟ اگر سرعت و وصل‌شدنش اوکی بود، همین الان می‌تونی سرویس اصلی بگیری.{$balLine}{$codeLine}\n\nاگر هم هر مشکلی توی اتصال داشتی دکمه پایین رو بزن سریع کمکت کنیم 👇";
            $kb = json_encode(['inline_keyboard' => [
                [['text' => "🛒 خرید با {$pctTest}٪ تخفیف", 'callback_data' => 'buy', 'style' => 'success']],
                [['text' => '🛠 مشکل اتصال داشتم', 'callback_data' => 'support', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($sendFn($uid, $msg, $kb)) {
                $recordNudge->execute([$uid, 'test_to_paid', $code, $pctTest, $now]);
                $stats['stages']['test_to_paid']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // STAGE 3: Non-buyers with unused wallet credit (existing 946 + new users >= 2h after register)
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT u.id, u.Balance
            FROM user u
            WHERE u.User_Status = 'Active'
              AND u.Balance >= 5000
              AND u.register REGEXP '^[0-9]+$'
              AND CAST(u.register AS UNSIGNED) <= ?
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.price_product > 0)
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = u.id AND n.stage = 'wallet_remind')
            ORDER BY CAST(u.register AS UNSIGNED) DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - 7200, PDO::PARAM_INT);
        $st->bindValue(2, min($remaining, 6), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (string) $row['id'];
            if ($remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $balFmt = number_format((int) $row['Balance']);
            $msg = "سلام 👋\n\nخواستم یادآوری کنم <b>{$balFmt} تومان</b> اعتبار هدیه توی کیف‌پولت مونده و هنوز ازش استفاده نکردی!\n\nاول می‌تونی رایگان تست بگیری سرعتش رو روی نتت ببینی، اگر خوشت اومد با همین اعتبار کیف‌پولت سرویس اقتصادی برات خیلی ارزون درمیاد 👇";
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🎁 دریافت تست رایگان', 'callback_data' => 'usertestbtn', 'style' => 'success']],
                [['text' => '🛒 مشاهده پلن‌ها (از ۳۱ تومن)', 'callback_data' => 'buy', 'style' => 'primary']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($sendFn($uid, $msg, $kb)) {
                $recordNudge->execute([$uid, 'wallet_remind', '', 0, $now]);
                $stats['stages']['wallet_remind']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // STAGE 4: Second touch — 24h after wallet_remind if still never bought -> personal 15% code
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT n.user_id, u.Balance
            FROM conversion_nudges n
            INNER JOIN user u ON u.id = n.user_id
            WHERE n.stage = 'wallet_remind'
              AND n.converted_at = 0
              AND n.sent_at <= ?
              AND u.User_Status = 'Active'
              AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = n.user_id AND i.price_product > 0)
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n2 WHERE n2.user_id = n.user_id AND n2.stage = 'first_buy_disc')
            ORDER BY n.sent_at ASC
            LIMIT ?
        ");
        $st->bindValue(1, $now - (24 * 3600), PDO::PARAM_INT);
        $st->bindValue(2, min($remaining, 4), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (string) $row['user_id'];
            if ($remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CV1', $pctFirst, 24);
            $bal = (int) ($row['Balance'] ?? 0);
            $eff10 = max(0, (int) round(31000 * (100 - $pctFirst) / 100) - $bal);
            $priceHint = $bal >= 5000
                ? "\nبا موجودی کیف‌پولت + این تخفیف، سرویس ۱۰ گیگ اقتصادی برات حدود <b>" . number_format($eff10) . " تومان</b> درمیاد!"
                : '';
            $codeLine = $code !== '' ? "\n\n🎁 کد تخفیف <b>{$pctFirst}٪</b> خرید اول (اعتبار ۲۴ ساعته):\n<code>{$code}</code>" : '';
            $msg = "یه هدیه کوچیک برای اولین خریدت گذاشتم 👇{$codeLine}{$priceHint}\n\nبعد از خرید هم یه جعبه پاداش بدون باخت برات باز میشه 🎁";
            $kb = json_encode(['inline_keyboard' => [
                [['text' => "⚡ خرید با {$pctFirst}٪ تخفیف", 'callback_data' => 'buy', 'style' => 'success']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($sendFn($uid, $msg, $kb)) {
                $recordNudge->execute([$uid, 'first_buy_disc', $code, $pctFirst, $now]);
                $stats['stages']['first_buy_disc']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // STAGE 5: Win-back — former paid buyer with expired service >= 3d ago and no active service
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT i.id_user, MAX(CAST(i.time_sell AS UNSIGNED)) AS last_buy
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND i.price_product > 0
              AND i.Status IN ('end_of_time','end_of_volume')
              AND i.time_sell REGEXP '^[0-9]+$'
              AND NOT EXISTS (SELECT 1 FROM invoice a WHERE a.id_user = i.id_user AND a.price_product > 0 AND a.Status = 'active')
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'winback')
            GROUP BY i.id_user
            HAVING last_buy <= ?
            ORDER BY last_buy DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - (3 * 86400), PDO::PARAM_INT);
        $st->bindValue(2, min($remaining, 3), PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (string) $row['id_user'];
            if ($remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $code = conversion_create_personal_code($pdo, 'CVW', $pctWin, 48);
            $codeLine = $code !== '' ? "\n\n🎁 کد تخفیف <b>{$pctWin}٪</b> تمدید/خرید (تا ۴۸ ساعت):\n<code>{$code}</code>" : '';
            $msg = "سلام رفیق 👋\n\nمدتیه سرویست تموم شده و تمدید نکردی. توی این مدت کلی سرور جدید و قابلیت‌های باحال (مثل تمدید بین پنل‌ها و جعبه پاداش) اضافه کردیم.{$codeLine}\n\nاگر خواستی برگردی، از دکمه پایین راحت تمدید یا خرید کن 👇";
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🔄 تمدید / خرید مجدد', 'callback_data' => 'buy', 'style' => 'success']],
            ]], JSON_UNESCAPED_UNICODE);
            if ($sendFn($uid, $msg, $kb)) {
                $recordNudge->execute([$uid, 'winback', $code, $pctWin, $now]);
                $stats['stages']['winback']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // Helper keyboard builder for service-scoped 1-tap ISP speed micro-survey
    if (is_file(__DIR__ . '/SlaGuarantee.php')) {
        require_once __DIR__ . '/SlaGuarantee.php';
    }
    $buildSurveyIspKb = static function (int $panelId, int $catId): string {
        $pfx = ($panelId > 0 && $catId > 0) ? "svcsurv_isp_{$panelId}_{$catId}_" : "svcsurv_isp_0_0_";
        return json_encode([
            'inline_keyboard' => [
                [
                    ['text' => '🔵 همراه اول', 'callback_data' => $pfx . 'mci', 'style' => 'primary'],
                    ['text' => '🟡 ایرانسل', 'callback_data' => $pfx . 'irancell', 'style' => 'primary'],
                ],
                [
                    ['text' => '🟣 رایتل', 'callback_data' => $pfx . 'rightel', 'style' => 'primary'],
                    ['text' => '🟠 شاتل', 'callback_data' => $pfx . 'shatel', 'style' => 'primary'],
                ],
                [
                    ['text' => '🟢 مخابرات', 'callback_data' => $pfx . 'tci', 'style' => 'primary'],
                    ['text' => '🌐 سایر', 'callback_data' => $pfx . 'other', 'style' => 'primary'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
    };

    // STAGE 6: Post-Test Speed & ISP Survey (2h - 72h after test account, personalized to user's service)
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT i.id_user, i.Service_location, i.name_product
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND (i.price_product = 0 OR i.price_product = '0')
              AND i.time_sell REGEXP '^[0-9]+$'
              AND CAST(i.time_sell AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'survey_test')
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - (72 * 3600), PDO::PARAM_INT);
        $st->bindValue(2, $now - 7200, PDO::PARAM_INT);
        $st->bindValue(3, min($remaining, 4), PDO::PARAM_INT);
        $st->execute();
        $seenTestUsers = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            $uid = (string) $invRow['id_user'];
            if (isset($seenTestUsers[$uid]) || $remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $seenTestUsers[$uid] = true;
            $scope = function_exists('sla_resolve_invoice_scope') ? sla_resolve_invoice_scope($pdo, $invRow) : ['panel_id' => 0, 'cat_id' => 0, 'service_label' => 'اکانت تست'];
            $svcLbl = htmlspecialchars((string) $scope['service_label'], ENT_QUOTES, 'UTF-8');
            $msg = "سلام 👋\n\nیه ثانیه وقت بذار بگو سرعت <b>اکانت تست ({$svcLbl})</b> روی اینترنتت چطور بود؟\nرأی تو مستقیم روی <b>گواهی کیفیت SLA همین سرویس</b> ثبت میشه 👇\n\nاول اپراتورت رو انتخاب کن:";
            if ($sendFn($uid, $msg, $buildSurveyIspKb((int) $scope['panel_id'], (int) $scope['cat_id']))) {
                $recordNudge->execute([$uid, 'survey_test', '', 0, $now]);
                $stats['stages']['survey_test']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    // STAGE 7: Post-Purchase Speed & ISP Survey (24h - 14d after paid service, personalized to user's service)
    if ($remaining > 0) {
        $st = $pdo->prepare("
            SELECT i.id_user, i.Service_location, i.name_product
            FROM invoice i
            INNER JOIN user u ON u.id = i.id_user
            WHERE u.User_Status = 'Active'
              AND i.price_product > 0
              AND i.Status = 'active'
              AND i.time_sell REGEXP '^[0-9]+$'
              AND CAST(i.time_sell AS UNSIGNED) BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM conversion_nudges n WHERE n.user_id = i.id_user AND n.stage = 'survey_paid')
            ORDER BY CAST(i.time_sell AS UNSIGNED) DESC
            LIMIT ?
        ");
        $st->bindValue(1, $now - (14 * 86400), PDO::PARAM_INT);
        $st->bindValue(2, $now - 86400, PDO::PARAM_INT);
        $st->bindValue(3, min($remaining, 4), PDO::PARAM_INT);
        $st->execute();
        $seenPaidUsers = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            $uid = (string) $invRow['id_user'];
            if (isset($seenPaidUsers[$uid]) || $remaining <= 0 || $recentlyNudged($uid)) {
                continue;
            }
            $seenPaidUsers[$uid] = true;
            $scope = function_exists('sla_resolve_invoice_scope') ? sla_resolve_invoice_scope($pdo, $invRow) : ['panel_id' => 0, 'cat_id' => 0, 'service_label' => 'سرویس شما'];
            $svcLbl = htmlspecialchars((string) $scope['service_label'], ENT_QUOTES, 'UTF-8');
            $msg = "سلام رفیق 👋\n\nالان که با سرویس <b>{$svcLbl}</b> کار کردی، سرعت و پایداریش روی اینترنتت چطوره؟\nرأی تو مستقیم روی <b>گواهی شفافیت SLA همین سرویس</b> ثبت میشه 👇\n\nاول اپراتورت رو انتخاب کن:";
            if ($sendFn($uid, $msg, $buildSurveyIspKb((int) $scope['panel_id'], (int) $scope['cat_id']))) {
                $recordNudge->execute([$uid, 'survey_paid', '', 0, $now]);
                $stats['stages']['survey_paid']++;
                $stats['sent_total']++;
                $remaining--;
            }
        }
    }

    return $stats;
}

/**
 * Build the nightly HTML report for the dedicated Campaign & Conversion topic.
 */
function conversion_build_daily_campaign_report(PDO $pdo, int $windowSec = 86400): string
{
    conversion_ensure_schema($pdo);
    conversion_attribute_conversions($pdo);

    $now = time();
    $since = $now - $windowSec;
    $dateStr = function_exists('jdate') ? jdate('Y/m/d H:i', $now) : date('Y-m-d H:i', $now);

    $out = "📈 <b>گزارش روزانه کمپین‌ها و موتور تبدیل مشتری</b>\n"
        . "🗓 تاریخ: <code>{$dateStr}</code>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n";

    // 1. Promo deep-link campaigns (?start=promo_<CODE>)
    $out .= "🎯 <b>کمپین‌های لینک اختصاصی (Promo):</b>\n";
    $hasPromo = false;
    if (is_file(__DIR__ . '/PromoCampaign.php')) {
        require_once __DIR__ . '/PromoCampaign.php';
    }
    if (function_exists('promo_list_campaigns')) {
        $allPromoUsers = function_exists('config_all') ? config_all('promo_user') : [];
        foreach (promo_list_campaigns() as $c) {
            $hasPromo = true;
            $code = strtoupper((string) ($c['code'] ?? ''));
            $title = htmlspecialchars((string) ($c['title'] ?? $code), ENT_QUOTES, 'UTF-8');
            $pct = (int) ($c['discount_pct'] ?? 0);
            $active = !empty($c['active']) && ((int) ($c['expires_at'] ?? 0) === 0 || (int) $c['expires_at'] > $now);
            $claims = (int) ($c['used_count'] ?? 0);

            // Find users who claimed this code
            $uids = [];
            foreach ($allPromoUsers as $uid => $raw) {
                $d = json_decode((string) $raw, true);
                if (is_array($d) && strtoupper((string) ($d['code'] ?? '')) === $code) {
                    $uids[] = (string) $uid;
                }
            }
            $buyers24 = 0;
            $rev24 = 0;
            $buyersAll = 0;
            $revAll = 0;
            if (!empty($uids)) {
                $in = implode(',', array_fill(0, count($uids), '?'));
                $stAll = $pdo->prepare("SELECT COUNT(DISTINCT id_user) b, COALESCE(SUM(price_product),0) r FROM invoice WHERE price_product > 0 AND id_user IN ($in)");
                $stAll->execute($uids);
                $rAll = $stAll->fetch(PDO::FETCH_ASSOC) ?: ['b' => 0, 'r' => 0];
                $buyersAll = (int) $rAll['b'];
                $revAll = (int) $rAll['r'];

                $st24 = $pdo->prepare("SELECT COUNT(DISTINCT id_user) b, COALESCE(SUM(price_product),0) r FROM invoice WHERE price_product > 0 AND id_user IN ($in) AND time_sell REGEXP '^[0-9]+$' AND CAST(time_sell AS UNSIGNED) >= ?");
                $st24->execute(array_merge($uids, [$since]));
                $r24 = $st24->fetch(PDO::FETCH_ASSOC) ?: ['b' => 0, 'r' => 0];
                $buyers24 = (int) $r24['b'];
                $rev24 = (int) $r24['r'];
            }
            $convPct = $claims > 0 ? round(($buyersAll * 100) / $claims, 1) : 0.0;
            $stIcon = $active ? '🟢 فعال' : '🔴 پایان‌یافته';
            $out .= "• <b>{$title}</b> (<code>{$code}</code> | {$pct}% | {$stIcon})\n"
                . "  ├ کل کلیک/فعال‌سازی: <b>{$claims}</b> | کل خریداران: <b>{$buyersAll}</b> (<b>{$convPct}%</b>)\n"
                . "  ├ فروش کل: <b>" . number_format($revAll) . "</b> ت\n"
                . "  └ ۲۴ ساعت اخیر: <b>{$buyers24}</b> خریدار — <b>" . number_format($rev24) . "</b> ت\n";
        }
    }
    if (!$hasPromo) {
        $out .= "• هیچ کمپین لینک اختصاصی ثبت نشده.\n";
    }

    // 2. Automated Non-Buyer Conversion Engine stats
    $out .= "\n🤖 <b>موتور تبدیل خودکار نخریده‌ها:</b>\n";
    $stageLabels = [
        'abandoned_pay'  => '🛒 سبد رهاشده',
        'test_to_paid'   => '🧪 تبدیل تست به خرید',
        'wallet_remind'  => '💰 یادآوری اعتبار کیف‌پول',
        'first_buy_disc' => '🎁 تخفیف خرید اول',
        'winback'        => '🔄 بازگشت مشتری قدیمی',
    ];

    $totSent24 = 0;
    $totConv24 = 0;
    $totRev24  = 0;
    $totSentAll = 0;
    $totConvAll = 0;
    $totRevAll  = 0;

    foreach ($stageLabels as $stKey => $stName) {
        $qAll = $pdo->prepare("SELECT COUNT(*) s, SUM(CASE WHEN converted_at > 0 THEN 1 ELSE 0 END) c, COALESCE(SUM(converted_amount),0) r FROM conversion_nudges WHERE stage = ?");
        $qAll->execute([$stKey]);
        $a = $qAll->fetch(PDO::FETCH_ASSOC) ?: ['s' => 0, 'c' => 0, 'r' => 0];

        $q24 = $pdo->prepare("SELECT SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) s, SUM(CASE WHEN converted_at >= ? THEN 1 ELSE 0 END) c, COALESCE(SUM(CASE WHEN converted_at >= ? THEN converted_amount ELSE 0 END),0) r FROM conversion_nudges WHERE stage = ?");
        $q24->execute([$since, $since, $since, $stKey]);
        $d = $q24->fetch(PDO::FETCH_ASSOC) ?: ['s' => 0, 'c' => 0, 'r' => 0];

        $sAll = (int) $a['s'];
        $cAll = (int) $a['c'];
        $rAll = (int) $a['r'];
        $s24  = (int) ($d['s'] ?? 0);
        $c24  = (int) ($d['c'] ?? 0);
        $r24  = (int) ($d['r'] ?? 0);

        $totSentAll += $sAll;
        $totConvAll += $cAll;
        $totRevAll  += $rAll;
        $totSent24  += $s24;
        $totConv24  += $c24;
        $totRev24   += $r24;

        $pctAll = $sAll > 0 ? round(($cAll * 100) / $sAll, 1) : 0.0;
        $out .= "• {$stName}: امروز <b>{$s24}</b> پیام / <b>{$c24}</b> خرید | کل: <b>{$cAll}/{$sAll}</b> ({$pctAll}%) — <b>" . number_format($rAll) . "</b> ت\n";
    }

    $overallPct = $totSentAll > 0 ? round(($totConvAll * 100) / $totSentAll, 1) : 0.0;
    $out .= "\n📊 <b>جمع کل موتور تبدیل:</b>\n"
        . "• ۲۴ ساعت اخیر: <b>{$totSent24}</b> پیام ⬅️ <b>{$totConv24}</b> خریدار — <b>" . number_format($totRev24) . "</b> ت\n"
        . "• کل تا امروز: <b>{$totSentAll}</b> پیام ⬅️ <b>{$totConvAll}</b> خریدار (<b>{$overallPct}%</b>) — <b>" . number_format($totRevAll) . "</b> ت";

    return $out;
}
