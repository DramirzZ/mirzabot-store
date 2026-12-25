<?php
declare(strict_types=1);

/**
 * Channel Post Builder with Colored Inline Buttons (Telegram Bot API 9.4 styles)
 * Lets administrators compose text/photo/video posts with colored deep-link or custom URL buttons,
 * preview them live in chat, and publish directly to any channel where the bot is an admin.
 */

function cpb_state_path(string $adminId): string
{
    return rtrim(sys_get_temp_dir(), '/\\') . '/mirza_cpb_' . preg_replace('/\D/', '', $adminId) . '.json';
}

function cpb_load_state(string $adminId): array
{
    $file = cpb_state_path($adminId);
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function cpb_save_state(string $adminId, array $state): void
{
    @file_put_contents(cpb_state_path($adminId), json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function cpb_clear_state(string $adminId): void
{
    $file = cpb_state_path($adminId);
    if (is_file($file)) {
        @unlink($file);
    }
}

function cpb_bot_username(): string
{
    global $usernamebot;
    $u = ltrim(trim((string) ($usernamebot ?? '')), '@');
    if ($u !== '') {
        return $u;
    }
    $me = telegram('getMe', []);
    return ltrim(trim((string) ($me['result']['username'] ?? '')), '@');
}

function cpb_build_post_markup(array $buttons, int $perRow = 1): ?string
{
    if (empty($buttons)) {
        return null;
    }
    $rows = [];
    $current = [];
    $perRow = ($perRow === 2) ? 2 : 1;
    foreach ($buttons as $b) {
        $btn = [
            'text' => (string) ($b['text'] ?? 'کلیک کنید'),
            'url'  => (string) ($b['url'] ?? 'https://t.me/'),
        ];
        $style = (string) ($b['style'] ?? '');
        if (in_array($style, ['success', 'primary', 'danger'], true)) {
            $btn['style'] = $style;
        }
        $current[] = $btn;
        if (count($current) >= $perRow) {
            $rows[] = $current;
            $current = [];
        }
    }
    if (!empty($current)) {
        $rows[] = $current;
    }
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
}

function cpb_send_post_to_chat(string $targetChatId, array $state): array
{
    $mediaType = (string) ($state['media_type'] ?? 'text');
    $text = (string) ($state['text'] ?? '');
    $fileId = (string) ($state['file_id'] ?? '');
    $markup = cpb_build_post_markup((array) ($state['buttons'] ?? []), (int) ($state['per_row'] ?? 1));

    if ($mediaType === 'photo' && $fileId !== '') {
        $payload = [
            'chat_id'    => $targetChatId,
            'photo'      => $fileId,
            'caption'    => $text,
            'parse_mode' => 'HTML',
        ];
        if ($markup !== null) {
            $payload['reply_markup'] = $markup;
        }
        return telegram('sendPhoto', $payload);
    }

    if ($mediaType === 'video' && $fileId !== '') {
        $payload = [
            'chat_id'    => $targetChatId,
            'video'      => $fileId,
            'caption'    => $text,
            'parse_mode' => 'HTML',
        ];
        if ($markup !== null) {
            $payload['reply_markup'] = $markup;
        }
        return telegram('sendVideo', $payload);
    }

    $payload = [
        'chat_id'                  => $targetChatId,
        'text'                     => $text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($markup !== null) {
        $payload['reply_markup'] = $markup;
    }
    return telegram('sendMessage', $payload);
}

function cpb_send_preview_and_controls(string $adminId, array $state): void
{
    cpb_send_post_to_chat($adminId, $state);

    $target = (string) ($state['target_channel'] ?? '');
    $targetLabel = $target === '__self__'
        ? 'همین چت (فقط ساخت پست برای فوروارد)'
        : htmlspecialchars($target, ENT_QUOTES, 'UTF-8');
    $btnCount = count((array) ($state['buttons'] ?? []));
    $perRow = ((int) ($state['per_row'] ?? 1) === 2) ? 2 : 1;
    $layoutLabel = $perRow === 2 ? '۲ دکمه در هر ردیف' : '۱ دکمه در هر ردیف';

    $ctrlText = "🛠 <b>پیش‌نمایش پست بالا آماده است</b>\n\n"
        . "📢 مقصد: <code>{$targetLabel}</code>\n"
        . "🔘 تعداد دکمه‌ها: <b>{$btnCount}</b> | چیدمان: <b>{$layoutLabel}</b>\n\n"
        . "از دکمه‌های زیر دکمه رنگی اضافه کنید یا مستقیماً منتشر نمایید:";

    $publishLabel = $target === '__self__' ? '✅ ذخیره و پایان (پست بالا آماده فوروارد است)' : '🚀 انتشار در کانال';

    $kb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '🟢 + دکمه تست رایگان', 'callback_data' => 'cpb_add_preset_test', 'style' => 'success'],
                ['text' => '🟢 + دکمه خرید سرویس', 'callback_data' => 'cpb_add_preset_buy', 'style' => 'success'],
            ],
            [
                ['text' => '🔵 + ورود به ربات', 'callback_data' => 'cpb_add_preset_start', 'style' => 'primary'],
                ['text' => '🔵 + آموزش اتصال', 'callback_data' => 'cpb_add_preset_help', 'style' => 'primary'],
            ],
            [
                ['text' => '➕ دکمه دلخواه (متن + لینک + رنگ)', 'callback_data' => 'cpb_add_custom', 'style' => 'primary'],
            ],
            [
                ['text' => '🔀 تغییر چیدمان (' . ($perRow === 2 ? 'ستونی' : 'ردیفی') . ')', 'callback_data' => 'cpb_toggle_layout', 'style' => 'primary'],
                ['text' => '🗑 حذف آخرین دکمه', 'callback_data' => 'cpb_pop_btn', 'style' => 'danger'],
            ],
            [
                ['text' => $publishLabel, 'callback_data' => 'cpb_publish', 'style' => 'success'],
            ],
            [
                ['text' => '✏️ تغییر متن/رسانه', 'callback_data' => 'cpb_edit_content', 'style' => 'primary'],
                ['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger'],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    sendmessage($adminId, $ctrlText, $kb, 'HTML');
}

function cpb_show_channel_picker(PDO $pdo, string $adminId): void
{
    $rows = [];
    try {
        $chRows = $pdo->query("SELECT link FROM channels WHERE link IS NOT NULL AND link != '' LIMIT 6")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($chRows as $ch) {
            $ch = trim((string) $ch);
            if ($ch === '') {
                continue;
            }
            if ($ch[0] !== '@' && !str_starts_with($ch, '-100')) {
                $ch = '@' . ltrim($ch, '@');
            }
            $rows[] = [['text' => '📢 ' . $ch, 'callback_data' => 'cpb_ch_' . $ch, 'style' => 'success']];
        }
    } catch (Throwable $e) {
        // channels table optional
    }

    $rows[] = [['text' => '📤 ساخت پست در همین چت (بدون ارسال به کانال)', 'callback_data' => 'cpb_ch___self__', 'style' => 'primary']];
    $rows[] = [['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']];

    $txt = "📢 <b>پست‌ساز کانال با دکمه شیشه‌ای رنگی</b>\n\n"
        . "کانال مقصد را از لیست زیر انتخاب کنید یا آیدی کانال (مثل <code>@MyChannel</code> یا آیدی عددی <code>-100...</code>) را ارسال نمایید.\n\n"
        . "⚠️ ربات باید در کانال مقصد <b>ادمین (با دسترسی ارسال پیام)</b> باشد.";

    sendmessage($adminId, $txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE), 'HTML');
}

function channel_post_builder_handle(
    PDO $pdo,
    array $adminrulecheck,
    array $user,
    string $from_id,
    string $text,
    string $datain,
    $keyboardadmin
): bool {
    if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
        return false;
    }

    global $update, $photoid, $videoid, $caption;
    $step = (string) ($user['step'] ?? '');

    // Entry trigger
    if ($text === '📢 پست‌ساز کانال' || $datain === 'cpb_start') {
        cpb_clear_state($from_id);
        step('cpb_target', $from_id);
        cpb_show_channel_picker($pdo, $from_id);
        return true;
    }

    // Cancel from anywhere inside builder
    if ($datain === 'cpb_cancel') {
        cpb_clear_state($from_id);
        step('home', $from_id);
        sendmessage($from_id, "❌ ساخت پست لغو شد.", $keyboardadmin, 'HTML');
        return true;
    }

    // Channel selection via button
    if (str_starts_with($datain, 'cpb_ch_')) {
        $target = trim(substr($datain, 7));
        if ($target === '') {
            return true;
        }
        $state = cpb_load_state($from_id);
        $state['target_channel'] = $target;
        $state['buttons'] = $state['buttons'] ?? [];
        $state['per_row'] = $state['per_row'] ?? 1;
        cpb_save_state($from_id, $state);
        step('cpb_content', $from_id);
        $kb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
        sendmessage(
            $from_id,
            "✍️ <b>متن، عکس یا ویدیوی پست را ارسال کنید:</b>\n\n"
            . "• می‌توانید عکس یا ویدیو همراه با کپشن بفرستید.\n"
            . "• فرمت HTML (مثل <code>&lt;b&gt;بولد&lt;/b&gt;</code>) پشتیبانی می‌شود.",
            $kb,
            'HTML'
        );
        return true;
    }

    // Edit content
    if ($datain === 'cpb_edit_content') {
        step('cpb_content', $from_id);
        $kb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, "✏️ متن، عکس یا ویدیوی جدید پست را ارسال کنید:", $kb, 'HTML');
        return true;
    }

    // Quick preset buttons
    if (str_starts_with($datain, 'cpb_add_preset_')) {
        $preset = substr($datain, 15);
        $state = cpb_load_state($from_id);
        if (empty($state['text']) && empty($state['file_id'])) {
            sendmessage($from_id, "⚠️ ابتدا متن یا رسانه پست را ارسال کنید.", null, 'HTML');
            return true;
        }
        $botU = cpb_bot_username();
        $map = [
            'test'  => ['text' => '🎁 دریافت اکانت تست رایگان', 'url' => 'https://t.me/' . $botU . '?start=usertest', 'style' => 'success'],
            'buy'   => ['text' => '🛍 خرید سرویس پرسرعت',       'url' => 'https://t.me/' . $botU . '?start=buy',      'style' => 'success'],
            'start' => ['text' => '🤖 ورود به ربات',             'url' => 'https://t.me/' . $botU . '?start=start',    'style' => 'primary'],
            'help'  => ['text' => '📚 آموزش اتصال',              'url' => 'https://t.me/' . $botU . '?start=help',     'style' => 'primary'],
        ];
        if (isset($map[$preset])) {
            $state['buttons'][] = $map[$preset];
            cpb_save_state($from_id, $state);
        }
        cpb_send_preview_and_controls($from_id, $state);
        return true;
    }

    // Toggle layout (1 vs 2 per row)
    if ($datain === 'cpb_toggle_layout') {
        $state = cpb_load_state($from_id);
        $state['per_row'] = ((int) ($state['per_row'] ?? 1) === 2) ? 1 : 2;
        cpb_save_state($from_id, $state);
        cpb_send_preview_and_controls($from_id, $state);
        return true;
    }

    // Remove last button
    if ($datain === 'cpb_pop_btn') {
        $state = cpb_load_state($from_id);
        if (!empty($state['buttons'])) {
            array_pop($state['buttons']);
            cpb_save_state($from_id, $state);
        }
        cpb_send_preview_and_controls($from_id, $state);
        return true;
    }

    // Start custom button wizard
    if ($datain === 'cpb_add_custom') {
        step('cpb_custom_text', $from_id);
        $kb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, "📝 <b>عنوان روی دکمه را ارسال کنید:</b>\nمثال: <code>⚡ تست و خرید فوری</code>", $kb, 'HTML');
        return true;
    }

    // Custom button target selection via quick deep-link button
    if (str_starts_with($datain, 'cpb_ctarget_')) {
        $tKey = substr($datain, 12);
        $botU = cpb_bot_username();
        $urlMap = [
            'test'  => 'https://t.me/' . $botU . '?start=usertest',
            'buy'   => 'https://t.me/' . $botU . '?start=buy',
            'start' => 'https://t.me/' . $botU . '?start=start',
            'help'  => 'https://t.me/' . $botU . '?start=help',
        ];
        if (isset($urlMap[$tKey])) {
            $state = cpb_load_state($from_id);
            $state['draft_btn']['url'] = $urlMap[$tKey];
            cpb_save_state($from_id, $state);
            step('cpb_custom_color', $from_id);
            cpb_ask_button_color($from_id);
        }
        return true;
    }

    // Custom button color selection
    if (str_starts_with($datain, 'cpb_ccolor_')) {
        $color = substr($datain, 11);
        $state = cpb_load_state($from_id);
        $draft = (array) ($state['draft_btn'] ?? []);
        if (!empty($draft['text']) && !empty($draft['url'])) {
            $btn = [
                'text' => (string) $draft['text'],
                'url'  => (string) $draft['url'],
            ];
            if (in_array($color, ['success', 'primary', 'danger'], true)) {
                $btn['style'] = $color;
            }
            $state['buttons'][] = $btn;
            unset($state['draft_btn']);
            cpb_save_state($from_id, $state);
        }
        step('cpb_preview', $from_id);
        cpb_send_preview_and_controls($from_id, $state);
        return true;
    }

    // Publish post to channel
    if ($datain === 'cpb_publish') {
        $state = cpb_load_state($from_id);
        $target = (string) ($state['target_channel'] ?? '');
        if ($target === '') {
            sendmessage($from_id, "⚠️ مقصد پست مشخص نیست. دوباره شروع کنید.", $keyboardadmin, 'HTML');
            cpb_clear_state($from_id);
            step('home', $from_id);
            return true;
        }
        if ($target === '__self__') {
            cpb_clear_state($from_id);
            step('home', $from_id);
            sendmessage($from_id, "✅ پست بالا آماده است و می‌توانید مستقیماً آن را به کانال فوروارد کنید.", $keyboardadmin, 'HTML');
            return true;
        }

        $res = cpb_send_post_to_chat($target, $state);
        if (!empty($res['ok'])) {
            cpb_clear_state($from_id);
            step('home', $from_id);
            $msgId = (int) ($res['result']['message_id'] ?? 0);
            sendmessage(
                $from_id,
                "✅ <b>پست با موفقیت در کانال منتشر شد!</b>\n\n📢 کانال: <code>" . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . "</code>\n🆔 شناسه پیام: <code>{$msgId}</code>",
                $keyboardadmin,
                'HTML'
            );
        } else {
            $err = htmlspecialchars((string) ($res['description'] ?? 'خطای ناشناخته تلگرام'), ENT_QUOTES, 'UTF-8');
            sendmessage(
                $from_id,
                "❌ <b>ارسال به کانال ناموفق بود:</b>\n<code>{$err}</code>\n\nمطمئن شوید ربات در کانال ادمین با دسترسی ارسال پیام است.",
                null,
                'HTML'
            );
        }
        return true;
    }

    // Text / media steps
    if ($datain === '' && $step === 'cpb_target') {
        $target = trim($text);
        if ($target === '' || (!str_starts_with($target, '@') && !preg_match('/^-100\d{5,}$/', $target))) {
            sendmessage($from_id, "⚠️ آیدی کانال نامعتبر است. مثال: <code>@MyChannel</code> یا <code>-1001234567890</code>", null, 'HTML');
            return true;
        }
        $state = ['target_channel' => $target, 'buttons' => [], 'per_row' => 1];
        cpb_save_state($from_id, $state);
        step('cpb_content', $from_id);
        $kb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']]]], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, "✍️ <b>متن، عکس یا ویدیوی پست را ارسال کنید:</b>", $kb, 'HTML');
        return true;
    }

    if ($datain === '' && $step === 'cpb_content') {
        $state = cpb_load_state($from_id);
        if (!empty($photoid)) {
            $state['media_type'] = 'photo';
            $state['file_id'] = (string) $photoid;
            $state['text'] = (string) ($caption ?? '');
        } elseif (!empty($videoid)) {
            $state['media_type'] = 'video';
            $state['file_id'] = (string) $videoid;
            $state['text'] = (string) ($caption ?? '');
        } elseif (trim($text) !== '') {
            $state['media_type'] = 'text';
            $state['file_id'] = '';
            $state['text'] = $text;
        } else {
            sendmessage($from_id, "⚠️ لطفاً متن، عکس یا ویدیو ارسال کنید.", null, 'HTML');
            return true;
        }
        cpb_save_state($from_id, $state);
        step('cpb_preview', $from_id);
        cpb_send_preview_and_controls($from_id, $state);
        return true;
    }

    if ($datain === '' && $step === 'cpb_custom_text') {
        $btnLabel = trim($text);
        if ($btnLabel === '') {
            sendmessage($from_id, "⚠️ عنوان دکمه نمی‌تواند خالی باشد.", null, 'HTML');
            return true;
        }
        $state = cpb_load_state($from_id);
        $state['draft_btn'] = ['text' => $btnLabel];
        cpb_save_state($from_id, $state);
        step('cpb_custom_target', $from_id);
        $kb = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => '🎁 دریافت تست رایگان', 'callback_data' => 'cpb_ctarget_test', 'style' => 'success'],
                    ['text' => '🛍 خرید سرویس', 'callback_data' => 'cpb_ctarget_buy', 'style' => 'success'],
                ],
                [
                    ['text' => '🤖 ورود به ربات', 'callback_data' => 'cpb_ctarget_start', 'style' => 'primary'],
                    ['text' => '📚 آموزش اتصال', 'callback_data' => 'cpb_ctarget_help', 'style' => 'primary'],
                ],
                [['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']],
            ],
        ], JSON_UNESCAPED_UNICODE);
        sendmessage(
            $from_id,
            "🔗 <b>مقصد دکمه «" . htmlspecialchars($btnLabel, ENT_QUOTES, 'UTF-8') . "» را انتخاب کنید:</b>\n\n"
            . "می‌توانید یکی از گزینه‌های آماده زیر را بزنید یا هر لینک دلخواه (<code>https://...</code>) را ارسال کنید:",
            $kb,
            'HTML'
        );
        return true;
    }

    if ($datain === '' && $step === 'cpb_custom_target') {
        $url = trim($text);
        if (!preg_match('#^https?://#i', $url)) {
            sendmessage($from_id, "⚠️ لینک باید با <code>https://</code> شروع شود یا از دکمه‌های آماده بالا انتخاب کنید.", null, 'HTML');
            return true;
        }
        $state = cpb_load_state($from_id);
        $state['draft_btn']['url'] = $url;
        cpb_save_state($from_id, $state);
        step('cpb_custom_color', $from_id);
        cpb_ask_button_color($from_id);
        return true;
    }

    return false;
}

function cpb_ask_button_color(string $adminId): void
{
    $kb = json_encode([
        'inline_keyboard' => [
            [
                ['text' => '🟢 سبز (Success)', 'callback_data' => 'cpb_ccolor_success', 'style' => 'success'],
                ['text' => '🔵 آبی (Primary)', 'callback_data' => 'cpb_ccolor_primary', 'style' => 'primary'],
            ],
            [
                ['text' => '🔴 قرمز (Danger)', 'callback_data' => 'cpb_ccolor_danger', 'style' => 'danger'],
                ['text' => '⚪ بدون رنگ', 'callback_data' => 'cpb_ccolor_none'],
            ],
            [['text' => '❌ انصراف', 'callback_data' => 'cpb_cancel', 'style' => 'danger']],
        ],
    ], JSON_UNESCAPED_UNICODE);
    sendmessage($adminId, "🎨 <b>رنگ دکمه شیشه‌ای را انتخاب کنید:</b>", $kb, 'HTML');
}
