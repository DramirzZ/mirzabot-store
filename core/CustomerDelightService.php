<?php
declare(strict_types=1);

require_once __DIR__ . '/DelightI18n.php';

/**
 * Customer Delight Service — Features 1, 2, 3, 6, 7:
 * 1. No-Lose Post-Purchase Reward Box (order_reward_boxes)
 * 2. Smart Volume Depletion Forecast & Monthly Connection Recap (service_usage_samples)
 * 3. Live Crowdsourced ISP Pulse (isp_pulse_votes)
 * 6. One-Tap Error & Subscription Link Scanner (before support ticket)
 * 7. Ready-to-Forward Gift / Beginner Delivery Card
 */

function delight_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $mig = __DIR__ . '/../db/migrations/036_creative_customer_features.php';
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

function delight_lang(?string $lang): string
{
    $l = strtolower(trim((string) $lang));
    return in_array($l, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $l : 'fa';
}

/* =========================================================================
 * FEATURE 1: NO-LOSE POST-PURCHASE REWARD BOX
 * ========================================================================= */

function delight_create_reward_box(PDO $pdo, string $invoiceId, string $userId): bool
{
    $invoiceId = trim($invoiceId);
    $userId = trim($userId);
    if ($invoiceId === '' || $userId === '') {
        return false;
    }
    if (function_exists('bot_feature_enabled') && !bot_feature_enabled('feature_reward_box', true)) {
        return false;
    }
    try {
        delight_ensure_schema($pdo);
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO order_reward_boxes (id_invoice, user_id, status, created_at)
            VALUES (?, ?, 'unopened', ?)
        ");
        $stmt->execute([$invoiceId, $userId, time()]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function delight_reward_box_button(string $invoiceId, string $lang = 'fa'): array
{
    $l = delight_lang($lang);
    $labels = [
        'fa' => '🎁 باز کردن جعبه پاداش این خرید',
        'en' => '🎁 Open Purchase Reward Box',
        'ar' => '🎁 افتح صندوق مكافأة هذا الشراء',
        'ru' => '🎁 Открыть коробку с бонусом',
        'zh' => '🎁 打开本次购买奖励盲盒',
    ];
    return [
        'text'          => $labels[$l] ?? $labels['fa'],
        'callback_data' => 'open_rbox_' . $invoiceId,
        'style'         => 'success',
    ];
}

/**
 * Open a reward box atomically (guaranteed win — never loses).
 *
 * @param callable(array $invoice, float $gb): array{ok:bool,error?:string}|null $addGbFn
 * @param callable(array $invoice, int $days): array{ok:bool,error?:string}|null $addDaysFn
 */
function delight_open_reward_box(PDO $pdo, string $invoiceId, string $userId, ?callable $addGbFn = null, ?callable $addDaysFn = null, string $lang = 'fa'): array
{
    $l = delight_lang($lang);
    delight_ensure_schema($pdo);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM order_reward_boxes WHERE id_invoice = ? FOR UPDATE");
        $stmt->execute([$invoiceId]);
        $box = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$box) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ((string) $box['user_id'] !== $userId) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ((string) $box['status'] === 'opened') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_opened', 'box' => $box];
        }

        $invStmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1");
        $invStmt->execute([$invoiceId]);
        $invoice = $invStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Economy-only bonus GB target: use purchased invoice if it is an Economy service with finite volume,
        // otherwise look for the user's latest active Economy service.
        $econInvoice = null;
        $isEconPanel = static function (array $inv): bool {
            $loc = strtolower(trim((string) ($inv['Service_location'] ?? '')));
            return $loc !== '' && strpos($loc, 'vip') === false && (float) ($inv['Volume'] ?? 0) > 0;
        };
        if (!empty($invoice) && $isEconPanel($invoice)) {
            $econInvoice = $invoice;
        } else {
            $eStmt = $pdo->prepare("
                SELECT * FROM invoice
                WHERE id_user = ? AND Status = 'active' AND Volume > 0 AND LOWER(Service_location) NOT LIKE '%vip%'
                ORDER BY time_sell DESC LIMIT 1
            ");
            $eStmt->execute([$userId]);
            $eRow = $eStmt->fetch(PDO::FETCH_ASSOC);
            if ($eRow) {
                $econInvoice = $eRow;
            }
        }

        // Weighted prize pool: higher value = strictly lower probability.
        // Categories: Discount codes (5%..25%), Economy bonus GB (1..5 GB), Wallet credit (5k..50k Toman).
        $maxGbCap = max(1, min(5, (int) (function_exists('config_get') ? config_get('setting', 'reward_box_gb_max', '5') : '5')));
        $maxWalletCap = max(5000, min(50000, (int) (function_exists('config_get') ? config_get('setting', 'reward_box_wallet_max', '50000') : '50000')));

        $pool = [
            // Discount codes (higher % -> lower weight)
            ['type' => 'discount', 'val' => 5,  'weight' => 18],
            ['type' => 'discount', 'val' => 10, 'weight' => 12],
            ['type' => 'discount', 'val' => 15, 'weight' => 7],
            ['type' => 'discount', 'val' => 20, 'weight' => 3],
            ['type' => 'discount', 'val' => 25, 'weight' => 1],
            // Wallet credits up to 50,000 Toman (higher amount -> lower weight)
            ['type' => 'wallet', 'val' => 5000,  'weight' => 14],
            ['type' => 'wallet', 'val' => 10000, 'weight' => 8],
            ['type' => 'wallet', 'val' => 20000, 'weight' => 4],
            ['type' => 'wallet', 'val' => 35000, 'weight' => 2],
            ['type' => 'wallet', 'val' => 50000, 'weight' => 1],
        ];
        // Filter wallet tiers by admin cap
        $pool = array_values(array_filter($pool, static fn($p) => $p['type'] !== 'wallet' || $p['val'] <= $maxWalletCap));

        // Add Economy-only bonus GB tiers (1..5 GB, higher GB -> lower weight) when user has an Economy service
        if ($econInvoice !== null && $addGbFn !== null) {
            foreach ([[1, 16], [2, 10], [3, 5], [5, 2]] as [$gbVal, $gbW]) {
                if ($gbVal <= $maxGbCap) {
                    $pool[] = ['type' => 'gb', 'val' => $gbVal, 'weight' => $gbW];
                }
            }
        }

        $totalWeight = 0;
        foreach ($pool as $item) {
            $totalWeight += (int) $item['weight'];
        }
        $pick = random_int(1, max(1, $totalWeight));
        $chosen = $pool[0];
        $acc = 0;
        foreach ($pool as $item) {
            $acc += (int) $item['weight'];
            if ($pick <= $acc) {
                $chosen = $item;
                break;
            }
        }

        $rewardType = (string) $chosen['type'];
        $rewardValue = (string) $chosen['val'];
        $voucherCode = '';
        $rewardLabel = '';

        if ($rewardType === 'gb' && $econInvoice !== null && $addGbFn !== null) {
            $gb = (int) $chosen['val'];
            $res = $addGbFn($econInvoice, (float) $gb);
            if (!empty($res['ok'])) {
                $svcU = htmlspecialchars((string) ($econInvoice['username'] ?? ''), ENT_QUOTES, 'UTF-8');
                $rewardLabel = match ($l) {
                    'en' => "+{$gb} GB Bonus Volume added to your Economy service (<code>{$svcU}</code>)!",
                    'ar' => "+{$gb} جيجابايت حجم إضافي أُضيف لخدمتك الاقتصادية (<code>{$svcU}</code>)!",
                    'ru' => "+{$gb} ГБ бонусного трафика добавлено к вашему Economy-сервису (<code>{$svcU}</code>)!",
                    'zh' => "+{$gb} GB 赠送流量已添加到您的经济型订阅（<code>{$svcU}</code>）！",
                    default => "+{$gb} گیگابایت حجم هدیه به سرویس اقتصادی شما (<code>{$svcU}</code>) اضافه شد!",
                };
            } else {
                // Fallback to equivalent wallet bonus if panel add-GB fails
                $rewardType = 'wallet';
                $chosen['val'] = min($maxWalletCap, $gb * 5000);
                $rewardValue = (string) $chosen['val'];
            }
        }

        if ($rewardType === 'wallet' && $rewardLabel === '') {
            $bonusToman = (int) $chosen['val'];
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$bonusToman, $userId]);
            $rewardValue = (string) $bonusToman;
            $rewardLabel = match ($l) {
                'en' => number_format($bonusToman) . " Toman wallet credit added to your balance!",
                'ar' => number_format($bonusToman) . " تومان رصيد هدية أُضيف لمحفظتك!",
                'ru' => number_format($bonusToman) . " томанов зачислено на ваш баланс!",
                'zh' => number_format($bonusToman) . " 托曼奖励已充入您的钱包余额！",
                default => number_format($bonusToman) . " تومان اعتبار هدیه به کیف‌پول شما واریز شد!",
            };
        }

        if ($rewardLabel === '') {
            $pct = max(5, min(25, (int) $chosen['val']));
            $voucherCode = 'WIN' . strtoupper(bin2hex(random_bytes(3)));
            try {
                $pdo->prepare("
                    INSERT INTO discountsell (codeDiscount, price, limitDiscount, usedDiscount, usefirst, time, useuser, code_product, code_panel, agent, type)
                    VALUES (?, ?, '1', '0', '0', '0', '1', 'all', '/all', 'allusers', 'all')
                ")->execute([$voucherCode, (string) $pct]);
                $rewardType = 'discount';
                $rewardValue = (string) $pct;
                $rewardLabel = match ($l) {
                    'en' => "{$pct}% Discount Code for your next purchase: <code>{$voucherCode}</code>",
                    'ar' => "كود خصم {$pct}% لشرائك القادم: <code>{$voucherCode}</code>",
                    'ru' => "Промокод {$pct}% на следующую покупку: <code>{$voucherCode}</code>",
                    'zh' => "下次购买 {$pct}% 优惠码：<code>{$voucherCode}</code>",
                    default => "کد تخفیف {$pct}٪ برای خرید بعدی شما: <code>{$voucherCode}</code>",
                };
            } catch (Throwable $e) {
                $bonusToman = 5000;
                $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$bonusToman, $userId]);
                $rewardType = 'wallet';
                $rewardValue = (string) $bonusToman;
                $voucherCode = '';
                $rewardLabel = match ($l) {
                    'en' => number_format($bonusToman) . " Toman wallet credit added to your balance!",
                    'ar' => number_format($bonusToman) . " تومان رصيد هدية أُضيف لمحفظتك!",
                    'ru' => number_format($bonusToman) . " томанов зачислено на ваш баланс!",
                    'zh' => number_format($bonusToman) . " 托曼奖励已充入您的钱包余额！",
                    default => number_format($bonusToman) . " تومان اعتبار هدیه به کیف‌پول شما واریز شد!",
                };
            }
        }

        $pdo->prepare("
            UPDATE order_reward_boxes
            SET status = 'opened', reward_type = ?, reward_value = ?, reward_label = ?, voucher_code = ?, opened_at = ?
            WHERE id = ?
        ")->execute([$rewardType, $rewardValue, $rewardLabel, $voucherCode, time(), (int) $box['id']]);
        $pdo->commit();

        return [
            'ok'           => true,
            'reward_type'  => $rewardType,
            'reward_value' => $rewardValue,
            'reward_label' => $rewardLabel,
            'voucher_code' => $voucherCode,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/* =========================================================================
 * FEATURE 2: SMART VOLUME DEPLETION FORECAST & MONTHLY RECAP
 * ========================================================================= */

function delight_record_usage_sample(PDO $pdo, string $invoiceId, string $username, int $usedBytes, int $limitBytes): void
{
    if ($invoiceId === '' || $username === '' || $usedBytes < 0) {
        return;
    }
    try {
        delight_ensure_schema($pdo);
        $now = time();
        $chk = $pdo->prepare("SELECT sampled_at FROM service_usage_samples WHERE id_invoice = ? ORDER BY sampled_at DESC LIMIT 1");
        $chk->execute([$invoiceId]);
        $last = (int) ($chk->fetchColumn() ?: 0);
        if ($last > 0 && ($now - $last) < 21600) {
            return;
        }
        $pdo->prepare("
            INSERT INTO service_usage_samples (id_invoice, username, used_bytes, limit_bytes, sampled_at)
            VALUES (?, ?, ?, ?, ?)
        ")->execute([$invoiceId, $username, max(0, $usedBytes), max(0, $limitBytes), $now]);
    } catch (Throwable $e) {
    }
}

/**
 * Predict volume exhaustion date based on 7-day real consumption speed.
 */
function delight_volume_forecast(PDO $pdo, array $invoice, array $panelData, string $lang = 'fa'): ?array
{
    $l = delight_lang($lang);
    $limitBytes = max(0, (int) ($panelData['data_limit'] ?? 0));
    $usedBytes = max(0, (int) ($panelData['used_traffic'] ?? 0));
    if ($limitBytes <= 0 || $usedBytes <= 0) {
        return null;
    }
    $remBytes = max(0, $limitBytes - $usedBytes);
    if ($remBytes <= 0) {
        return null;
    }

    $invId = (string) ($invoice['id_invoice'] ?? '');
    $username = (string) ($invoice['username'] ?? '');
    delight_record_usage_sample($pdo, $invId, $username, $usedBytes, $limitBytes);

    $now = time();
    $gbPerDay = 0.0;
    try {
        $stmt = $pdo->prepare("
            SELECT used_bytes, sampled_at FROM service_usage_samples
            WHERE id_invoice = ? AND sampled_at >= ?
            ORDER BY sampled_at ASC LIMIT 1
        ");
        $stmt->execute([$invId, $now - (7 * 86400)]);
        $oldest = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($oldest && ($now - (int) $oldest['sampled_at']) >= 21600) {
            $deltaBytes = max(0, $usedBytes - (int) $oldest['used_bytes']);
            $deltaDays = ($now - (int) $oldest['sampled_at']) / 86400;
            if ($deltaDays > 0 && $deltaBytes > 0) {
                $gbPerDay = ($deltaBytes / 1073741824) / $deltaDays;
            }
        }
    } catch (Throwable $e) {
    }

    // Fallback: average since purchase if >= 12h elapsed
    if ($gbPerDay <= 0.01) {
        $timeSell = (int) ($invoice['time_sell'] ?? 0);
        $elapsedDays = ($timeSell > 0 && $now > $timeSell + 43200) ? (($now - $timeSell) / 86400) : 0.0;
        if ($elapsedDays >= 0.5) {
            $gbPerDay = ($usedBytes / 1073741824) / $elapsedDays;
        }
    }

    if ($gbPerDay < 0.05) {
        return null;
    }

    $remGb = $remBytes / 1073741824;
    $daysUntilDeplete = $remGb / $gbPerDay;

    $expireTs = (int) ($panelData['expire'] ?? 0);
    if ($expireTs <= 0 && (int) ($invoice['Service_time'] ?? 0) > 0 && (int) ($invoice['time_sell'] ?? 0) > 0) {
        $expireTs = (int) $invoice['time_sell'] + ((int) $invoice['Service_time'] * 86400);
    }
    $daysUntilExpire = $expireTs > $now ? (($expireTs - $now) / 86400) : null;

    $earlyDays = ($daysUntilExpire !== null) ? (int) floor($daysUntilExpire - $daysUntilDeplete) : 0;
    $recommendedGb = $earlyDays >= 1 ? max(5, (int) ceil(($earlyDays * $gbPerDay) / 5) * 5) : 0;
    $rateFmt = number_format($gbPerDay, 1);
    $depleteDaysInt = max(1, (int) round($daysUntilDeplete));

    if ($earlyDays >= 1) {
        $line = match ($l) {
            'en' => "\n📉 <b>Smart Forecast:</b> At {$rateFmt} GB/day, volume will run out <b>{$earlyDays} day(s) earlier</b> than expiry (recommended top-up: ~{$recommendedGb} GB).",
            'ar' => "\n📉 <b>التوقع الذكي:</b> بمعدل {$rateFmt} GB/يوم، سينفد الحجم قبل انتهاء المدة بـ <b>{$earlyDays} يوم</b> (المقترح: ~{$recommendedGb} GB).",
            'ru' => "\n📉 <b>Прогноз:</b> При расходе {$rateFmt} ГБ/день трафик закончится на <b>{$earlyDays} дн. раньше</b> срока (рекомендуется +{$recommendedGb} ГБ).",
            'zh' => "\n📉 <b>智能预测：</b>按当前 {$rateFmt} GB/天速度，流量将比到期日提前 <b>{$earlyDays} 天</b>用完（建议加购约 {$recommendedGb} GB）。",
            default => "\n📉 <b>پیش‌بینی هوشمند:</b> با سرعت مصرف فعلی (<b>{$rateFmt} گیگ/روز</b>)، حجم شما <b>{$earlyDays} روز زودتر</b> از انقضا تمام می‌شود (پیشنهاد حجم اضافه: ~{$recommendedGb} گیگ).",
        };
    } else {
        $line = match ($l) {
            'en' => "\n📊 <b>Usage Pace:</b> ~{$rateFmt} GB/day (~{$depleteDaysInt} days of volume remaining).",
            'ar' => "\n📊 <b>معدل الاستهلاك:</b> ~{$rateFmt} GB/يوم (يكفي ~{$depleteDaysInt} يوم).",
            'ru' => "\n📊 <b>Темп расхода:</b> ~{$rateFmt} ГБ/день (хватит на ~{$depleteDaysInt} дн.).",
            'zh' => "\n📊 <b>消耗速率：</b>约 {$rateFmt} GB/天（预计可用 ~{$depleteDaysInt} 天）。",
            default => "\n📊 <b>سرعت مصرف شما:</b> حدود <b>{$rateFmt} گیگ/روز</b> (حجم فعلی برای حدود {$depleteDaysInt} روز کافی است).",
        };
    }

    return [
        'gb_per_day'        => round($gbPerDay, 2),
        'days_until_deplete'=> $depleteDaysInt,
        'early_days'        => $earlyDays,
        'recommended_gb'    => $recommendedGb,
        'line'              => $line,
    ];
}

function delight_monthly_recap_payload(PDO $pdo, array $invoice, array $panelData, string $lang = 'fa'): array
{
    $l = delight_lang($lang);
    $username = (string) ($invoice['username'] ?? '');
    $invId = (string) ($invoice['id_invoice'] ?? '');
    $usedGb = round(max(0, (int) ($panelData['used_traffic'] ?? 0)) / 1073741824, 2);
    $limitGb = round(max(0, (int) ($panelData['data_limit'] ?? 0)) / 1073741824, 2);
    $forecast = delight_volume_forecast($pdo, $invoice, $panelData, $l);
    $rate = $forecast ? $forecast['gb_per_day'] : 0.0;

    $fetches = 0;
    $topClient = '—';
    try {
        $st = $pdo->prepare("SELECT client_app, SUM(fetch_count) AS c FROM sub_fetch_telemetry WHERE username = ? GROUP BY client_app ORDER BY c DESC LIMIT 1");
        $st->execute([$username]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) {
            $topClient = (string) ($r['client_app'] ?: '—');
            $fetches = (int) ($r['c'] ?? 0);
        }
    } catch (Throwable $e) {
    }

    $limitText = $limitGb > 0 ? "{$limitGb} GB" : match ($l) {
        'fa' => 'نامحدود', 'ar' => 'غير محدود', 'ru' => 'Безлимит', 'zh' => '不限流量', default => 'Unlimited',
    };
    $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeApp = htmlspecialchars($topClient, ENT_QUOTES, 'UTF-8');
    $msg = match ($l) {
        'fa' => "📈 <b>خلاصه اتصال ماهانه — <code>{$safeUser}</code></b>\n\n"
            . "📦 <b>کل مصرف ثبت‌شده:</b> {$usedGb} گیگابایت از {$limitText}\n"
            . "⚡ <b>میانگین مصرف روزانه:</b> " . ($rate > 0 ? "{$rate} گیگ/روز" : 'کم‌مصرف') . "\n"
            . "📱 <b>اپلیکیشن اصلی شما:</b> {$safeApp}" . ($fetches > 0 ? " ({$fetches} بار آپدیت)" : '') . "\n"
            . ($forecast ? $forecast['line'] : ''),
        'ar' => "📈 <b>الملخص الشهري للاتصال — <code>{$safeUser}</code></b>\n\n"
            . "📦 <b>إجمالي الاستهلاك:</b> {$usedGb} GB / {$limitText}\n"
            . "⚡ <b>المعدل اليومي:</b> " . ($rate > 0 ? "{$rate} GB/يوم" : 'منخفض') . "\n"
            . "📱 <b>التطبيق الأساسي:</b> {$safeApp}" . ($fetches > 0 ? " ({$fetches} تحديث)" : '') . "\n"
            . ($forecast ? $forecast['line'] : ''),
        'ru' => "📈 <b>Итоги подключения за месяц — <code>{$safeUser}</code></b>\n\n"
            . "📦 <b>Использовано:</b> {$usedGb} ГБ / {$limitText}\n"
            . "⚡ <b>Средний расход:</b> " . ($rate > 0 ? "{$rate} ГБ/день" : 'Низкий') . "\n"
            . "📱 <b>Основное приложение:</b> {$safeApp}" . ($fetches > 0 ? " ({$fetches} обновл.)" : '') . "\n"
            . ($forecast ? $forecast['line'] : ''),
        'zh' => "📈 <b>月度连接总结 — <code>{$safeUser}</code></b>\n\n"
            . "📦 <b>已用流量：</b> {$usedGb} GB / {$limitText}\n"
            . "⚡ <b>日均速率：</b> " . ($rate > 0 ? "{$rate} GB/天" : '较低') . "\n"
            . "📱 <b>常用客户端：</b> {$safeApp}" . ($fetches > 0 ? "（{$fetches} 次同步）" : '') . "\n"
            . ($forecast ? $forecast['line'] : ''),
        default => "📈 <b>Monthly Connection Recap — <code>{$safeUser}</code></b>\n\n"
            . "📦 <b>Total Used:</b> {$usedGb} GB / {$limitText}\n"
            . "⚡ <b>Daily Pace:</b> " . ($rate > 0 ? "{$rate} GB/day" : 'Low') . "\n"
            . "📱 <b>Primary App:</b> {$safeApp}" . ($fetches > 0 ? " ({$fetches} syncs)" : '') . "\n"
            . ($forecast ? $forecast['line'] : ''),
    };

    $kb = [];
    if ($forecast && $forecast['early_days'] >= 1) {
        $buyLbl = match ($l) {
            'fa' => "➕ خرید حجم اضافه پیشنهادی (~{$forecast['recommended_gb']} گیگ)",
            'ar' => "➕ شراء حجم إضافي مقترح (~{$forecast['recommended_gb']} GB)",
            'ru' => "➕ Докупить трафик (~{$forecast['recommended_gb']} ГБ)",
            'zh' => "➕ 加购推荐流量（约 {$forecast['recommended_gb']} GB）",
            default => "➕ Buy Recommended Extra Volume (~{$forecast['recommended_gb']} GB)",
        };
        $kb[] = [['text' => $buyLbl, 'callback_data' => 'Extra_volume_' . $username, 'style' => 'success']];
    }
    $kb[] = [['text' => delight_t('btn_back_service', $l), 'callback_data' => 'product_' . $invId, 'style' => 'primary']];

    return [
        'text'     => $msg,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

/* =========================================================================
 * FEATURE 3: LIVE CROWDSOURCED ISP PULSE
 * ========================================================================= */

function delight_isp_list(string $lang = 'fa'): array
{
    $l = delight_lang($lang);
    if ($l === 'fa') {
        return [
            'irancell' => '🟡 ایرانسل',
            'mci'      => '🔵 همراه اول',
            'rightel'  => '🟣 رایتل',
            'shatel'   => '🟠 شاتل',
            'tci'      => '🟢 مخابرات',
            'other'    => '🌐 سایر اپراتورها',
        ];
    }
    return [
        'irancell' => '🟡 Irancell',
        'mci'      => '🔵 MCI',
        'rightel'  => '🟣 Rightel',
        'shatel'   => '🟠 Shatel',
        'tci'      => '🟢 TCI',
        'other'    => '🌐 Other ISP',
    ];
}

function delight_record_isp_pulse(PDO $pdo, string $userId, string $ispKey, string $rating, string $location = ''): array
{
    delight_ensure_schema($pdo);
    $validIsps = ['irancell', 'mci', 'rightel', 'shatel', 'tci', 'other'];
    $validRatings = ['good', 'slow', 'down'];
    if (!in_array($ispKey, $validIsps, true) || !in_array($rating, $validRatings, true)) {
        return ['ok' => false, 'error' => 'invalid_vote'];
    }
    $now = time();
    $chk = $pdo->prepare("SELECT created_at FROM isp_pulse_votes WHERE user_id = ? AND created_at > ? ORDER BY created_at DESC LIMIT 1");
    $chk->execute([$userId, $now - 21600]);
    $last = $chk->fetchColumn();
    if ($last !== false) {
        $waitMin = max(1, (int) ceil((((int) $last + 21600) - $now) / 60));
        return ['ok' => false, 'error' => 'cooldown', 'wait_minutes' => $waitMin];
    }
    $pdo->prepare("
        INSERT INTO isp_pulse_votes (user_id, isp_key, rating, panel_location, created_at)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$userId, $ispKey, $rating, mb_substr($location, 0, 120), $now]);

    return ['ok' => true];
}

function delight_isp_pulse_summary(PDO $pdo, int $hours = 2, string $lang = 'fa'): array
{
    delight_ensure_schema($pdo);
    $l = delight_lang($lang);
    $windowHours = max(1, min(48, $hours));
    $since = time() - ($windowHours * 3600);

    $fetchWindow = static function (int $ts) use ($pdo): array {
        $st = $pdo->prepare("
            SELECT isp_key,
                   COUNT(*) AS total,
                   SUM(CASE WHEN rating = 'good' THEN 1 ELSE 0 END) AS good_cnt,
                   SUM(CASE WHEN rating = 'slow' THEN 1 ELSE 0 END) AS slow_cnt
            FROM isp_pulse_votes
            WHERE created_at >= ?
            GROUP BY isp_key
            ORDER BY total DESC
        ");
        $st->execute([$ts]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    };

    $rows = $fetchWindow($since);
    $totalAll = array_sum(array_map(static fn($r) => (int) $r['total'], $rows));
    if ($totalAll < 3 && $windowHours < 24) {
        $windowHours = 24;
        $rows = $fetchWindow(time() - 86400);
        $totalAll = array_sum(array_map(static fn($r) => (int) $r['total'], $rows));
    }

    $names = delight_isp_list($l);
    $lines = [];
    foreach ($rows as $r) {
        $k = (string) $r['isp_key'];
        $tot = max(1, (int) $r['total']);
        $good = (int) $r['good_cnt'];
        $slow = (int) $r['slow_cnt'];
        // Good counts 100%, Slow counts 50%, Down counts 0%
        $pct = (int) round((($good + ($slow * 0.5)) / $tot) * 100);
        $dot = $pct >= 75 ? '🟢' : ($pct >= 45 ? '🟡' : '🔴');
        $lbl = $names[$k] ?? $k;
        $lines[] = delight_t('isp_line', $l, ['dot' => $dot, 'name' => $lbl, 'pct' => $pct, 'cnt' => $tot]);
    }

    return [
        'window_hours' => $windowHours,
        'total_votes'  => $totalAll,
        'lines'        => $lines,
    ];
}

function delight_isp_pulse_block(PDO $pdo, string $lang = 'fa'): string
{
    $l = delight_lang($lang);
    $sum = delight_isp_pulse_summary($pdo, 2, $l);
    if (empty($sum['lines'])) {
        return '';
    }
    $h = (int) $sum['window_hours'];
    return delight_t('isp_head', $l, ['h' => $h]) . implode("\n", $sum['lines']);
}

function delight_isp_vote_payload(string $lang = 'fa', ?string $selectedIsp = null): array
{
    $l = delight_lang($lang);
    $isps = delight_isp_list($l);
    if ($selectedIsp === null) {
        $text = delight_t('isp_choose', $l);
        $kb = [];
        $row = [];
        foreach ($isps as $k => $lbl) {
            $row[] = ['text' => $lbl, 'callback_data' => 'isppulse_isp_' . $k, 'style' => 'primary'];
            if (count($row) === 2) {
                $kb[] = $row;
                $row = [];
            }
        }
        if (!empty($row)) {
            $kb[] = $row;
        }
        $kb[] = [['text' => delight_t('btn_back', $l), 'callback_data' => 'user_radar_status', 'style' => 'danger']];
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE)];
    }

    $ispName = $isps[$selectedIsp] ?? $selectedIsp;
    $text = delight_t('isp_rate_q', $l, ['name' => $ispName]);
    $kb = [
        [['text' => delight_t('isp_good', $l), 'callback_data' => "isppulse_vote_{$selectedIsp}_good", 'style' => 'success']],
        [['text' => delight_t('isp_slow', $l), 'callback_data' => "isppulse_vote_{$selectedIsp}_slow", 'style' => 'primary']],
        [['text' => delight_t('isp_down', $l), 'callback_data' => "isppulse_vote_{$selectedIsp}_down", 'style' => 'danger']],
        [['text' => delight_t('isp_change', $l), 'callback_data' => 'isppulse_start', 'style' => 'primary']],
    ];
    return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE)];
}

/* =========================================================================
 * FEATURE 6: ONE-TAP ERROR & SUBSCRIPTION LINK SCANNER
 * ========================================================================= */

/**
 * Diagnose pasted client error text or subscription link in <1s before opening a support ticket.
 */
function delight_scan_user_issue(PDO $pdo, string $userId, string $input, string $lang = 'fa', ?callable $fetchPanelDataFn = null): array
{
    $l = delight_lang($lang);
    $raw = trim($input);
    $low = strtolower($raw);
    $actions = [];

    // 1. Detect common client error signatures
    $diagnosis = '';
    if (preg_match('/(x509|certificate|tls|handshake|clock|time|expired cert|system time)/i', $low)) {
        $diagnosis = $l === 'fa'
            ? "🕒 <b>تشخیص فوری: ناهماهنگی ساعت گوشی یا خطای TLS</b>\n\nساعت گوشی شما با زمان جهانی هماهنگ نیست یا کش TLS قدیمی است.\n✅ <b>راه‌حل:</b> در تنظیمات گوشی گزینه <b>تنظیم خودکار تاریخ و ساعت (Set Automatically)</b> را روشن کنید، سپس لینک اشتراک را یک‌بار آپدیت کنید."
            : "🕒 <b>Instant Diagnosis: Device Clock / TLS Mismatch</b>\n\nEnable <b>Set Time Automatically</b> in your phone settings, then refresh your subscription link.";
        $actions[] = [['text' => $l === 'fa' ? '🛠 راهنمای رفع قطعی' : '🛠 Quick Fix Guide', 'callback_data' => 'user_radar_fix', 'style' => 'primary']];
    } elseif (preg_match('/(timeout|i\/o timeout|context deadline|connection refused|eof|reset by peer|unreachable)/i', $low)) {
        $diagnosis = $l === 'fa'
            ? "📡 <b>تشخیص فوری: اختلال موقت مسیر یا IP اپراتور</b>\n\nاتصال قبل از رسیدن به سرور قطع شده است (معمولاً ناشی از نوسان اپراتور یا کانفیگ قدیمی).\n✅ <b>راه‌حل فوری:</b>\n1️⃣ حالت پرواز را ۱۰ ثانیه روشن و خاموش کنید.\n2️⃣ در برنامه، دکمه <b>Update Subscription</b> را بزنید.\n3️⃣ در صورت وجود، لوکیشن سرویس را تغییر دهید."
            : "📡 <b>Instant Diagnosis: ISP Route Timeout / Reset</b>\n\n1️⃣ Toggle Airplane Mode for 10s.\n2️⃣ Update Subscription in your app.\n3️⃣ Try switching location if supported.";
        $actions[] = [['text' => $l === 'fa' ? '📡 بررسی رادار اپراتورها' : '📡 Check ISP Radar', 'callback_data' => 'user_radar_status', 'style' => 'primary']];
    } elseif (preg_match('/(invalid|404|403|401|unauthorized|not found|failed to fetch|update failed|parse)/i', $low)) {
        $diagnosis = $l === 'fa'
            ? "🔗 <b>تشخیص فوری: لینک اشتراک قدیمی یا نیاز به ریست</b>\n\nلینک واردشده در برنامه معتبر نیست یا ریست شده است.\n✅ <b>راه‌حل:</b> از بخش «سرویس‌های من» لینک تازه را کپی کنید یا در صورت نیاز لینک را ریست نمایید."
            : "🔗 <b>Instant Diagnosis: Stale or Invalid Subscription Link</b>\n\nCopy your fresh link from My Services or reset your subscription link.";
    }

    // 2. Check user's own invoices (match username or sub token if pasted, else inspect latest active service)
    $matchedInv = null;
    try {
        $st = $pdo->prepare("SELECT * FROM invoice WHERE id_user = ? ORDER BY CAST(time_sell AS UNSIGNED) DESC LIMIT 10");
        $st->execute([$userId]);
        $invs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($invs as $inv) {
            $u = strtolower((string) ($inv['username'] ?? ''));
            if ($u !== '' && str_contains($low, $u)) {
                $matchedInv = $inv;
                break;
            }
        }
        if ($matchedInv === null && !empty($invs)) {
            $matchedInv = $invs[0];
        }
    } catch (Throwable $e) {
    }

    if ($matchedInv !== null) {
        $invId = (string) ($matchedInv['id_invoice'] ?? '');
        $uname = (string) ($matchedInv['username'] ?? '');
        $status = (string) ($matchedInv['Status'] ?? '');
        $frozenUntil = (int) ($matchedInv['frozen_until'] ?? 0);

        if ($frozenUntil > time()) {
            $diagnosis = $l === 'fa'
                ? "❄️ <b>تشخیص فوری: اشتراک شما در حالت سفر (فریز) است!</b>\n\nسرویس <code>{$uname}</code> هم‌اکنون موقتاً متوقف شده تا روزهایش نسوزد. با یک لمس زیر آن را فوراً فعال کنید:"
                : "❄️ <b>Instant Diagnosis: Your Service is Frozen (Travel Mode)!</b>\n\nTap below to unfreeze <code>{$uname}</code> immediately:";
            $actions[] = [['text' => $l === 'fa' ? '☀️ خروج از حالت فریز' : '☀️ Unfreeze Now', 'callback_data' => 'unfreeze_svc_' . $invId, 'style' => 'success']];
        } elseif ($fetchPanelDataFn !== null) {
            try {
                $pData = $fetchPanelDataFn($matchedInv);
                if (is_array($pData) && ($pData['status'] ?? '') !== 'Unsuccessful') {
                    $pStatus = strtolower((string) ($pData['status'] ?? ''));
                    $limit = (int) ($pData['data_limit'] ?? 0);
                    $used = (int) ($pData['used_traffic'] ?? 0);
                    $exp = (int) ($pData['expire'] ?? 0);

                    if ($pStatus === 'limited' || ($limit > 0 && $used >= $limit)) {
                        $diagnosis = $l === 'fa'
                            ? "📦 <b>تشخیص فوری: حجم سرویس <code>{$uname}</code> تمام شده است!</b>\n\nبرای اتصال مجدد، کافی است حجم اضافه بخرید یا سرویس را تمدید کنید:"
                            : "📦 <b>Instant Diagnosis: Volume Exhausted for <code>{$uname}</code>!</b>\n\nAdd extra volume or renew below:";
                        $actions[] = [
                            ['text' => $l === 'fa' ? '➕ خرید حجم اضافه' : '➕ Extra Volume', 'callback_data' => 'Extra_volume_' . $uname, 'style' => 'success'],
                            ['text' => $l === 'fa' ? '🔄 تمدید سرویس' : '🔄 Renew', 'callback_data' => 'extend_' . $uname, 'style' => 'primary'],
                        ];
                    } elseif ($pStatus === 'expired' || ($exp > 0 && $exp < time())) {
                        $diagnosis = $l === 'fa'
                            ? "⏳ <b>تشخیص فوری: زمان سرویس <code>{$uname}</code> به پایان رسیده است!</b>\n\nبا یک کلیک سرویس را تمدید کنید:"
                            : "⏳ <b>Instant Diagnosis: Service <code>{$uname}</code> Expired!</b>\n\nTap below to renew:";
                        $actions[] = [['text' => $l === 'fa' ? '🔄 تمدید فوری سرویس' : '🔄 Renew Now', 'callback_data' => 'extend_' . $uname, 'style' => 'success']];
                    } elseif ($diagnosis === '') {
                        $telemetry = function_exists('diag_get_user_telemetry') ? diag_get_user_telemetry($pdo, $uname) : [];
                        $verdict = function_exists('diag_evaluate_verdict') ? diag_evaluate_verdict($pData, $telemetry, $matchedInv, null, $l) : null;
                        if (is_array($verdict) && ($verdict['verdict'] ?? '') === 'browser_only') {
                            $diagnosis = $l === 'fa'
                                ? "🌐 <b>تشخیص فوری: لینک فقط در مرورگر باز شده است!</b>\n\nلینک اشتراک باید داخل اپلیکیشن VPN (مثل V2rayNG / Streisand / Hiddify / Happ) ایمپورت شود، نه در مرورگر."
                                : "🌐 <b>Instant Diagnosis: Link Opened in Browser Only!</b>\n\nImport the subscription link into your VPN app rather than opening it in a browser.";
                        } elseif (is_array($verdict) && !empty($verdict['has_outdated_client'])) {
                            $diagnosis = $l === 'fa'
                                ? "📲 <b>تشخیص فوری: نسخه اپلیکیشن VPN شما قدیمی است!</b>\n\nلطفاً آخرین نسخه برنامه را از بخش آموزش اتصال نصب کنید و لینک اشتراک را دوباره وارد نمایید."
                                : "📲 <b>Instant Diagnosis: Outdated VPN App Detected!</b>\n\nPlease update your VPN client to the latest version and re-import your link.";
                        }
                    }
                }
            } catch (Throwable $e) {
            }
        }

        if ($invId !== '') {
            $actions[] = [
                ['text' => $l === 'fa' ? '🔄 ریست لینک اشتراک' : '🔄 Reset Sub Link', 'callback_data' => 'panic_reset_' . $invId, 'style' => 'primary'],
                ['text' => $l === 'fa' ? '⚙️ تنظیمات سرویس' : '⚙️ Service Settings', 'callback_data' => 'product_' . $invId, 'style' => 'primary'],
            ];
        }
    }

    if ($diagnosis === '') {
        $diagnosis = $l === 'fa'
            ? "🔎 <b>بررسی سریع انجام شد</b>\n\nخطای مشخصی در وضعیت سرویس پیدا نشد. می‌توانید ابتدا «راهکار سریع رفع قطعی» را امتحان کنید یا مستقیم برای پشتیبانی تیکت بفرستید."
            : "🔎 <b>Quick Scan Complete</b>\n\nNo obvious account issue found. Try Quick Fix or continue to Support.";
        $actions[] = [['text' => $l === 'fa' ? '🛠 راهکار سریع رفع قطعی' : '🛠 Quick Fix', 'callback_data' => 'user_radar_fix', 'style' => 'primary']];
    }

    $actions[] = [['text' => $l === 'fa' ? '💬 مشکل حل نشد — ارسال پیام به پشتیبانی' : '💬 Still Stuck — Contact Support', 'callback_data' => 'support_direct_open', 'style' => 'danger']];

    return [
        'text'     => $diagnosis,
        'keyboard' => json_encode(['inline_keyboard' => $actions], JSON_UNESCAPED_UNICODE),
    ];
}

/* =========================================================================
 * FEATURE 7: READY-TO-FORWARD GIFT / BEGINNER DELIVERY CARD
 * ========================================================================= */

function delight_beginner_delivery_card(array $invoice, string $subUrl, string $botUsername = '', string $lang = 'fa'): array
{
    $l = delight_lang($lang);
    $uname = htmlspecialchars((string) ($invoice['username'] ?? ''), ENT_QUOTES, 'UTF-8');
    $vol = (float) ($invoice['Volume'] ?? 0);
    $volTxt = $vol > 0 ? ($vol . match ($l) { 'fa' => ' گیگابایت', 'ar' => ' جيجابايت', 'ru' => ' ГБ', default => ' GB' }) : match ($l) { 'fa' => 'نامحدود', 'ar' => 'غير محدود', 'ru' => 'Безлимит', 'zh' => '不限流量', default => 'Unlimited' };
    $days = (int) ($invoice['Service_time'] ?? 0);
    $daysTxt = $days > 0 ? ($days . match ($l) { 'fa' => ' روز', 'ar' => ' يوم', 'ru' => ' дн.', 'zh' => ' 天', default => ' days' }) : match ($l) { 'fa' => 'نامحدود', 'ar' => 'غير محدود', 'ru' => 'Безлимит', 'zh' => '不限时', default => 'Unlimited' };
    $safeUrl = htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8');

    $text = match ($l) {
        'fa' => "🎁 <b>کارت اشتراک اختصاصی شما آماده است!</b>\n━━━━━━━━━━━━━━━━━━\n👤 <b>شناسه سرویس:</b> <code>{$uname}</code>\n📦 <b>حجم:</b> {$volTxt}   |   ⏳ <b>مدت:</b> {$daysTxt}\n\n🚀 <b>راه‌اندازی در ۳ مرحله خیلی ساده:</b>\n1️⃣ اپلیکیشن <b>Happ</b> یا <b>Hiddify</b> را نصب کنید.\n2️⃣ روی لینک زیر یک‌بار بزنید تا کپی شود:\n<code>{$safeUrl}</code>\n3️⃣ وارد برنامه شوید، دکمه <b>+</b> (افزودن از کلیپ‌بورد) را بزنید و متصل شوید ✅\n━━━━━━━━━━━━━━━━━━\n✨ <i>این پیام آماده فوروارد برای خانواده و دوستان است.</i>",
        'ar' => "🎁 <b>بطاقة اشتراكك الجاهزة للاستخدام</b>\n━━━━━━━━━━━━━━━━━━\n👤 <b>المعرف:</b> <code>{$uname}</code>\n📦 <b>الحجم:</b> {$volTxt}   |   ⏳ <b>المدة:</b> {$daysTxt}\n\n🚀 <b>التشغيل في 3 خطوات بسيطة:</b>\n1️⃣ ثبّت تطبيق <b>Happ</b> أو <b>Hiddify</b>.\n2️⃣ انسخ الرابط أدناه:\n<code>{$safeUrl}</code>\n3️⃣ افتح التطبيق واضغط <b>+ (إضافة من الحافظة)</b> ثم اتصال ✅",
        'ru' => "🎁 <b>Ваша карточка подписки готова</b>\n━━━━━━━━━━━━━━━━━━\n👤 <b>Логин:</b> <code>{$uname}</code>\n📦 <b>Трафик:</b> {$volTxt}   |   ⏳ <b>Срок:</b> {$daysTxt}\n\n🚀 <b>Настройка за 3 шага:</b>\n1️⃣ Установите <b>Happ</b> или <b>Hiddify</b>.\n2️⃣ Нажмите на ссылку, чтобы скопировать:\n<code>{$safeUrl}</code>\n3️⃣ В приложении нажмите <b>+ (из буфера)</b> и подключитесь ✅",
        'zh' => "🎁 <b>您的专属订阅卡片已就绪</b>\n━━━━━━━━━━━━━━━━━━\n👤 <b>账号：</b> <code>{$uname}</code>\n📦 <b>流量：</b> {$volTxt}   |   ⏳ <b>时长：</b> {$daysTxt}\n\n🚀 <b>3步快速连接：</b>\n1️⃣ 安装 <b>Happ</b> 或 <b>Hiddify</b> 客户端。\n2️⃣ 点击复制下方订阅链接：\n<code>{$safeUrl}</code>\n3️⃣ 打开客户端点击 <b>+（从剪贴板导入）</b>并连接 ✅",
        default => "🎁 <b>Your Ready-to-Use Subscription Card</b>\n━━━━━━━━━━━━━━━━━━\n👤 <b>Service:</b> <code>{$uname}</code>\n📦 <b>Volume:</b> {$volTxt}   |   ⏳ <b>Duration:</b> {$daysTxt}\n\n🚀 <b>3-Step Easy Setup:</b>\n1️⃣ Install <b>Happ</b> or <b>Hiddify</b>.\n2️⃣ Tap to copy your link:\n<code>{$safeUrl}</code>\n3️⃣ Open the app, tap <b>+ (Add from Clipboard)</b> and Connect ✅",
    };

    $kb = [];
    if ($subUrl !== '' && preg_match('#^https?://#i', $subUrl)) {
        $kb[] = [
            ['text' => '📱 iOS (Happ / Streisand)', 'url' => $subUrl, 'style' => 'primary'],
            ['text' => '🤖 Android (Hiddify)', 'url' => $subUrl, 'style' => 'success'],
        ];
    }
    if ($botUsername !== '') {
        $botU = ltrim($botUsername, '@');
        $guideLbl = match ($l) {
            'fa' => '📚 آموزش تصویری اتصال در ربات',
            'ar' => '📚 دليل الاتصال المصور في البوت',
            'ru' => '📚 Инструкция по подключению',
            'zh' => '📚 机器人图文连接教程',
            default => '📚 Visual Setup Guide',
        };
        $kb[] = [['text' => $guideLbl, 'url' => "https://t.me/{$botU}?start=help", 'style' => 'primary']];
    }

    return [
        'text'     => $text,
        'keyboard' => !empty($kb) ? json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE) : null,
    ];
}

/* =========================================================================
 * TELEGRAM ADMIN MENU: TOGGLE & EDIT ALL 9 CREATIVE FEATURES
 * ========================================================================= */

function delight_admin_param_defs(): array
{
    return [
        'group_buy_cashback_pct'     => ['label' => '👥 درصد کش‌بک خرید دونفره', 'def' => 10,   'min' => 1,    'max' => 50,     'unit' => '٪'],
        'group_buy_ttl_hours'        => ['label' => '⏳ مهلت لینک خرید دونفره',  'def' => 24,   'min' => 1,    'max' => 72,     'unit' => 'ساعت'],
        'reward_box_gb'              => ['label' => '🎁 جایزه حجم جعبه پاداش',   'def' => 2,    'min' => 1,    'max' => 50,     'unit' => 'گیگ'],
        'reward_box_days'            => ['label' => '🎁 جایزه روز جعبه پاداش',   'def' => 3,    'min' => 1,    'max' => 30,     'unit' => 'روز'],
        'reward_box_discount_pct'    => ['label' => '🎟 تخفیف شخصی جعبه پاداش',  'def' => 10,   'min' => 1,    'max' => 90,     'unit' => '٪'],
        'reward_box_friend_pct'      => ['label' => '🤝 ووچر دوست جعبه پاداش',   'def' => 15,   'min' => 1,    'max' => 90,     'unit' => '٪'],
        'reward_box_wallet_fallback' => ['label' => '💰 جایزه کیف‌پول جایگزین', 'def' => 5000, 'min' => 1000, 'max' => 500000, 'unit' => 'تومان'],
        'freeze_monthly_quota_days'  => ['label' => '❄️ سهمیه فریز ماهانه',      'def' => 7,    'min' => 1,    'max' => 30,     'unit' => 'روز'],
        'family_pool_min_gb'         => ['label' => '👨‍👩‍👧‍👦 حداقل حجم خانوادگی', 'def' => 50,   'min' => 10,   'max' => 1000,   'unit' => 'گیگ'],
        'family_pool_max_members'    => ['label' => '👥 حداکثر اعضای خانوادگی',  'def' => 5,    'min' => 2,    'max' => 15,     'unit' => 'نفر'],
    ];
}

function delight_admin_toggle_defs(): array
{
    return [
        'feature_reward_box'      => '🎁 جعبه پاداش خرید',
        'feature_volume_forecast' => '📉 پیش‌بینی پایان حجم',
        'feature_isp_pulse'       => '💓 نبض زنده اپراتورها',
        'feature_error_scanner'   => '🔎 اسکنر فوری خطا',
        'feature_gift_card'       => '🎁 کارت تحویل هدیه',
        'feature_travel_freeze'   => '❄️ فریز موقت (سفر)',
        'feature_group_buy'       => '👥 خرید دونفره',
        'feature_sla_cert'        => '🛡 گواهی ضمانت SLA',
        'feature_family_pool'     => '👨‍👩‍👧‍👦 اشتراک خانوادگی',
    ];
}

function delight_admin_menu_payload(): array
{
    $toggles = delight_admin_toggle_defs();
    $params = delight_admin_param_defs();

    $txt = "🎛 <b>مدیریت قابلیت‌های خلاقانه (۹ قابلیت)</b>\n"
        . "━━━━━━━━━━━━━━━━━━\n"
        . "برای خاموش/روشن کردن یا ویرایش هر عدد (جوایز، درصد کش‌بک، سهمیه فریز و...) روی دکمه مربوطه بزنید:\n\n";

    $kb = [];
    $row = [];
    foreach ($toggles as $k => $lbl) {
        $on = !function_exists('bot_feature_enabled') || bot_feature_enabled($k, true);
        $row[] = [
            'text'          => ($on ? '✅ ' : '❌ ') . $lbl,
            'callback_data' => 'dladm_tog_' . $k,
            'style'         => $on ? 'success' : 'danger',
        ];
        if (count($row) === 2) {
            $kb[] = $row;
            $row = [];
        }
    }
    if (!empty($row)) {
        $kb[] = $row;
    }

    $pRow = [];
    foreach ($params as $pk => $meta) {
        $cur = function_exists('config_get') ? (int) config_get('setting', $pk, (string) $meta['def']) : $meta['def'];
        $txt .= "• {$meta['label']}: <b>" . number_format($cur) . " {$meta['unit']}</b>\n";
        $pRow[] = [
            'text'          => "✏️ {$meta['label']} ({$cur})",
            'callback_data' => 'dladm_edit_' . $pk,
            'style'         => 'primary',
        ];
        if (count($pRow) === 2) {
            $kb[] = $pRow;
            $pRow = [];
        }
    }
    if (!empty($pRow)) {
        $kb[] = $pRow;
    }

    return [
        'text'     => $txt,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

function delight_admin_handle(PDO $pdo, $adminrulecheck, array $user, string $fromId, string $text, string $datain, int $messageId, $keyboardadmin): bool
{
    $isAdm = is_array($adminrulecheck) && !empty($adminrulecheck);
    if (!$isAdm) {
        return false;
    }

    if ($text === '🎛 قابلیت‌های خلاقانه' || $datain === 'dladm_menu') {
        step('home', $fromId);
        $pl = delight_admin_menu_payload();
        if ($datain === 'dladm_menu' && $messageId > 0) {
            Editmessagetext($fromId, $messageId, $pl['text'], $pl['keyboard']);
        } else {
            sendmessage($fromId, $pl['text'], $pl['keyboard'], 'HTML');
        }
        return true;
    }

    if (preg_match('/^dladm_tog_([a-z0-9_]+)$/', $datain, $m)) {
        $toggles = delight_admin_toggle_defs();
        $k = $m[1];
        if (isset($toggles[$k]) && function_exists('config_set')) {
            $curOn = !function_exists('bot_feature_enabled') || bot_feature_enabled($k, true);
            config_set('setting', $k, $curOn ? '0' : '1');
        }
        $pl = delight_admin_menu_payload();
        Editmessagetext($fromId, $messageId, $pl['text'], $pl['keyboard']);
        return true;
    }

    if (preg_match('/^dladm_edit_([a-z0-9_]+)$/', $datain, $m)) {
        $params = delight_admin_param_defs();
        $pk = $m[1];
        if (isset($params[$pk])) {
            $meta = $params[$pk];
            $cur = function_exists('config_get') ? (int) config_get('setting', $pk, (string) $meta['def']) : $meta['def'];
            update('user', 'Processing_value', $pk, 'id', $fromId);
            step('dladm_set_val', $fromId);
            sendmessage(
                $fromId,
                "✏️ <b>ویرایش {$meta['label']}</b>\n\nمقدار فعلی: <b>{$cur} {$meta['unit']}</b>\nبازه مجاز: <code>{$meta['min']}</code> تا <code>{$meta['max']}</code>\n\nعدد جدید را ارسال کنید (یا برای لغو <code>لغو</code> بفرستید):",
                null,
                'HTML'
            );
        }
        return true;
    }

    if (($user['step'] ?? '') === 'dladm_set_val' && $text !== '') {
        if ($text === 'لغو' || $text === '🔙 بازگشت') {
            step('home', $fromId);
            $pl = delight_admin_menu_payload();
            sendmessage($fromId, $pl['text'], $pl['keyboard'], 'HTML');
            return true;
        }
        $pk = (string) ($user['Processing_value'] ?? '');
        $params = delight_admin_param_defs();
        if (!isset($params[$pk])) {
            step('home', $fromId);
            return false;
        }
        $meta = $params[$pk];
        $enNum = strtr(trim($text), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        $val = (int) preg_replace('/\D/', '', $enNum);
        if ($val < $meta['min'] || $val > $meta['max']) {
            sendmessage($fromId, "⚠️ مقدار باید بین <b>{$meta['min']}</b> و <b>{$meta['max']}</b> باشد. دوباره ارسال کنید:", null, 'HTML');
            return true;
        }
        if (function_exists('config_set')) {
            config_set('setting', $pk, (string) $val);
        }
        step('home', $fromId);
        $pl = delight_admin_menu_payload();
        sendmessage($fromId, "✅ <b>{$meta['label']}</b> روی <b>" . number_format($val) . " {$meta['unit']}</b> ذخیره شد!\n\n" . $pl['text'], $pl['keyboard'], 'HTML');
        return true;
    }

    return false;
}
