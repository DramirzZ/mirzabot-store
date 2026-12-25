<?php
declare(strict_types=1);

/**
 * Reusable Deep-Link Discount Campaigns (?start=promo_<CODE>)
 * Applies a time-limited percentage discount directly to user.pricediscount
 * and automatically restores the previous discount once the campaign expires or is deactivated.
 */

function promo_normalize_code(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', trim($code)));
}

function promo_get_campaign(string $code): ?array
{
    $code = promo_normalize_code($code);
    if ($code === '' || !function_exists('config_get')) {
        return null;
    }
    $raw = (string) config_get('promo_campaign', $code, '');
    if ($raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function promo_list_campaigns(): array
{
    if (!function_exists('config_all')) {
        return [];
    }
    $all = config_all('promo_campaign');
    $out = [];
    foreach ($all as $k => $raw) {
        $d = json_decode((string) $raw, true);
        if (is_array($d) && !empty($d['code'])) {
            $out[$d['code']] = $d;
        }
    }
    return $out;
}

function promo_save_campaign(array $camp): void
{
    if (!function_exists('config_set')) {
        return;
    }
    $code = promo_normalize_code((string) ($camp['code'] ?? ''));
    if ($code === '') {
        return;
    }
    $camp['code'] = $code;
    config_set('promo_campaign', $code, json_encode($camp, JSON_UNESCAPED_UNICODE));
}

function promo_delete_campaign(PDO $pdo, string $code): void
{
    $code = promo_normalize_code($code);
    if ($code === '') {
        return;
    }
    $pdo->prepare("DELETE FROM config WHERE scope = 'promo_campaign' AND name = ?")->execute([$code]);
    if (function_exists('config_cache_clear')) {
        config_cache_clear('promo_campaign');
    }
}

/**
 * Auto-expire a user's active campaign discount if its campaign ended or was paused.
 */
function promo_sync_user_discount(PDO $pdo, array &$user): void
{
    $uid = (string) ($user['id'] ?? '');
    if ($uid === '' || !function_exists('config_get')) {
        return;
    }
    $raw = (string) config_get('promo_user', $uid, '');
    if ($raw === '') {
        return;
    }
    $claim = json_decode($raw, true);
    if (!is_array($claim)) {
        return;
    }
    $code = (string) ($claim['code'] ?? '');
    $exp = (int) ($claim['expires_at'] ?? 0);
    $camp = $code !== '' ? promo_get_campaign($code) : null;
    $stillValid = is_array($camp) && !empty($camp['active']) && ($exp === 0 || time() <= $exp) && ((int) ($camp['expires_at'] ?? 0) === 0 || time() <= (int) $camp['expires_at']);
    if (!$stillValid) {
        $restore = max(0, (int) ($claim['prev_discount'] ?? 0));
        update('user', 'pricediscount', (string) $restore, 'id', $uid);
        $user['pricediscount'] = (string) $restore;
        $pdo->prepare("DELETE FROM config WHERE scope = 'promo_user' AND name = ?")->execute([$uid]);
        if (function_exists('config_cache_clear')) {
            config_cache_clear('promo_user');
        }
    }
}

/**
 * Activate a deep-link campaign discount for a user (?start=promo_<CODE>).
 */
function promo_claim_campaign(PDO $pdo, array &$user, string $code): array
{
    $uid = (string) ($user['id'] ?? '');
    $camp = promo_get_campaign($code);
    if (!$camp || empty($camp['active'])) {
        return ['ok' => false, 'reason' => 'not_found'];
    }
    $exp = (int) ($camp['expires_at'] ?? 0);
    if ($exp > 0 && time() > $exp) {
        return ['ok' => false, 'reason' => 'expired', 'campaign' => $camp];
    }

    $pct = max(1, min(90, (int) ($camp['discount_pct'] ?? 0)));
    $existingRaw = (string) config_get('promo_user', $uid, '');
    $existing = $existingRaw !== '' ? json_decode($existingRaw, true) : null;
    $alreadyClaimed = is_array($existing) && (($existing['code'] ?? '') === $camp['code']);

    $prevDiscount = is_array($existing)
        ? (int) ($existing['prev_discount'] ?? 0)
        : (int) ($user['pricediscount'] ?? 0);
    $appliedPct = max($prevDiscount, $pct);

    update('user', 'pricediscount', (string) $appliedPct, 'id', $uid);
    $user['pricediscount'] = (string) $appliedPct;

    config_set('promo_user', $uid, json_encode([
        'code'          => $camp['code'],
        'discount_pct'  => $pct,
        'prev_discount' => $prevDiscount,
        'expires_at'    => $exp,
        'claimed_at'    => time(),
    ], JSON_UNESCAPED_UNICODE));

    if (!$alreadyClaimed) {
        $camp['used_count'] = (int) ($camp['used_count'] ?? 0) + 1;
        promo_save_campaign($camp);
    }

    return [
        'ok'          => true,
        'already'     => $alreadyClaimed,
        'discount'    => $appliedPct,
        'campaign'    => $camp,
    ];
}

function promo_admin_handle(
    PDO $pdo,
    array $adminrulecheck,
    array $user,
    string $from_id,
    string $text,
    string $datain,
    int $message_id,
    $keyboardadmin
): bool {
    if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
        return false;
    }
    global $usernamebot;
    $botU = ltrim(trim((string) ($usernamebot ?? '')), '@');
    $step = (string) ($user['step'] ?? '');

    if ($text === '🎁 کمپین تخفیف لینکی' || $datain === 'promo_adm_list') {
        step('home', $from_id);
        $camps = promo_list_campaigns();
        $rows = [];
        $txt = "🎁 <b>مدیریت کمپین‌های تخفیف لینکی</b>\n\n"
            . "هر کاربر روی لینک کمپین کلیک کند، درصد تخفیف به‌صورت خودکار روی تمام محصولات برایش فعال می‌شود و پس از پایان مهلت خودکار برمی‌گردد.\n\n";
        if (empty($camps)) {
            $txt .= "هنوز کمپینی ساخته نشده است.";
        } else {
            foreach ($camps as $c) {
                $st = !empty($c['active']) && ((int) ($c['expires_at'] ?? 0) === 0 || time() <= (int) $c['expires_at']);
                $ic = $st ? '🟢' : '⏸';
                $remH = ((int) ($c['expires_at'] ?? 0) > time()) ? round(((int) $c['expires_at'] - time()) / 3600) . 'h' : (((int) ($c['expires_at'] ?? 0) === 0) ? '∞' : 'منقضی');
                $rows[] = [[
                    'text' => "{$ic} {$c['code']} ({$c['discount_pct']}٪ | {$remH} | 👥" . (int) ($c['used_count'] ?? 0) . ")",
                    'callback_data' => 'promo_adm_view_' . $c['code'],
                    'style' => $st ? 'success' : 'danger',
                ]];
            }
        }
        $rows[] = [['text' => '➕ ساخت کمپین تخفیف جدید', 'callback_data' => 'promo_adm_new', 'style' => 'primary']];
        $rows[] = [['text' => '🔙 بازگشت به منوی ادمین', 'callback_data' => 'admin', 'style' => 'danger']];
        $kb = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
        if ($datain === 'promo_adm_list') {
            Editmessagetext($from_id, $message_id, $txt, $kb);
        } else {
            sendmessage($from_id, $txt, $kb, 'HTML');
        }
        return true;
    }

    if ($datain === 'promo_adm_new') {
        step('promo_adm_create', $from_id);
        $kb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'promo_adm_list', 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
        sendmessage(
            $from_id,
            "➕ <b>ساخت کمپین تخفیف لینکی جدید</b>\n\n"
            . "اطلاعات را با جداکننده <code>|</code> ارسال کنید:\n"
            . "<code>کد انگلیسی | درصد تخفیف | مدت به ساعت (۰=نامحدود) | عنوان کمپین</code>\n\n"
            . "مثال:\n<code>XMAS2026 | 20 | 72 | 🎄 جشنواره کریسمس</code>",
            $kb,
            'HTML'
        );
        return true;
    }

    if ($datain === '' && $step === 'promo_adm_create') {
        $parts = array_map('trim', explode('|', $text, 4));
        if (count($parts) < 3) {
            sendmessage($from_id, "❌ فرمت اشتباه است. مثال:\n<code>XMAS2026 | 20 | 72 | 🎄 جشنواره کریسمس</code>", null, 'HTML');
            return true;
        }
        $code = promo_normalize_code($parts[0]);
        $pct = max(1, min(90, (int) $parts[1]));
        $hours = max(0, (int) $parts[2]);
        $title = $parts[3] ?? ('🎁 کمپین ' . $code);
        if ($code === '') {
            sendmessage($from_id, "❌ کد کمپین باید شامل حروف/اعداد انگلیسی باشد.", null, 'HTML');
            return true;
        }
        $camp = [
            'code'         => $code,
            'title'        => $title,
            'discount_pct' => $pct,
            'expires_at'   => $hours > 0 ? (time() + ($hours * 3600)) : 0,
            'active'       => true,
            'used_count'   => 0,
        ];
        promo_save_campaign($camp);
        step('home', $from_id);
        $link = "https://t.me/{$botU}?start=promo_{$code}";
        $kb = json_encode([
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک کمپین', 'copy_text' => ['text' => $link], 'style' => 'success']],
                [['text' => '🎁 لیست کمپین‌ها', 'callback_data' => 'promo_adm_list', 'style' => 'primary']],
            ],
        ], JSON_UNESCAPED_UNICODE);
        sendmessage(
            $from_id,
            "✅ <b>کمپین «" . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "» ساخته شد!</b>\n\n"
            . "🏷 کد: <code>{$code}</code> | 📉 تخفیف: <b>{$pct}٪</b> | ⏳ مدت: <b>" . ($hours > 0 ? "{$hours} ساعت" : 'نامحدود') . "</b>\n\n"
            . "🔗 <b>لینک آماده برای دکمه پست کانال:</b>\n<code>{$link}</code>",
            $kb,
            'HTML'
        );
        return true;
    }

    if (preg_match('/^promo_adm_(view|toggle|del)_([A-Za-z0-9_\-]+)$/', $datain, $pm)) {
        $act = $pm[1];
        $code = promo_normalize_code($pm[2]);
        if ($act === 'del') {
            promo_delete_campaign($pdo, $code);
            Editmessagetext($from_id, $message_id, "🗑 کمپین <code>{$code}</code> حذف شد.", json_encode(['inline_keyboard' => [[['text' => '🔙 لیست کمپین‌ها', 'callback_data' => 'promo_adm_list', 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE));
            return true;
        }
        $camp = promo_get_campaign($code);
        if (!$camp) {
            return true;
        }
        if ($act === 'toggle') {
            $camp['active'] = empty($camp['active']);
            promo_save_campaign($camp);
        }
        $isAct = !empty($camp['active']);
        $link = "https://t.me/{$botU}?start=promo_{$code}";
        $expTxt = ((int) ($camp['expires_at'] ?? 0) > 0) ? date('Y-m-d H:i', (int) $camp['expires_at']) : 'نامحدود';
        $txt = "🎁 <b>" . htmlspecialchars((string) $camp['title'], ENT_QUOTES, 'UTF-8') . "</b>\n\n"
            . "🏷 کد: <code>{$code}</code>\n"
            . "📉 تخفیف: <b>{$camp['discount_pct']}٪</b>\n"
            . "👥 تعداد فعال‌سازی: <b>" . (int) ($camp['used_count'] ?? 0) . "</b>\n"
            . "⏳ انقضا: <code>{$expTxt}</code>\n"
            . "📌 وضعیت: <b>" . ($isAct ? 'فعال 🟢' : 'متوقف ⏸') . "</b>\n\n"
            . "🔗 <b>لینک دکمه کانال:</b>\n<code>{$link}</code>";
        $kb = json_encode([
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک کمپین', 'copy_text' => ['text' => $link], 'style' => 'success']],
                [
                    ['text' => $isAct ? '⏸ توقف کمپین' : '▶️ فعال‌سازی کمپین', 'callback_data' => 'promo_adm_toggle_' . $code, 'style' => $isAct ? 'danger' : 'success'],
                    ['text' => '🗑 حذف کمپین', 'callback_data' => 'promo_adm_del_' . $code, 'style' => 'danger'],
                ],
                [['text' => '🔙 بازگشت به لیست کمپین‌ها', 'callback_data' => 'promo_adm_list', 'style' => 'primary']],
            ],
        ], JSON_UNESCAPED_UNICODE);
        Editmessagetext($from_id, $message_id, $txt, $kb);
        return true;
    }

    return false;
}
