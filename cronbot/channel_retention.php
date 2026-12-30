<?php
/**
 * Cron Job: Channel Retention Automation (Nightly Gift Code Drop + Weekly Friday 3x 10GB Giveaway)
 * Schedule: every 15 minutes (idempotent per IRST day / ISO week)
 * - Nightly 22:00 IRST: Creates a real gift code (default 35,000 Toman, first 3 users) and posts to public channel.
 * - Weekly Friday 21:00 IRST: Picks 3 random active bot users who are STILL members of the public channel,
 *   awards each a 10GB/30d Economy service (with 31,000 Toman wallet fallback), DMs winners, logs to rewardreport,
 *   and announces winners in the channel.
 */
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

$now = time();
$irstTs = $now + 12600; // UTC+3:30
$irstDate = gmdate('Y-m-d', $irstTs);
$irstHour = (int) gmdate('G', $irstTs);
$irstDow  = (int) gmdate('N', $irstTs); // 5 = Friday
$irstWeek = gmdate('o-\WW', $irstTs);

// Resolve primary public channel
$chRow = $pdo->query("SELECT link, linkjoin FROM channels LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$channelId = trim((string) ($chRow['link'] ?? ''));
if ($channelId === '') {
    return;
}
$channelHandle = '';
if (!empty($chRow['linkjoin']) && preg_match('#t\.me/([A-Za-z0-9_]+)#', (string) $chRow['linkjoin'], $cm)) {
    $channelHandle = '@' . $cm[1];
}
$botUsername = trim((string) ($usernamebot ?? ''));
if ($botUsername === '') {
    $me = telegram('getMe', []);
    $botUsername = trim((string) ($me['result']['username'] ?? ''));
}

$setting = config_all('setting');

/* =========================================================================
 * 1. NIGHTLY GIFT CODE DROP (22:00 IRST)
 * ========================================================================= */
$dropEnabled = config_get('setting', 'nightly_drop_enabled', '1') !== '0';
$dropHour    = max(0, min(23, (int) config_get('setting', 'nightly_drop_hour', '22')));
$dropAmount  = max(5000, (int) config_get('setting', 'nightly_drop_amount', '35000'));
$dropLimit   = max(1, min(20, (int) config_get('setting', 'nightly_drop_limit', '3')));
$lastDropDay = (string) config_get('setting', 'nightly_drop_last_date', '');

if ($dropEnabled && $irstHour >= $dropHour && $lastDropDay !== $irstDate) {
    try {
        $giftCode = 'GIFT' . strtoupper(bin2hex(random_bytes(2)));
        $ins = $pdo->prepare("INSERT INTO discount (code, price, limituse, limitused) VALUES (?, ?, ?, '0')");
        $ins->execute([$giftCode, (string) $dropAmount, (string) $dropLimit]);

        $amtFmt = number_format($dropAmount);
        $msg = "🎁 <b>کد هدیه شبانه کانال! ({$amtFmt} تومان رایگان)</b>\n\n"
            . "برای <b>{$dropLimit} نفر اولی</b> که همین الان توی ربات بزننش 👇\n\n"
            . "🔑 کد هدیه:\n<code>{$giftCode}</code>\n\n"
            . "می‌تونی مستقیم روی خرید یا تمدید سرویس‌های ربات ازش استفاده کنی!\n"
            . "مسیر زدن کد توی ربات: حساب کاربری ⬅️ کد هدیه\n\n"
            . "هر شب ساعت {$dropHour} همینجا کد هدیه داریم، نوتیف کانال رو نبند 😉\n"
            . ($channelHandle !== '' ? $channelHandle : '');

        $kb = $botUsername !== '' ? json_encode([
            'inline_keyboard' => [
                [[
                    'text' => "🎁 زدن کد {$amtFmt} تومنی در ربات",
                    'url'  => "https://t.me/{$botUsername}?start=giftdrop",
                    'style' => 'success',
                ]],
            ],
        ], JSON_UNESCAPED_UNICODE) : null;

        $sent = telegram('sendMessage', [
            'chat_id' => $channelId,
            'text' => $msg,
            'parse_mode' => 'HTML',
            'reply_markup' => $kb,
        ]);

        if (!empty($sent['ok'])) {
            config_set('setting', 'nightly_drop_last_date', $irstDate);
            if (!empty($setting['Channel_Report'])) {
                $rwTopic = config_get('topic', 'rewardreport') ?: config_get('topic', 'otherreport');
                telegram('sendMessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $rwTopic,
                    'text' => "🎁 <b>کد هدیه شبانه در کانال منتشر شد</b>\n🔑 کد: <code>{$giftCode}</code>\n💰 مبلغ: <b>{$amtFmt} تومان</b> × <b>{$dropLimit} نفر</b>",
                    'parse_mode' => 'HTML',
                ]);
            }
        }
    } catch (Throwable $e) {
        error_log('channel_retention nightly drop error: ' . $e->getMessage());
    }
}

/* =========================================================================
 * 2. WEEKLY FRIDAY GIVEAWAY (3x 10GB Economy Services at 21:00 IRST)
 * ========================================================================= */
$wkEnabled  = config_get('setting', 'weekly_giveaway_enabled', '1') !== '0';
$wkHour     = max(0, min(23, (int) config_get('setting', 'weekly_giveaway_hour', '21')));
$wkCount    = max(1, min(10, (int) config_get('setting', 'weekly_giveaway_winners', '3')));
$wkFallback = max(10000, (int) config_get('setting', 'weekly_giveaway_fallback_toman', '30000'));
$lastWk     = (string) config_get('setting', 'weekly_giveaway_last_week', '');

if ($wkEnabled && $irstDow === 5 && $irstHour >= $wkHour && $lastWk !== $irstWeek) {
    try {
        // Sample random active users and verify live channel membership
        $cands = $pdo->query("SELECT id, username FROM user WHERE User_Status = 'Active' ORDER BY RAND() LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        $winners = [];
        foreach ($cands as $cand) {
            if (count($winners) >= $wkCount) {
                break;
            }
            $uid = (string) $cand['id'];
            $cm = telegram('getChatMember', ['chat_id' => $channelId, 'user_id' => $uid]);
            $st = (string) ($cm['result']['status'] ?? '');
            if (in_array($st, ['member', 'administrator', 'creator'], true)) {
                $winners[] = $cand;
            }
        }

        if (!empty($winners)) {
            $ManagePanel = new ManagePanel();
            $cfgPanelName = trim((string) config_get('setting', 'weekly_giveaway_panel', ''));
            $econPanel = $cfgPanelName !== '' ? select('marzban_panel', '*', 'name_panel', $cfgPanelName, 'select') : false;
            if (!$econPanel || ($econPanel['status'] ?? '') !== 'active') {
                $econPanel = $pdo->query("SELECT * FROM marzban_panel WHERE status = 'active' ORDER BY display_order ASC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
            $prodCode = 'usertest';
            if (is_array($econPanel) && !empty($econPanel['name_panel'])) {
                $spStmt = $pdo->prepare("SELECT code_product FROM product WHERE (Location = ? OR Location = '/all') AND status_product != 'disable' ORDER BY (Volume_constraint = 10 AND Service_time = 30) DESC, id ASC LIMIT 1");
                $spStmt->execute([(string) $econPanel['name_panel']]);
                $spCode = (string) ($spStmt->fetchColumn() ?: '');
                if ($spCode !== '') {
                    $prodCode = $spCode;
                }
            }

            $winnerLines = [];
            $adminLines = [];

            foreach ($winners as $idx => $w) {
                $uid = (string) $w['id'];
                $uName = trim((string) ($w['username'] ?? ''));
                $masked = $uName !== '' && $uName !== 'none'
                    ? '@' . mb_substr($uName, 0, max(2, (int) floor(mb_strlen($uName) / 2))) . '***'
                    : 'کاربر #' . substr($uid, -4);

                $awardedDirect = false;
                if ($econPanel) {
                    $svcUser = 'gift10g_' . substr($uid, -5) . '_' . random_int(10, 99);
                    $invId = 'gw' . bin2hex(random_bytes(3));
                    $created = $ManagePanel->createUser($econPanel['name_panel'], $prodCode, $svcUser, [
                        'expire'     => $now + (30 * 86400),
                        'data_limit' => 10 * 1073741824,
                        'from_id'    => $uid,
                        'username'   => $uName,
                        'type'       => 'buy',
                    ]);
                    if (is_array($created) && !empty($created['username'])) {
                        $awardedDirect = true;
                        $subLink = (string) ($created['subscription_url'] ?? '');
                        $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, 'هدیه قرعه‌کشی ۱۰ گیگ', '0', '10', '30', 'active', '{\"volume\":false,\"time\":false}')")
                            ->execute([$uid, $invId, (string) $created['username'], (string) $now, $econPanel['name_panel']]);

                        $dm = "🎉 <b>تبریک! برنده قرعه‌کشی هفتگی کانال شدی!</b>\n\n"
                            . "🎁 جایزه تو: <b>سرویس ۱۰ گیگابایت ۳۰ روزه رایگان</b>\n"
                            . "🏷 نام کاربری: <code>" . htmlspecialchars((string) $created['username'], ENT_QUOTES, 'UTF-8') . "</code>\n"
                            . ($subLink !== '' ? "\n🔗 لینک اتصال:\n<code>" . htmlspecialchars($subLink, ENT_QUOTES, 'UTF-8') . "</code>\n" : '')
                            . "\nمبارکت باشه ❤️";
                        telegram('sendMessage', ['chat_id' => $uid, 'text' => $dm, 'parse_mode' => 'HTML']);
                    }
                }

                if (!$awardedDirect) {
                    $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$wkFallback, $uid]);
                    $dm = "🎉 <b>تبریک! برنده قرعه‌کشی هفتگی کانال شدی!</b>\n\n"
                        . "🎁 مبلغ <b>" . number_format($wkFallback) . " تومان</b> (معادل یک سرویس ۱۰ گیگ ۳۰ روزه) به کیف‌پولت واریز شد ❤️";
                    telegram('sendMessage', ['chat_id' => $uid, 'text' => $dm, 'parse_mode' => 'HTML']);
                }

                $num = $idx + 1;
                $winnerLines[] = "{$num}. {$masked} — <b>۱۰ گیگابایت رایگان ✅</b>";
                $adminLines[] = "{$num}. <code>{$uid}</code> (" . ($uName !== '' ? '@' . $uName : '—') . ") — " . ($awardedDirect ? 'سرویس ۱۰ گیگ ساخته شد' : number_format($wkFallback) . ' ت کیف‌پول');
            }

            $chMsg = "🏆 <b>برندگان قرعه‌کشی هفتگی کانال مشخص شدند!</b>\n\n"
                . "بین اعضای فعال داخل کانال که ربات رو استارت زده بودن، این <b>{$wkCount} نفر</b> برنده سرویس <b>۱۰ گیگابایت ۳۰ روزه رایگان</b> شدند:\n\n"
                . implode("\n", $winnerLines) . "\n\n"
                . "جایزه هر ۳ نفر همین الان مستقیم به پی‌وی رباتشون ارسال شد 🎉\n\n"
                . "جمعه بعدی هم دوباره ۳ تا سرویس ۱۰ گیگ رایگان قرعه‌کشی می‌کنیم — فقط کافیه توی کانال بمونی و ربات رو استارت زده باشی 👇\n"
                . ($channelHandle !== '' ? $channelHandle : '');

            $kb = json_encode([
                'inline_keyboard' => [
                    [[
                        'text' => '🎁 استارت ربات برای قرعه‌کشی جمعه بعد',
                        'url'  => "https://t.me/{$botUsername}?start=giveaway",
                        'style' => 'success',
                    ]],
                ],
            ], JSON_UNESCAPED_UNICODE);

            $sent = telegram('sendMessage', [
                'chat_id' => $channelId,
                'text' => $chMsg,
                'parse_mode' => 'HTML',
                'reply_markup' => $kb,
            ]);

            if (!empty($sent['ok'])) {
                config_set('setting', 'weekly_giveaway_last_week', $irstWeek);
                if (!empty($setting['Channel_Report'])) {
                    $rwTopic = config_get('topic', 'rewardreport') ?: config_get('topic', 'otherreport');
                    telegram('sendMessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $rwTopic,
                        'text' => "🏆 <b>گزارش قرعه‌کشی هفتگی کانال ({$irstWeek})</b>\n\n" . implode("\n", $adminLines),
                        'parse_mode' => 'HTML',
                    ]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('channel_retention weekly giveaway error: ' . $e->getMessage());
    }
}
