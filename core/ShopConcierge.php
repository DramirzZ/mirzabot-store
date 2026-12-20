<?php
declare(strict_types=1);

/**
 * Wave 6 — Offline In-Chat Shop Concierge (<20ms, zero LLM cost)
 * 3 short inline questions (devices, usage pattern, budget) -> scores active DB plans
 * -> returns top 2 recommendations with direct buy callback buttons.
 */

function concierge_texts(string $lang = 'fa'): array
{
    $l = in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) ? $lang : 'fa';
    $t = [
        'fa' => [
            'btn'      => '✨ پیشنهاد هوشمند پلن',
            'q1'       => "🧭 <b>مشاور هوشمند خرید (سؤال ۱ از ۳)</b>\nبه چند دستگاه هم‌زمان نیاز دارید؟",
            'd1'       => '📱 ۱ تا ۲ دستگاه', 'd2' => '💻 ۳ تا ۴ دستگاه', 'd3' => '🏠 ۵ دستگاه و بیشتر',
            'q2'       => "🧭 <b>مشاور هوشمند خرید (سؤال ۲ از ۳)</b>\nالگوی مصرف شما چیست؟",
            'u_light'  => '💬 سبک (وب‌گردی و پیام‌رسان)', 'u_daily' => '⚡ روزمره (اینستاگرام و یوتیوب)', 'u_heavy' => '🎮 سنگین (گیم، استریم 4K، دانلود)',
            'q3'       => "🧭 <b>مشاور هوشمند خرید (سؤال ۳ از ۳)</b>\nبازه بودجه مدنظر شما؟",
            'b_low'    => '💰 اقتصادی', 'b_mid' => '💎 متعادل', 'b_high' => '👑 بدون محدودیت (حرفه‌ای)',
            'res_head' => "✨ <b>بهترین پلن‌های پیشنهادی برای شما:</b>\n\n",
            'buy_now'  => '🛒 خرید ',
            'empty'    => '⚠️ در حال حاضر پلن فعالی در فروشگاه ثبت نشده است.',
            'retry'    => '🔄 شروع مجدد مشاور',
        ],
        'en' => [
            'btn'      => '✨ Smart Plan Concierge',
            'q1'       => "🧭 <b>Smart Plan Concierge (1/3)</b>\nHow many devices will connect?",
            'd1'       => '📱 1–2 devices', 'd2' => '💻 3–4 devices', 'd3' => '🏠 5+ devices',
            'q2'       => "🧭 <b>Smart Plan Concierge (2/3)</b>\nWhat is your typical usage?",
            'u_light'  => '💬 Light (chat & web)', 'u_daily' => '⚡ Daily (social & video)', 'u_heavy' => '🎮 Heavy (gaming, 4K, downloads)',
            'q3'       => "🧭 <b>Smart Plan Concierge (3/3)</b>\nChoose your budget tier:",
            'b_low'    => '💰 Budget', 'b_mid' => '💎 Balanced', 'b_high' => '👑 Pro / Unlimited',
            'res_head' => "✨ <b>Top Recommended Plans for You:</b>\n\n",
            'buy_now'  => '🛒 Buy ',
            'empty'    => '⚠️ No active plans are currently available.',
            'retry'    => '🔄 Restart Concierge',
        ],
        'ar' => [
            'btn'      => '✨ مستشار الباقات الذكي',
            'q1'       => "🧭 <b>مستشار الباقات (1/3)</b>\nكم عدد الأجهزة التي ستستخدمها؟",
            'd1'       => '📱 1–2 جهاز', 'd2' => '💻 3–4 أجهزة', 'd3' => '🏠 5+ أجهزة',
            'q2'       => "🧭 <b>مستشار الباقات (2/3)</b>\nما هو نمط استخدامك؟",
            'u_light'  => '💬 خفيف (تصفح ورسائل)', 'u_daily' => '⚡ يومي (فيديو وتواصل)', 'u_heavy' => '🎮 مكثف (ألعاب وبث 4K)',
            'q3'       => "🧭 <b>مستشار الباقات (3/3)</b>\nاختر نطاق الميزانية:",
            'b_low'    => '💰 اقتصادي', 'b_mid' => '💎 متوازن', 'b_high' => '👑 احترافي',
            'res_head' => "✨ <b>أفضل الباقات المقترحة لك:</b>\n\n",
            'buy_now'  => '🛒 شراء ',
            'empty'    => '⚠️ لا توجد باقات نشطة حالياً.',
            'retry'    => '🔄 إعادة البدء',
        ],
        'ru' => [
            'btn'      => '✨ Умный подбор тарифа',
            'q1'       => "🧭 <b>Умный подбор тарифа (1/3)</b>\nСколько устройств планируется?",
            'd1'       => '📱 1–2 устройства', 'd2' => '💻 3–4 устройства', 'd3' => '🏠 5+ устройств',
            'q2'       => "🧭 <b>Умный подбор тарифа (2/3)</b>\nКакой у вас сценарий использования?",
            'u_light'  => '💬 Лёгкий (мессенджеры)', 'u_daily' => '⚡ Ежедневный (видео, соцсети)', 'u_heavy' => '🎮 Интенсивный (игры, 4K)',
            'q3'       => "🧭 <b>Умный подбор тарифа (3/3)</b>\nВыберите бюджет:",
            'b_low'    => '💰 Эконом', 'b_mid' => '💎 Оптимальный', 'b_high' => '👑 Премиум',
            'res_head' => "✨ <b>Лучшие тарифы для вас:</b>\n\n",
            'buy_now'  => '🛒 Купить ',
            'empty'    => '⚠️ Активных тарифов пока нет.',
            'retry'    => '🔄 Начать заново',
        ],
        'zh' => [
            'btn'      => '✨ 智能套餐推荐',
            'q1'       => "🧭 <b>智能套餐顾问（第 1/3 步）</b>\n您需要几台设备同时使用？",
            'd1'       => '📱 1–2 台设备', 'd2' => '💻 3–4 台设备', 'd3' => '🏠 5 台及以上',
            'q2'       => "🧭 <b>智能套餐顾问（第 2/3 步）</b>\n您的日常使用习惯是？",
            'u_light'  => '💬 轻度（网页与聊天）', 'u_daily' => '⚡ 日常（社交与视频）', 'u_heavy' => '🎮 重度（游戏、4K、下载）',
            'q3'       => "🧭 <b>智能套餐顾问（第 3/3 步）</b>\n请选择预算档位：",
            'b_low'    => '💰 经济实惠', 'b_mid' => '💎 均衡优选', 'b_high' => '👑 旗舰不限',
            'res_head' => "✨ <b>为您精选的最佳套餐：</b>\n\n",
            'buy_now'  => '🛒 立即购买 ',
            'empty'    => '⚠️ 暂无可用套餐。',
            'retry'    => '🔄 重新匹配',
        ],
    ];
    return $t[$l];
}

function concierge_step_payload(int $step, string $devices = '', string $usage = '', string $lang = 'fa'): array
{
    $tx = concierge_texts($lang);
    if ($step === 1) {
        return [
            'text' => $tx['q1'],
            'keyboard' => json_encode(['inline_keyboard' => [
                [['text' => $tx['d1'], 'callback_data' => 'concierge_q1_1']],
                [['text' => $tx['d2'], 'callback_data' => 'concierge_q1_2']],
                [['text' => $tx['d3'], 'callback_data' => 'concierge_q1_3']],
            ]], JSON_UNESCAPED_UNICODE),
        ];
    }
    if ($step === 2) {
        return [
            'text' => $tx['q2'],
            'keyboard' => json_encode(['inline_keyboard' => [
                [['text' => $tx['u_light'], 'callback_data' => "concierge_q2_{$devices}_light"]],
                [['text' => $tx['u_daily'], 'callback_data' => "concierge_q2_{$devices}_daily"]],
                [['text' => $tx['u_heavy'], 'callback_data' => "concierge_q2_{$devices}_heavy"]],
            ]], JSON_UNESCAPED_UNICODE),
        ];
    }
    return [
        'text' => $tx['q3'],
        'keyboard' => json_encode(['inline_keyboard' => [
            [['text' => $tx['b_low'],  'callback_data' => "concierge_q3_{$devices}_{$usage}_low"]],
            [['text' => $tx['b_mid'],  'callback_data' => "concierge_q3_{$devices}_{$usage}_mid"]],
            [['text' => $tx['b_high'], 'callback_data' => "concierge_q3_{$devices}_{$usage}_high"]],
        ]], JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Score active VPN plans offline and return top 2 matches.
 */
function concierge_recommend(PDO $pdo, string $devices, string $usage, string $budget, int $limit = 2): array
{
    $rows = $pdo->query("
        SELECT DISTINCT p.id, p.code_product, p.name_product, p.price_product, p.Volume_constraint, p.Service_time, p.Location, p.limit_ip, p.is_custom_volume
        FROM product p
        INNER JOIN marzban_panel mp ON (p.Location = mp.name_panel OR p.Location = '/all')
        WHERE mp.status = 'active'
          AND (p.status_product IS NULL OR p.status_product = '' OR p.status_product = 'active' OR p.status_product = '1')
          AND p.price_product > 0
        ORDER BY p.display_order ASC, p.id ASC
        LIMIT 120
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return [];
    }

    $prices = array_map(static fn($r) => (float) $r['price_product'], $rows);
    sort($prices, SORT_NUMERIC);
    $n = count($prices);
    $p33 = $prices[(int) floor(($n - 1) * 0.33)];
    $p66 = $prices[(int) floor(($n - 1) * 0.66)];

    $targetGb = match ($usage) {
        'light' => 15.0,
        'heavy' => 80.0,
        default => 35.0,
    };
    $deviceMult = match ($devices) {
        '2' => 1.5,
        '3' => 2.2,
        default => 1.0,
    };
    $targetGb *= $deviceMult;
    $minUserLimit = match ($devices) {
        '2' => 3,
        '3' => 5,
        default => 1,
    };

    $scored = [];
    foreach ($rows as $r) {
        if (function_exists('isTestProductRow') && isTestProductRow($r)) {
            continue;
        }
        $isCustom = !empty($r['is_custom_volume']);
        $vol = (float) ($r['Volume_constraint'] ?? 0);
        $price = (float) ($r['price_product'] ?? 0);
        $days = max(1, (int) ($r['Service_time'] ?? 30));
        $uLim = (int) ($r['limit_ip'] ?? 0);

        $score = 50.0;

        // Volume fit (0 = unlimited only for non-custom-volume plans)
        if ($isCustom) {
            $score += ($usage === 'heavy' || $budget === 'high') ? 22.0 : 8.0;
        } elseif ($vol <= 0.0) {
            $score += ($usage === 'heavy' || $budget === 'high') ? 32.0 : 14.0;
        } else {
            $ratio = $vol / max(1.0, $targetGb);
            if ($ratio >= 0.75 && $ratio <= 1.6) {
                $score += 30.0;
            } elseif ($ratio >= 0.45 && $ratio <= 2.5) {
                $score += 18.0;
            } else {
                $score += max(0.0, 12.0 - abs(log(max(0.1, $ratio))) * 8.0);
            }
        }

        // Budget fit
        if ($budget === 'low') {
            $score += $price <= $p33 ? 25.0 : ($price <= $p66 ? 10.0 : -8.0);
        } elseif ($budget === 'mid') {
            $score += ($price >= $p33 && $price <= $p66) ? 25.0 : 12.0;
        } else {
            $score += $price >= $p66 ? 22.0 : 12.0;
        }

        // Device limit fit (0 = unlimited)
        if ($uLim === 0 || $uLim >= $minUserLimit) {
            $score += 10.0;
        } else {
            $score -= 10.0;
        }

        // Slight value bonus for longer durations on heavy/pro
        if ($days >= 30) {
            $score += 3.0;
        }

        $r['match_score'] = (int) max(1, min(99, round($score)));
        $scored[] = $r;
    }

    usort($scored, static fn($a, $b) => $b['match_score'] <=> $a['match_score'] ?: ((float) $a['price_product'] <=> (float) $b['price_product']));
    return array_slice($scored, 0, max(1, min(5, $limit)));
}
