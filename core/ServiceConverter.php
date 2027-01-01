<?php
declare(strict_types=1);

/**
 * Full Service-to-Service Converter
 * Calculates live pro-rata remaining credit from panel API (volume & time),
 * applies admin-configurable conversion fee (default 5%) and per-day time price (default 500 Toman/day),
 * supports exact fractional GB conversion (e.g. 2.50 GB), creates new service atomically before removing old one.
 */

function service_converter_settings(): array
{
    $enabled = function_exists('config_get') ? ((string) config_get('setting', 'convert_enabled', '1') === '1') : true;
    $feePct = function_exists('config_get') ? max(0, min(50, (int) config_get('setting', 'convert_fee_pct', '5'))) : 5;
    $dayPrice = function_exists('config_get') ? max(0, (int) config_get('setting', 'convert_day_price', '500')) : 500;
    return [
        'enabled'   => $enabled,
        'fee_pct'   => $feePct,
        'day_price' => $dayPrice,
    ];
}

function service_converter_state_path(string $userId): string
{
    return rtrim(sys_get_temp_dir(), '/\\') . '/mirza_conv_' . preg_replace('/\D/', '', $userId) . '.json';
}

function service_converter_save_state(string $userId, array $st): void
{
    @file_put_contents(service_converter_state_path($userId), json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function service_converter_load_state(string $userId): array
{
    $f = service_converter_state_path($userId);
    if (!is_file($f)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function service_converter_clear_state(string $userId): void
{
    $f = service_converter_state_path($userId);
    if (is_file($f)) {
        @unlink($f);
    }
}

/**
 * Calculate live pro-rata remaining value of an active paid invoice.
 */
function service_converter_estimate_credit(PDO $pdo, array $invoice, array $panelUserOut): array
{
    $cfg = service_converter_settings();
    $paidPrice = (int) ($invoice['price_product'] ?? 0);
    $invStatus = strtolower((string) ($invoice['Status'] ?? ''));
    if ($paidPrice <= 0 || !in_array($invStatus, ['active', 'send_on_hold'], true)) {
        return ['ok' => false, 'reason' => 'not_convertible'];
    }
    $panelStatus = strtolower((string) ($panelUserOut['status'] ?? ''));
    if (!in_array($panelStatus, ['active', 'on_hold'], true)) {
        return ['ok' => false, 'reason' => 'panel_not_active'];
    }

    $dataLimit = (float) ($panelUserOut['data_limit'] ?? 0);
    $usedTraffic = (float) ($panelUserOut['used_traffic'] ?? 0);
    $expireTs = (int) ($panelUserOut['expire'] ?? 0);
    $totalDays = (int) ($invoice['Service_time'] ?? 0);

    $volRatio = 1.0;
    $hasVolLimit = $dataLimit > 0;
    if ($hasVolLimit) {
        $remBytes = max(0.0, $dataLimit - $usedTraffic);
        $volRatio = min(1.0, $remBytes / $dataLimit);
    }

    $timeRatio = 1.0;
    $hasTimeLimit = ($expireTs > 0 && $totalDays > 0);
    if ($panelStatus === 'on_hold') {
        // Service not activated yet: full unused time & volume credit
        $timeRatio = 1.0;
        $effectiveRatio = $hasVolLimit ? $volRatio : 1.0;
    } else {
        if ($hasTimeLimit) {
            $remSec = max(0, $expireTs - time());
            $totalSec = max(86400, $totalDays * 86400);
            $timeRatio = min(1.0, $remSec / $totalSec);
        }

        if ($hasVolLimit && $hasTimeLimit) {
            $effectiveRatio = min($volRatio, $timeRatio);
        } elseif ($hasVolLimit) {
            $effectiveRatio = $volRatio;
        } elseif ($hasTimeLimit) {
            $effectiveRatio = $timeRatio;
        } else {
            $effectiveRatio = 0.0;
        }
    }

    $grossToman = (int) floor($paidPrice * $effectiveRatio);
    $feeToman = (int) round($grossToman * $cfg['fee_pct'] / 100);
    $netToman = max(0, $grossToman - $feeToman);

    return [
        'ok'          => $netToman >= 2000,
        'reason'      => $netToman >= 2000 ? 'ok' : 'too_low',
        'paid_price'  => $paidPrice,
        'vol_ratio'   => $volRatio,
        'time_ratio'  => $timeRatio,
        'gross_toman' => $grossToman,
        'fee_pct'     => $cfg['fee_pct'],
        'fee_toman'   => $feeToman,
        'net_toman'   => $netToman,
    ];
}

/**
 * Available conversion target categories/panels derived from live active products & panels.
 */
function service_converter_targets(PDO $pdo): array
{
    $targets = [];

    // 1. VIP (unlimited duration, per-GB from custom volume or 10GB plan)
    $vipPanel = select('marzban_panel', '*', 'name_panel', 'vip', 'select');
    if (is_array($vipPanel) && ($vipPanel['status'] ?? '') === 'active') {
        $vp = $pdo->query("SELECT code_product, price_product, Volume_constraint, is_custom_volume FROM product WHERE Location = 'vip' AND category = '👑+½بها' AND status_product != 'disable' ORDER BY is_custom_volume DESC, CAST(Volume_constraint AS UNSIGNED) ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($vp) {
            $perGb = !empty($vp['is_custom_volume']) ? (int) $vp['price_product'] : max(1000, (int) round(((int) $vp['price_product']) / max(1, (int) $vp['Volume_constraint'])));
            $targets['vip_half'] = [
                'id'         => 'vip_half',
                'label'      => '👑 VIP نیم‌بها (زمان نامحدود)',
                'panel_name' => 'vip',
                'code_prod'  => (string) $vp['code_product'],
                'price_gb'   => $perGb,
                'timed'      => false,
                'cat_name'   => '👑+½بها',
            ];
        }
    }

    // 2. Economy Volume (timed)
    $ecoPanel = select('marzban_panel', '*', 'name_panel', 'Economy', 'select');
    if (is_array($ecoPanel) && ($ecoPanel['status'] ?? '') === 'active') {
        $ep = $pdo->query("SELECT code_product, price_product FROM product WHERE Location = 'Economy' AND category = 'حجمی' AND is_custom_volume = 1 AND Service_time = '30' AND status_product != 'disable' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $ecoRate = $ep ? (int) $ep['price_product'] : 2500;
        $ecoCode = $ep ? (string) $ep['code_product'] : 'cv_eco_vol';
        $targets['eco_vol'] = [
            'id'         => 'eco_vol',
            'label'      => '⚡ حجمی اقتصادی (همه لوکیشن‌ها)',
            'panel_name' => 'Economy',
            'code_prod'  => $ecoCode,
            'price_gb'   => max(1000, $ecoRate),
            'timed'      => true,
            'cat_name'   => 'حجمی',
        ];

        // 3. Single-Location countries
        if (is_file(__DIR__ . '/TestQuotaManager.php')) {
            require_once __DIR__ . '/TestQuotaManager.php';
            foreach (test_quota_singleloc_countries($pdo) as $sc) {
                $cid = (int) $sc['id'];
                $cp = $pdo->prepare("SELECT code_product, price_product FROM product WHERE Location = 'Economy' AND category = ? AND is_custom_volume = 1 AND Service_time = '30' AND status_product != 'disable' LIMIT 1");
                $cp->execute([(string) $sc['remark']]);
                $cpRow = $cp->fetch(PDO::FETCH_ASSOC);
                $rate = $cpRow ? (int) $cpRow['price_product'] : 4000;
                $code = $cpRow ? (string) $cpRow['code_product'] : (string) $sc['sample_code'];
                $targets['sl_' . $cid] = [
                    'id'         => 'sl_' . $cid,
                    'label'      => (string) $sc['remark'],
                    'panel_name' => 'Economy',
                    'code_prod'  => $code,
                    'price_gb'   => max(1000, $rate),
                    'timed'      => true,
                    'cat_name'   => (string) $sc['remark'],
                    'is_sl'      => true,
                ];
            }
        }
    }

    // Generic fallback for any fresh installation with custom panel names
    if (empty($targets)) {
        try {
            $activePanels = $pdo->query("SELECT code_panel, name_panel FROM marzban_panel WHERE status = 'active' ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($activePanels as $ap) {
                $pName = (string) $ap['name_panel'];
                $pCode = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $ap['code_panel']);
                $pr = $pdo->prepare("SELECT code_product, price_product, Volume_constraint, Service_time, is_custom_volume FROM product WHERE (Location = ? OR Location = '/all') AND status_product != 'disable' AND CAST(price_product AS UNSIGNED) > 0 ORDER BY is_custom_volume DESC, CAST(Volume_constraint AS UNSIGNED) ASC LIMIT 1");
                $pr->execute([$pName]);
                $prRow = $pr->fetch(PDO::FETCH_ASSOC);
                if (!$prRow) {
                    continue;
                }
                $perGb = !empty($prRow['is_custom_volume'])
                    ? (int) $prRow['price_product']
                    : max(1000, (int) round(((int) $prRow['price_product']) / max(1, (float) $prRow['Volume_constraint'])));
                $isTimed = (int) ($prRow['Service_time'] ?? 30) > 0;
                $targets['pnl_' . $pCode] = [
                    'id'         => 'pnl_' . $pCode,
                    'label'      => '⚡ ' . $pName . ($isTimed ? '' : ' (زمان نامحدود)'),
                    'panel_name' => $pName,
                    'code_prod'  => (string) $prRow['code_product'],
                    'price_gb'   => max(1000, $perGb),
                    'timed'      => $isTimed,
                    'cat_name'   => '',
                ];
            }
        } catch (Throwable $e) {
        }
    }

    return $targets;
}

function service_converter_show_confirm(string $fromId, int $msgId, array $st, array $target, int $days, bool $edit = true): void
{
    $cfg = service_converter_settings();
    $netCredit = (int) $st['net_toman'];
    $timeCost = $target['timed'] ? ($days * $cfg['day_price']) : 0;
    $volBudget = $netCredit - $timeCost;

    if ($volBudget < (int) round($target['price_gb'] * 0.5)) {
        $minNeed = $timeCost + (int) round($target['price_gb'] * 0.5);
        $errTxt = "⚠️ <b>اعتبار باقی‌مانده برای {$days} روز کافی نیست!</b>\n\n"
            . "💰 اعتبار خالص شما: <b>" . number_format($netCredit) . " تومان</b>\n"
            . "⏳ هزینه {$days} روز زمان: <b>" . number_format($timeCost) . " تومان</b>\n"
            . "📌 حداقل اعتبار لازم (با ۰.۵ گیگ حجم): <b>" . number_format($minNeed) . " تومان</b>\n\n"
            . "لطفاً تعداد روز کمتری انتخاب کنید یا سرویس دیگری برگزینید.";
        $kb = json_encode(['inline_keyboard' => [
            [['text' => '🔙 انتخاب مدت / سرویس دیگر', 'callback_data' => 'conv_start_' . $st['id_invoice'], 'style' => 'primary']],
            [['text' => '❌ انصراف', 'callback_data' => 'conv_cancel_' . $st['id_invoice'], 'style' => 'danger']],
        ]], JSON_UNESCAPED_UNICODE);
        if ($edit && $msgId > 0) {
            Editmessagetext($fromId, $msgId, $errTxt, $kb);
        } else {
            sendmessage($fromId, $errTxt, $kb, 'HTML');
        }
        return;
    }

    $exactGb = round($volBudget / $target['price_gb'], 2);
    $st['target_id'] = $target['id'];
    $st['days'] = $target['timed'] ? $days : 0;
    $st['time_cost'] = $timeCost;
    $st['target_gb'] = $exactGb;
    service_converter_save_state($fromId, $st);

    $durLbl = $target['timed'] ? ("<b>{$days} روز</b> (هزینه زمان: " . number_format($timeCost) . " تومان)") : "<b>نامحدود (رایگان)</b>";
    $txt = "🔄 <b>پیش‌نمایش تبدیل سرویس</b>\n\n"
        . "📤 <b>سرویس فعلی (حذف می‌شود):</b> <code>" . htmlspecialchars((string) $st['old_username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "📥 <b>سرویس جدید:</b> <b>" . htmlspecialchars((string) $target['label'], ENT_QUOTES, 'UTF-8') . "</b>\n\n"
        . "💵 ارزش خام باقی‌مانده: <b>" . number_format((int) $st['gross_toman']) . " تومان</b>\n"
        . "📉 کارمزد تبدیل ({$st['fee_pct']}٪): <b>" . number_format((int) $st['fee_toman']) . " تومان</b>\n"
        . "💳 اعتبار خالص: <b>" . number_format($netCredit) . " تومان</b>\n\n"
        . "⏳ مدت زمان جدید: {$durLbl}\n"
        . "📊 حجم دقیق محاسبه‌شده: <b>{$exactGb} گیگابایت</b> (نرخ هر گیگ: " . number_format((int) $target['price_gb']) . " تومان)\n\n"
        . "⚠️ با تایید، سرویس قبلی حذف و سرویس جدید به‌صورت آنی تحویل داده می‌شود:";

    $kb = json_encode([
        'inline_keyboard' => [
            [['text' => '✅ تایید و تبدیل آنی سرویس', 'callback_data' => 'conv_exec_' . $st['id_invoice'], 'style' => 'success']],
            [['text' => '🔙 بازگشت و تغییر انتخاب', 'callback_data' => 'conv_start_' . $st['id_invoice'], 'style' => 'primary']],
            [['text' => '❌ انصراف', 'callback_data' => 'conv_cancel_' . $st['id_invoice'], 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);

    if ($edit && $msgId > 0) {
        Editmessagetext($fromId, $msgId, $txt, $kb);
    } else {
        sendmessage($fromId, $txt, $kb, 'HTML');
    }
}

function service_converter_handle(
    PDO $pdo,
    $ManagePanel,
    array $user,
    array $setting,
    string $from_id,
    string $text,
    string $datain,
    int $message_id
): bool {
    global $admin_ids;
    $isAdminActor = isset($admin_ids) && is_array($admin_ids) && in_array($from_id, $admin_ids);
    $cfg = service_converter_settings();
    $step = (string) ($user['step'] ?? '');

    // Cancel
    if (preg_match('/^conv_cancel_([A-Za-z0-9_\-]+)$/', $datain, $m)) {
        $prevSt = service_converter_load_state($from_id);
        $isAdmFlow = !empty($prevSt['is_admin_flow']);
        service_converter_clear_state($from_id);
        step('home', $from_id);
        $backCb = $isAdmFlow ? ('manageinvoice_' . $m[1]) : ('product_' . $m[1]);
        $kb = json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت به سرویس', 'callback_data' => $backCb, 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE);
        Editmessagetext($from_id, $message_id, "❌ تبدیل سرویس لغو شد.", $kb);
        return true;
    }

    // Step 1: Start conversion -> calculate live value & pick target (User OR Admin, Active OR on_hold)
    if (preg_match('/^conv_start_([A-Za-z0-9_\-]+)$/', $datain, $m)) {
        if (!$cfg['enabled'] && !$isAdminActor) {
            sendmessage($from_id, "⛔ قابلیت تبدیل سرویس در حال حاضر غیرفعال است.", null, 'HTML');
            return true;
        }
        $invId = $m[1];
        $inv = select('invoice', '*', 'id_invoice', $invId, 'select');
        if (!is_array($inv) || ((string) ($inv['id_user'] ?? '') !== $from_id && !$isAdminActor)) {
            return true;
        }
        $isAdmFlow = ($isAdminActor && (string) ($inv['id_user'] ?? '') !== $from_id);
        $pOut = $ManagePanel->DataUser($inv['Service_location'], $inv['username']);
        $est = service_converter_estimate_credit($pdo, $inv, is_array($pOut) ? $pOut : []);
        if (!$est['ok']) {
            $msg = ($est['reason'] === 'too_low')
                ? "⚠️ ارزش باقی‌مانده این سرویس کمتر از حداقل مجاز (۲,۰۰۰ تومان) است و امکان تبدیل ندارد."
                : "⚠️ فقط سرویس‌های خریداری‌شده و فعال (یا در انتظار اولین اتصال) قابل تبدیل هستند.";
            $backCb = $isAdmFlow ? ('manageinvoice_' . $invId) : ('product_' . $invId);
            $kb = json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => $backCb, 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, $msg, $kb);
            return true;
        }

        $st = [
            'id_invoice'    => $invId,
            'owner_user_id' => (string) $inv['id_user'],
            'is_admin_flow' => $isAdmFlow,
            'old_username'  => (string) $inv['username'],
            'old_panel'     => (string) $inv['Service_location'],
            'old_product'   => (string) $inv['name_product'],
            'gross_toman'   => $est['gross_toman'],
            'fee_pct'       => $est['fee_pct'],
            'fee_toman'     => $est['fee_toman'],
            'net_toman'     => $est['net_toman'],
        ];
        service_converter_save_state($from_id, $st);
        step('home', $from_id);

        $targets = service_converter_targets($pdo);
        $rows = [];
        if (isset($targets['vip_half'])) {
            $t = $targets['vip_half'];
            $gbPreview = round($est['net_toman'] / $t['price_gb'], 2);
            $rows[] = [['text' => "{$t['label']} ≈ {$gbPreview} گیگ", 'callback_data' => 'conv_tgt_vip_half', 'style' => 'success']];
        }
        if (isset($targets['eco_vol'])) {
            $t = $targets['eco_vol'];
            $rows[] = [['text' => "{$t['label']} (هر گیگ " . number_format($t['price_gb']) . " ت)", 'callback_data' => 'conv_tgt_eco_vol', 'style' => 'primary']];
        }
        $hasSl = false;
        foreach ($targets as $t) {
            if (!empty($t['is_sl'])) {
                $hasSl = true;
                break;
            }
        }
        if ($hasSl) {
            $rows[] = [['text' => '📍 سرویس تک‌لوکیشن (انتخاب کشور)', 'callback_data' => 'conv_sl_list', 'style' => 'primary']];
        }
        $rows[] = [['text' => '❌ انصراف و بازگشت', 'callback_data' => 'conv_cancel_' . $invId, 'style' => 'danger']];

        $txt = "🔄 <b>تبدیل سرویس به پلن دیگر</b>\n\n"
            . "🏷 سرویس فعلی: <code>" . htmlspecialchars((string) $inv['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
            . "💵 ارزش باقی‌مانده: <b>" . number_format($est['gross_toman']) . " تومان</b>\n"
            . "📉 کارمزد تبدیل ({$est['fee_pct']}٪): <b>" . number_format($est['fee_toman']) . " تومان</b>\n"
            . "✅ <b>اعتبار خالص قابل تبدیل: " . number_format($est['net_toman']) . " تومان</b>\n\n"
            . "📌 سرویس مقصد را انتخاب کنید (برای سرویس‌های زمان‌دار، هر روز <b>" . number_format($cfg['day_price']) . " تومان</b> محاسبه می‌شود):";
        Editmessagetext($from_id, $message_id, $txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
        return true;
    }

    // Single-location country picker for conversion
    if ($datain === 'conv_sl_list') {
        $st = service_converter_load_state($from_id);
        if (empty($st['id_invoice'])) {
            return true;
        }
        $targets = service_converter_targets($pdo);
        $rows = [];
        $cur = [];
        foreach ($targets as $tid => $t) {
            if (empty($t['is_sl'])) {
                continue;
            }
            $cur[] = ['text' => $t['label'], 'callback_data' => 'conv_tgt_' . $tid, 'style' => 'success'];
            if (count($cur) === 2) {
                $rows[] = $cur;
                $cur = [];
            }
        }
        if (!empty($cur)) {
            $rows[] = $cur;
        }
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 'conv_start_' . $st['id_invoice'], 'style' => 'danger']];
        Editmessagetext($from_id, $message_id, "📍 <b>کشور مقصد برای تبدیل سرویس را انتخاب کنید:</b>", json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
        return true;
    }

    // Step 2: Target selected -> if untimed show confirm, if timed ask duration
    if (preg_match('/^conv_tgt_([a-z0-9_]+)$/', $datain, $m)) {
        $st = service_converter_load_state($from_id);
        $targets = service_converter_targets($pdo);
        $tid = $m[1];
        if (empty($st['id_invoice']) || !isset($targets[$tid])) {
            return true;
        }
        $target = $targets[$tid];
        if (!$target['timed']) {
            service_converter_show_confirm($from_id, $message_id, $st, $target, 0, true);
            return true;
        }

        $st['target_id'] = $tid;
        service_converter_save_state($from_id, $st);
        step('conv_custom_days', $from_id);

        $dp = $cfg['day_price'];
        $rows = [
            [
                ['text' => '📅 ۱۵ روز (' . number_format(15 * $dp) . ' ت)', 'callback_data' => 'conv_days_15', 'style' => 'primary'],
                ['text' => '📅 ۳۰ روز (' . number_format(30 * $dp) . ' ت)', 'callback_data' => 'conv_days_30', 'style' => 'success'],
            ],
            [
                ['text' => '📅 ۶۰ روز (' . number_format(60 * $dp) . ' ت)', 'callback_data' => 'conv_days_60', 'style' => 'primary'],
                ['text' => '📅 ۹۰ روز (' . number_format(90 * $dp) . ' ت)', 'callback_data' => 'conv_days_90', 'style' => 'primary'],
            ],
            [['text' => '🔙 بازگشت', 'callback_data' => 'conv_start_' . $st['id_invoice'], 'style' => 'danger']],
        ];
        $txt = "⏳ <b>مدت زمان سرویس جدید (" . htmlspecialchars($target['label'], ENT_QUOTES, 'UTF-8') . ") را انتخاب کنید:</b>\n\n"
            . "💰 اعتبار خالص شما: <b>" . number_format((int) $st['net_toman']) . " تومان</b>\n"
            . "📌 هزینه هر روز: <b>" . number_format($dp) . " تومان</b> | باقی‌مانده به حجم تبدیل می‌شود.\n\n"
            . "می‌توانید از دکمه‌های زیر انتخاب کنید یا <b>تعداد روز دلخواه (۱ تا ۳۶۵)</b> را تایپ و ارسال کنید:";
        Editmessagetext($from_id, $message_id, $txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE));
        return true;
    }

    // Step 3a: Preset duration clicked
    if (preg_match('/^conv_days_(\d+)$/', $datain, $m)) {
        $st = service_converter_load_state($from_id);
        $targets = service_converter_targets($pdo);
        $tid = (string) ($st['target_id'] ?? '');
        if (empty($st['id_invoice']) || !isset($targets[$tid])) {
            return true;
        }
        step('home', $from_id);
        service_converter_show_confirm($from_id, $message_id, $st, $targets[$tid], max(1, min(365, (int) $m[1])), true);
        return true;
    }

    // Step 3b: Custom days typed by user
    if ($datain === '' && $step === 'conv_custom_days') {
        $days = (int) preg_replace('/\D/', '', strtr($text, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']));
        if ($days < 1 || $days > 365) {
            sendmessage($from_id, "⚠️ لطفاً یک عدد بین ۱ تا ۳۶۵ (تعداد روز) ارسال کنید.", null, 'HTML');
            return true;
        }
        $st = service_converter_load_state($from_id);
        $targets = service_converter_targets($pdo);
        $tid = (string) ($st['target_id'] ?? '');
        if (empty($st['id_invoice']) || !isset($targets[$tid])) {
            step('home', $from_id);
            return true;
        }
        step('home', $from_id);
        service_converter_show_confirm($from_id, 0, $st, $targets[$tid], $days, false);
        return true;
    }

    // Step 4: Execute atomic conversion
    if (preg_match('/^conv_exec_([A-Za-z0-9_\-]+)$/', $datain, $m)) {
        $st = service_converter_load_state($from_id);
        $targets = service_converter_targets($pdo);
        $tid = (string) ($st['target_id'] ?? '');
        $invId = $m[1];
        if (empty($st['id_invoice']) || $st['id_invoice'] !== $invId || !isset($targets[$tid])) {
            sendmessage($from_id, "⚠️ جلسه تبدیل منقضی شده است؛ لطفاً دوباره تلاش کنید.", null, 'HTML');
            return true;
        }
        $inv = select('invoice', '*', 'id_invoice', $invId, 'select');
        $ownerId = is_array($inv) ? (string) ($inv['id_user'] ?? '') : '';
        $invStLow = is_array($inv) ? strtolower((string) ($inv['Status'] ?? '')) : '';
        if (!is_array($inv) || ($ownerId !== $from_id && !$isAdminActor) || !in_array($invStLow, ['active', 'send_on_hold'], true)) {
            service_converter_clear_state($from_id);
            sendmessage($from_id, "⚠️ این سرویس دیگر فعال نیست یا قبلاً تبدیل شده است.", null, 'HTML');
            return true;
        }
        $ownerRow = ($ownerId === $from_id) ? $user : (select('user', '*', 'id', $ownerId, 'select') ?: ['username' => '', 'namecustom' => '']);
        $isAdmFlow = ($isAdminActor && $ownerId !== $from_id);
        $target = $targets[$tid];
        $days = (int) ($st['days'] ?? 0);
        $targetGb = (float) ($st['target_gb'] ?? 0);
        if ($targetGb < 0.5) {
            sendmessage($from_id, "⚠️ حجم محاسبه‌شده کمتر از ۰.۵ گیگابایت است.", null, 'HTML');
            return true;
        }

        $targetPanel = select('marzban_panel', '*', 'name_panel', $target['panel_name'], 'select');
        if (!is_array($targetPanel) || ($targetPanel['status'] ?? '') !== 'active') {
            sendmessage($from_id, "⚠️ پنل مقصد در حال حاضر در دسترس نیست.", null, 'HTML');
            return true;
        }

        $newInvId = bin2hex(random_bytes(4));
        $newUsername = strtolower(generateUsername($ownerId, $targetPanel['MethodUsername'], $ownerRow['username'] ?? '', $newInvId, 'conv', $targetPanel['namecustom'] ?? '', $ownerRow['namecustom'] ?? ''));
        $chkExist = $ManagePanel->DataUser($target['panel_name'], $newUsername);
        if (isset($chkExist['username']) || rowExists('invoice', 'username', $newUsername)) {
            $newUsername = random_int(1000000, 9999999) . '_' . $newUsername;
        }

        $datac = [
            'expire'     => $days > 0 ? (time() + ($days * 86400)) : 0,
            'data_limit' => (int) round($targetGb * 1073741824),
            'from_id'    => $ownerId,
            'username'   => (string) ($ownerRow['username'] ?? ''),
            'type'       => 'convert',
        ];

        // 1) Create new service FIRST (never delete old if creation fails)
        $created = $ManagePanel->createUser($target['panel_name'], $target['code_prod'], $newUsername, $datac);
        if (!is_array($created) || empty($created['username'])) {
            sendmessage($from_id, "❌ خطا در ساخت سرویس جدید روی پنل مقصد. سرویس قبلی دست‌نخورده باقی ماند.", null, 'HTML');
            return true;
        }
        $newUsername = (string) $created['username'];

        // 2) Remove old service from old panel & mark old invoice converted
        try {
            $ManagePanel->RemoveUser($inv['Service_location'], $inv['username']);
        } catch (Throwable $e) {
            error_log('ServiceConverter RemoveUser warning: ' . $e->getMessage());
        }
        update('invoice', 'Status', 'converted', 'id_invoice', $invId);

        // 3) Record new active invoice under the actual service owner
        $newProdLabel = 'تبدیل به ' . $target['label'] . " ({$targetGb} گیگ)";
        $notif = json_encode(['volume' => false, 'time' => false]);
        $ins = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)");
        $ins->execute([$ownerId, $newInvId, $newUsername, time(), $target['panel_name'], $newProdLabel, (string) $st['net_toman'], (string) $targetGb, (string) $days, $notif]);

        service_converter_clear_state($from_id);
        deletemessage($from_id, $message_id);

        $subUrl = (string) ($created['subscription_url'] ?? '');
        $durStr = $days > 0 ? "{$days} روز" : "نامحدود";
        $doneText = "✅ <b>تبدیل سرویس با موفقیت انجام شد!</b>\n\n"
            . "📤 سرویس قبلی حذف شد: <code>" . htmlspecialchars((string) $inv['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
            . "📥 <b>سرویس جدید شما:</b>\n"
            . "👤 نام کاربری: <code>{$newUsername}</code>\n"
            . "📦 نوع: <b>" . htmlspecialchars($target['label'], ENT_QUOTES, 'UTF-8') . "</b>\n"
            . "📊 حجم: <b>{$targetGb} گیگابایت</b>\n"
            . "⏳ مدت زمان: <b>{$durStr}</b>\n\n"
            . "🔗 لینک اتصال جدید:\n<code>" . htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8') . "</code>";
        $doneKb = json_encode([
            'inline_keyboard' => [
                [['text' => '⚙️ مدیریت سرویس جدید', 'callback_data' => 'product_' . $newInvId, 'style' => 'success']],
                [['text' => '📚 آموزش اتصال', 'callback_data' => 'helpbtn', 'style' => 'primary']],
            ],
        ], JSON_UNESCAPED_UNICODE);

        // Deliver new service + QR to the customer ($ownerId)
        if ($subUrl !== '' && function_exists('generateQRCode')) {
            $qr = generateQRCode($subUrl, dirname(__DIR__) . '/images.jpg');
            if ($qr && is_file($qr)) {
                telegram('sendPhoto', [
                    'chat_id' => $ownerId,
                    'photo' => new CURLFile($qr),
                    'caption' => $doneText,
                    'parse_mode' => 'HTML',
                    'reply_markup' => $doneKb,
                ]);
                @unlink($qr);
            } else {
                sendmessage($ownerId, $doneText, $doneKb, 'HTML');
            }
        } else {
            sendmessage($ownerId, $doneText, $doneKb, 'HTML');
        }

        // If admin initiated conversion for a customer, send admin confirmation card too
        if ($isAdmFlow) {
            $admDone = "✅ <b>تبدیل سرویس کاربر <code>{$ownerId}</code> انجام شد و لینک جدید برای کاربر ارسال گردید.</b>\n\n"
                . "📤 قدیم: <code>" . htmlspecialchars((string) $inv['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "📥 جدید: <code>{$newUsername}</code> ({$target['label']} · {$targetGb}GB · {$durStr})\n"
                . ($subUrl !== '' ? "🔗 <code>" . htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8') . "</code>" : '');
            sendmessage($from_id, $admDone, json_encode(['inline_keyboard' => [[['text' => '⚙️ مدیریت سرویس جدید', 'callback_data' => 'manageinvoice_' . $newInvId, 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE), 'HTML');
        }

        // Report to admin group
        if (!empty($setting['Channel_Report'])) {
            $repTopic = config_get('topic', 'otherservice');
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $repTopic ?: null,
                'text' => "🔄 <b>گزارش تبدیل سرویس" . ($isAdmFlow ? " (توسط ادمین {$from_id})" : "") . "</b>\n\n"
                    . "👤 کاربر: <code>{$ownerId}</code>\n"
                    . "📤 قدیم: <code>{$inv['username']}</code> ({$inv['Service_location']})\n"
                    . "📥 جدید: <code>{$newUsername}</code> ({$target['label']})\n"
                    . "📊 حجم: <b>{$targetGb} گیگ</b> | ⏳ <b>{$durStr}</b>\n"
                    . "💰 اعتبار خالص: <b>" . number_format((int) $st['net_toman']) . " تومان</b> (کارمزد {$st['fee_pct']}٪)",
                'parse_mode' => 'HTML',
            ]);
        }
        return true;
    }

    return false;
}
