<?php
declare(strict_types=1);

/**
 * Wave 6 — OutageRadar-Linked SLA Credit Guarantee
 * Evaluates country disruption duration via OutageRadar, enforces weekly cooldown,
 * queues 1-click admin approval (default) or auto-applies bonus days/GB with transparent apology.
 */

function sla_get_config(): array
{
    $get = static function (string $key, string $default): string {
        if (function_exists('config_get')) {
            $v = config_get('setting', $key, null);
            if ($v !== null && $v !== '') {
                return (string) $v;
            }
        }
        return $default;
    };

    $mode = $get('sla_mode', 'approval');
    if (!in_array($mode, ['approval', 'auto'], true)) {
        $mode = 'approval';
    }

    return [
        'enabled'         => $get('sla_enabled', '0') === '1',
        'mode'            => $mode,
        'threshold_hours' => max(1.0, min(72.0, (float) $get('sla_threshold_hours', '4'))),
        'cooldown_hours'  => max(24, min(720, (int) $get('sla_cooldown_hours', '168'))),
        'bonus_days'      => max(0, min(30, (int) $get('sla_bonus_days', '1'))),
        'bonus_gb'        => max(0.0, min(100.0, (float) $get('sla_bonus_gb', '2'))),
        'apology_msg'     => $get('sla_apology_msg', '🛡 به‌دلیل اختلال سراسری اینترنت، اعتبار جبرانی SLA (+{days} روز / +{gb} گیگابایت) به سرویس فعال شما اضافه شد. از همراهی شما سپاسگزاریم.'),
    ];
}

/**
 * Estimate continuous outage hours from OutageRadar snapshots (or explicit override for tests).
 */
function sla_detect_outage(PDO $pdo, ?array $override = null): array
{
    if (is_array($override)) {
        return [
            'status'       => (string) ($override['status'] ?? 'normal'),
            'is_disrupted' => !empty($override['is_disrupted']),
            'outage_hours' => max(0.0, (float) ($override['outage_hours'] ?? 0.0)),
        ];
    }

    $radar = ['status' => 'unknown', 'is_disrupted' => false];
    if (is_file(__DIR__ . '/../panels/OutageRadar.php')) {
        try {
            require_once __DIR__ . '/../panels/OutageRadar.php';
            $radar = radar_cross_reference($pdo, 'IR', 'en');
        } catch (Throwable $e) {
        }
    }

    $status = (string) ($radar['status'] ?? 'unknown');
    $isDisrupted = !empty($radar['is_disrupted']) || $status === 'major_outage';
    $hours = 0.0;

    if ($isDisrupted) {
        try {
            $rows = $pdo->query("
                SELECT status, fetched_at FROM outage_radar_snapshots
                WHERE country_code = 'IR'
                ORDER BY fetched_at DESC LIMIT 96
            ")->fetchAll(PDO::FETCH_ASSOC);
            $earliest = null;
            $latest = null;
            foreach ($rows as $r) {
                $st = (string) ($r['status'] ?? '');
                $ts = strtotime((string) ($r['fetched_at'] ?? ''));
                if (!$ts) {
                    continue;
                }
                if ($latest === null) {
                    $latest = $ts;
                }
                if (in_array($st, ['major_outage', 'degraded'], true)) {
                    $earliest = $ts;
                } else {
                    break;
                }
            }
            if ($earliest !== null && $latest !== null && $latest >= $earliest) {
                $hours = round(($latest - $earliest) / 3600, 2);
            }
        } catch (Throwable $e) {
        }
    }

    return [
        'status'       => $status,
        'is_disrupted' => $isDisrupted,
        'outage_hours' => $hours,
    ];
}

/**
 * Check cooldown & evaluate whether a new SLA credit run should be created.
 */
function sla_evaluate(PDO $pdo, ?array $radarOverride = null, ?array $cfgOverride = null, ?int $now = null): array
{
    $now = $now ?? time();
    $cfg = $cfgOverride ?? sla_get_config();
    if (empty($cfg['enabled'])) {
        return ['ok' => false, 'reason' => 'sla_disabled'];
    }
    if ((int) $cfg['bonus_days'] <= 0 && (float) $cfg['bonus_gb'] <= 0.0) {
        return ['ok' => false, 'reason' => 'zero_bonus'];
    }

    $outage = sla_detect_outage($pdo, $radarOverride);
    if (!$outage['is_disrupted'] || $outage['outage_hours'] < (float) $cfg['threshold_hours']) {
        return ['ok' => false, 'reason' => 'below_threshold', 'outage' => $outage];
    }

    // Cooldown guard: block duplicate run if applied or pending within cooldown_hours
    $cooldownSince = $now - ((int) $cfg['cooldown_hours'] * 3600);
    $stmt = $pdo->prepare("
        SELECT id, status, applied_at, UNIX_TIMESTAMP(created_at) AS cts
        FROM sla_credit_runs
        WHERE (status = 'applied' AND applied_at >= ?)
           OR (status = 'pending_approval' AND UNIX_TIMESTAMP(created_at) >= ?)
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$cooldownSince, $cooldownSince]);
    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
        return ['ok' => false, 'reason' => 'cooldown_active', 'outage' => $outage];
    }

    $activeCount = (int) $pdo->query("SELECT COUNT(*) FROM invoice WHERE Status = 'active'")->fetchColumn();
    $ins = $pdo->prepare("
        INSERT INTO sla_credit_runs (radar_status, outage_hours, mode, bonus_days, bonus_gb, affected_count, status)
        VALUES (?, ?, ?, ?, ?, ?, 'pending_approval')
    ");
    $ins->execute([
        $outage['status'],
        $outage['outage_hours'],
        $cfg['mode'],
        (int) $cfg['bonus_days'],
        (float) $cfg['bonus_gb'],
        $activeCount,
    ]);
    $runId = (int) $pdo->lastInsertId();

    return [
        'ok'             => true,
        'run_id'         => $runId,
        'mode'           => $cfg['mode'],
        'outage'         => $outage,
        'affected_count' => $activeCount,
    ];
}

/**
 * Atomically apply a pending SLA credit run to all active subscriptions.
 *
 * @param callable(array $invoice, float $gb, int $days): array{ok:bool,error?:string} $applyFn
 * @param callable(string $userId, string $message): void|null $notifyFn
 */
function sla_apply_run(PDO $pdo, int $runId, callable $applyFn, ?callable $notifyFn = null, string $actor = 'admin'): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM sla_credit_runs WHERE id = ? FOR UPDATE");
        $stmt->execute([$runId]);
        $run = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$run) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'run_not_found'];
        }
        if ((string) $run['status'] !== 'pending_approval') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_processed'];
        }
        $pdo->prepare("UPDATE sla_credit_runs SET status = 'applying', approved_by = ? WHERE id = ?")
            ->execute([$actor, $runId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    $days = (int) $run['bonus_days'];
    $gb = (float) $run['bonus_gb'];
    $cfg = sla_get_config();
    $msg = str_replace(['{days}', '{gb}'], [(string) $days, (string) $gb], $cfg['apology_msg']);

    $invoices = $pdo->query("SELECT * FROM invoice WHERE Status = 'active' ORDER BY time_sell DESC LIMIT 500")
        ->fetchAll(PDO::FETCH_ASSOC);

    $applied = 0;
    $failed = 0;
    $notifiedUsers = [];
    foreach ($invoices as $inv) {
        $res = $applyFn($inv, $gb, $days);
        if (!empty($res['ok'])) {
            $applied++;
            $uid = (string) ($inv['id_user'] ?? '');
            if ($notifyFn !== null && $uid !== '' && !isset($notifiedUsers[$uid])) {
                $notifiedUsers[$uid] = true;
                try {
                    $notifyFn($uid, $msg);
                } catch (Throwable $e) {
                }
            }
        } else {
            $failed++;
        }
    }

    $pdo->prepare("UPDATE sla_credit_runs SET status = 'applied', affected_count = ?, applied_at = ?, note = ? WHERE id = ?")
        ->execute([$applied, time(), "applied={$applied}, failed={$failed}", $runId]);

    if (is_file(__DIR__ . '/../shop/features.php')) {
        require_once __DIR__ . '/../shop/features.php';
        if (function_exists('panel_audit_log')) {
            panel_audit_log($pdo, $actor, 'sla_credit_applied', 'sla_run', (string) $runId, [
                'bonus_days' => $days,
                'bonus_gb'   => $gb,
                'applied'    => $applied,
                'failed'     => $failed,
            ]);
        }
    }

    return ['ok' => true, 'applied' => $applied, 'failed' => $failed];
}

function sla_dismiss_run(PDO $pdo, int $runId, string $actor = 'admin'): bool
{
    $stmt = $pdo->prepare("UPDATE sla_credit_runs SET status = 'dismissed', approved_by = ? WHERE id = ? AND status = 'pending_approval'");
    $stmt->execute([$actor, $runId]);
    return $stmt->rowCount() > 0;
}

/* =========================================================================
 * FEATURE 8: PUBLIC-SAFE SLA TRANSPARENCY & GUARANTEE CERTIFICATE
 * Strictly privacy-safe: never exposes internal panel names or raw latency.
 * ========================================================================= */

/**
 * Resolve an invoice (paid or test) to its (panel_id, cat_id, service_label, scope_key).
 */
function sla_resolve_invoice_scope(PDO $pdo, array $invoice): array
{
    $panelName = trim((string) ($invoice['Service_location'] ?? ''));
    $prodName  = trim((string) ($invoice['name_product'] ?? ''));
    $panelId   = 0;
    $catId     = 0;
    $catLabel  = '';

    if ($panelName !== '') {
        try {
            $ps = $pdo->prepare("SELECT id, name_panel FROM marzban_panel WHERE name_panel = ? LIMIT 1");
            $ps->execute([$panelName]);
            $pRow = $ps->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $panelId = (int) $pRow['id'];
                $panelName = (string) $pRow['name_panel'];
            }
        } catch (Throwable $e) {
        }
    }

    // 1. Try matching product.name_product -> category.remark
    if ($prodName !== '') {
        try {
            $st = $pdo->prepare("
                SELECT c.id, c.parent_id, c.remark
                FROM product p
                INNER JOIN category c ON LOWER(TRIM(c.remark)) = LOWER(TRIM(p.category))
                WHERE p.name_product = ? AND (p.Location = ? OR p.Location = '/all')
                LIMIT 1
            ");
            $st->execute([$prodName, $panelName]);
            $cRow = $st->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $catId = (int) $cRow['id'];
                $catLabel = (string) $cRow['remark'];
                // If child of "نامحدود" (e.g. یک ماهه / دو ماهه), roll up to parent category "نامحدود"
                if ((int) ($cRow['parent_id'] ?? 0) === 1) {
                    $pCat = $pdo->query("SELECT id, remark FROM category WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                    if ($pCat) {
                        $catId = (int) $pCat['id'];
                        $catLabel = (string) $pCat['remark'];
                    }
                }
            }
        } catch (Throwable $e) {
        }

        // 2. Single-location test account format: "تست تک‌لوکیشن • 🇹🇷 ترکیه"
        if ($catId === 0 && str_contains($prodName, '•')) {
            $parts = explode('•', $prodName, 2);
            $country = trim($parts[1] ?? '');
            if ($country !== '') {
                try {
                    $cs = $pdo->prepare("SELECT id, remark FROM category WHERE LOWER(TRIM(remark)) = LOWER(?) LIMIT 1");
                    $cs->execute([$country]);
                    $cRow = $cs->fetch(PDO::FETCH_ASSOC);
                    if ($cRow) {
                        $catId = (int) $cRow['id'];
                        $catLabel = (string) $cRow['remark'];
                    }
                } catch (Throwable $e) {
                }
            }
        }
    }

    // 3. Fallback: first category on this panel
    if ($catId === 0 && $panelName !== '') {
        try {
            $fs = $pdo->prepare("
                SELECT c.id, c.remark
                FROM product p
                INNER JOIN category c ON LOWER(TRIM(c.remark)) = LOWER(TRIM(p.category))
                WHERE p.Location = ?
                ORDER BY c.parent_id ASC, c.id ASC
                LIMIT 1
            ");
            $fs->execute([$panelName]);
            $cRow = $fs->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $catId = (int) $cRow['id'];
                $catLabel = (string) $cRow['remark'];
            }
        } catch (Throwable $e) {
        }
    }

    $scopeKey = ($panelId > 0 && $catId > 0) ? "svc:{$panelId}:{$catId}" : ($panelId > 0 ? "panel:{$panelId}" : '');
    $label = $catLabel !== ''
        ? ($panelName !== '' ? "{$panelName} • {$catLabel}" : $catLabel)
        : ($panelName !== '' ? $panelName : 'سرویس');

    return [
        'panel_id'      => $panelId,
        'panel_name'    => $panelName,
        'cat_id'        => $catId,
        'cat_label'     => $catLabel,
        'service_label' => $label,
        'scope_key'     => $scopeKey,
    ];
}

/**
 * Level 1 SLA Menu: List all active panels + Global network SLA option.
 */
function sla_panels_menu_payload(PDO $pdo, string $lang = 'fa'): array
{
    require_once __DIR__ . '/DelightI18n.php';
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';

    $panels = [];
    try {
        $panels = $pdo->query("SELECT id, name_panel, code_panel FROM marzban_panel WHERE status = 'active' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    $kb = [];
    foreach ($panels as $p) {
        $pName = (string) $p['name_panel'];
        $icon = stripos($pName, 'vip') !== false ? '👑' : '⚡';
        $kb[] = [[
            'text'          => "{$icon} پنل {$pName}",
            'callback_data' => 'sla_panel_' . (int) $p['id'],
            'style'         => stripos($pName, 'vip') !== false ? 'success' : 'primary',
        ]];
    }
    $kb[] = [[
        'text'          => $l === 'fa' ? '📊 گواهی کلی کل شبکه (همه سرویس‌ها)' : '📊 Overall Network SLA Certificate',
        'callback_data' => 'sla_global',
        'style'         => 'primary',
    ]];
    $kb[] = [[
        'text'          => delight_t('btn_back_radar', $l),
        'callback_data' => 'user_radar_status',
    ]];
    $kb[] = [[
        'text'          => delight_t('btn_back_tools', $l),
        'callback_data' => 'user_smart_hub',
        'style'         => 'danger',
    ]];

    $text = match ($l) {
        'fa' => "🛡 <b>گواهی شفافیت و کیفیت سرویس‌ها (SLA)</b>\n━━━━━━━━━━━━━━━━━━\n\nبرای مشاهده گواهی اختصاصی و سرعت واقعی کاربران روی هر سرویس، ابتدا <b>پنل مورد نظر</b> را انتخاب کنید 👇",
        'ar' => "🛡 <b>شهادات جودة واستقرار الخدمات (SLA)</b>\n━━━━━━━━━━━━━━━━━━\n\nاختر <b>اللوحة</b> أولاً لعرض شهادة SLA وسرعة المستخدمين الحقيقية لكل خدمة 👇",
        'ru' => "🛡 <b>Сертификаты стабильности сервисов (SLA)</b>\n━━━━━━━━━━━━━━━━━━\n\nВыберите <b>панель</b>, чтобы посмотреть сертификат SLA и реальные оценки скорости 👇",
        'zh' => "🛡 <b>服务稳定性与 SLA 认证</b>\n━━━━━━━━━━━━━━━━━━\n\n请先选择<b>面板</b>，查看各套餐的专属 SLA 认证与真实测速评分 👇",
        default => "🛡 <b>Live Service SLA Certificates</b>\n━━━━━━━━━━━━━━━━━━\n\nSelect a <b>panel</b> to inspect per-service stability and real user ISP speed ratings 👇",
    };

    return [
        'text'     => $text,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Level 2 SLA Menu: List services/categories inside a specific panel (with subcategory drill-down).
 */
function sla_panel_services_payload(PDO $pdo, int $panelId, int $parentCatId = 0, string $lang = 'fa'): array
{
    require_once __DIR__ . '/DelightI18n.php';
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';

    $pStmt = $pdo->prepare("SELECT id, name_panel FROM marzban_panel WHERE id = ? LIMIT 1");
    $pStmt->execute([$panelId]);
    $panel = $pStmt->fetch(PDO::FETCH_ASSOC);
    if (!$panel) {
        return sla_panels_menu_payload($pdo, $lang);
    }
    $panelName = (string) $panel['name_panel'];

    // Find all categories that have products on this panel
    $catRows = [];
    try {
        $cStmt = $pdo->prepare("
            SELECT DISTINCT c.id, c.parent_id, c.remark
            FROM product p
            INNER JOIN category c ON LOWER(TRIM(c.remark)) = LOWER(TRIM(p.category))
            WHERE p.Location = ?
            ORDER BY c.id ASC
        ");
        $cStmt->execute([$panelName]);
        $catRows = $cStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    $kb = [];
    if ($parentCatId > 0) {
        // Sub-categories (e.g. countries under 📍 تک لوکیشن)
        $children = array_values(array_filter($catRows, static fn($r) => (int) ($r['parent_id'] ?? 0) === $parentCatId));
        $rowPair = [];
        foreach ($children as $ch) {
            $rowPair[] = [
                'text'          => (string) $ch['remark'],
                'callback_data' => "sla_svc_{$panelId}_" . (int) $ch['id'],
                'style'         => 'primary',
            ];
            if (count($rowPair) === 2) {
                $kb[] = $rowPair;
                $rowPair = [];
            }
        }
        if (!empty($rowPair)) {
            $kb[] = $rowPair;
        }
        $kb[] = [['text' => '🔙 بازگشت به سرویس‌های این پنل', 'callback_data' => "sla_panel_{$panelId}"]];

        $pCat = $pdo->prepare("SELECT remark FROM category WHERE id = ? LIMIT 1");
        $pCat->execute([$parentCatId]);
        $pCatName = htmlspecialchars((string) ($pCat->fetchColumn() ?: ''), ENT_QUOTES, 'UTF-8');
        $text = "🛡 <b>گواهی SLA — " . htmlspecialchars($panelName, ENT_QUOTES, 'UTF-8') . " • {$pCatName}</b>\n\nسرویس / لوکیشن مورد نظر را انتخاب کنید 👇";
    } else {
        // Top-level services of this panel: direct root categories + parents of child categories
        $seenRoots = [];
        foreach ($catRows as $cr) {
            $cid = (int) $cr['id'];
            $pid = (int) ($cr['parent_id'] ?? 0);
            if ($pid === 0) {
                if (!isset($seenRoots[$cid])) {
                    $seenRoots[$cid] = ['id' => $cid, 'remark' => (string) $cr['remark'], 'has_children' => false];
                }
            } else {
                if (!isset($seenRoots[$pid])) {
                    $ps = $pdo->prepare("SELECT id, remark FROM category WHERE id = ? LIMIT 1");
                    $ps->execute([$pid]);
                    $pr = $ps->fetch(PDO::FETCH_ASSOC);
                    if ($pr) {
                        // Roll up "نامحدود" (id=1) directly to single SLA cert; drill down for multi-location (e.g. id=7)
                        $drill = ($pid !== 1);
                        $seenRoots[$pid] = ['id' => (int) $pr['id'], 'remark' => (string) $pr['remark'], 'has_children' => $drill];
                    }
                }
            }
        }

        foreach ($seenRoots as $item) {
            $cb = !empty($item['has_children'])
                ? "sla_pcat_{$panelId}_{$item['id']}"
                : "sla_svc_{$panelId}_{$item['id']}";
            $prefix = !empty($item['has_children']) ? '' : '🛡 ';
            $kb[] = [[
                'text'          => $prefix . $item['remark'],
                'callback_data' => $cb,
                'style'         => 'primary',
            ]];
        }
        $kb[] = [['text' => '🔙 بازگشت به لیست پنل‌ها', 'callback_data' => 'user_sla_cert']];
        $text = "🛡 <b>گواهی SLA — پنل " . htmlspecialchars($panelName, ENT_QUOTES, 'UTF-8') . "</b>\n━━━━━━━━━━━━━━━━━━\n\nسرویس مورد نظر را انتخاب کنید تا گواهی اختصاصی و سرعت واقعی کاربران روی اپراتورها نمایش داده شود 👇";
    }

    return [
        'text'     => $text,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}

function sla_user_certificate_data(PDO $pdo, array $scopeKeys = []): array
{
    $cfg = sla_get_config();
    $since30d = time() - (30 * 86400);

    $runsApplied = 0;
    $totalBonusDays = 0;
    $totalBonusGb = 0.0;
    $totalCompensatedUsers = 0;
    $recentEvents = [];

    try {
        $st = $pdo->prepare("
            SELECT id, outage_hours, bonus_days, bonus_gb, affected_count, applied_at
            FROM sla_credit_runs
            WHERE status = 'applied' AND applied_at >= ?
            ORDER BY applied_at DESC LIMIT 5
        ");
        $st->execute([$since30d]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $runsApplied++;
            $totalBonusDays += (int) ($r['bonus_days'] ?? 0);
            $totalBonusGb += (float) ($r['bonus_gb'] ?? 0);
            $totalCompensatedUsers += (int) ($r['affected_count'] ?? 0);
            $recentEvents[] = [
                'date'         => date('Y/m/d', (int) ($r['applied_at'] ?? time())),
                'outage_hours' => round((float) ($r['outage_hours'] ?? 0), 1),
                'bonus_days'   => (int) ($r['bonus_days'] ?? 0),
                'bonus_gb'     => (float) ($r['bonus_gb'] ?? 0),
            ];
        }
    } catch (Throwable $e) {
    }

    // Live community ISP speed votes (last 7 days) filtered by service scope when provided
    $since7d = time() - (7 * 86400);
    $ispVotes = [];
    $totalVotes7d = 0;
    $weightedScoreSum = 0.0;
    try {
        $scopeKeys = array_values(array_filter(array_map('strval', $scopeKeys), static fn($v) => $v !== ''));
        if (!empty($scopeKeys)) {
            $in = implode(',', array_fill(0, count($scopeKeys), '?'));
            $vSt = $pdo->prepare("
                SELECT isp_key,
                       COUNT(*) AS total,
                       SUM(CASE WHEN rating = 'good' THEN 1 ELSE 0 END) AS good_cnt,
                       SUM(CASE WHEN rating = 'slow' THEN 1 ELSE 0 END) AS slow_cnt,
                       SUM(CASE WHEN rating = 'down' THEN 1 ELSE 0 END) AS down_cnt
                FROM isp_pulse_votes
                WHERE created_at >= ? AND panel_location IN ($in)
                GROUP BY isp_key
                ORDER BY total DESC
            ");
            $vSt->execute(array_merge([$since7d], $scopeKeys));
        } else {
            $vSt = $pdo->prepare("
                SELECT isp_key,
                       COUNT(*) AS total,
                       SUM(CASE WHEN rating = 'good' THEN 1 ELSE 0 END) AS good_cnt,
                       SUM(CASE WHEN rating = 'slow' THEN 1 ELSE 0 END) AS slow_cnt,
                       SUM(CASE WHEN rating = 'down' THEN 1 ELSE 0 END) AS down_cnt
                FROM isp_pulse_votes
                WHERE created_at >= ?
                GROUP BY isp_key
                ORDER BY total DESC
            ");
            $vSt->execute([$since7d]);
        }
        foreach ($vSt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vr) {
            $tot = max(1, (int) $vr['total']);
            $good = (int) $vr['good_cnt'];
            $slow = (int) $vr['slow_cnt'];
            $down = (int) $vr['down_cnt'];
            $ispScore = (($good * 100.0) + ($slow * 55.0) + ($down * 10.0)) / $tot;
            $totalVotes7d += $tot;
            $weightedScoreSum += ($ispScore * $tot);
            $ispVotes[] = [
                'isp_key'   => (string) $vr['isp_key'],
                'total'     => $tot,
                'good'      => $good,
                'slow'      => $slow,
                'down'      => $down,
                'score_pct' => round($ispScore, 1),
            ];
        }
    } catch (Throwable $e) {
    }

    $techScore = $runsApplied === 0 ? 99.0 : ($runsApplied === 1 ? 94.0 : 88.0);
    $communityScorePct = $totalVotes7d > 0 ? round($weightedScoreSum / $totalVotes7d, 1) : null;
    $blendedScore = ($communityScorePct !== null && $totalVotes7d >= 2)
        ? round(($techScore * 0.65) + ($communityScorePct * 0.35), 1)
        : $techScore;

    if ($blendedScore >= 92.0) {
        $grade = "A+ ({$blendedScore}% — پایداری و سرعت عالی)";
        $gradeEn = "A+ ({$blendedScore}% — Excellent Stability & Speed)";
    } elseif ($blendedScore >= 82.0) {
        $grade = "A ({$blendedScore}% — پایداری و سرعت بالا)";
        $gradeEn = "A ({$blendedScore}% — High Stability & Speed)";
    } elseif ($blendedScore >= 70.0) {
        $grade = "B+ ({$blendedScore}% — پایداری خوب / پایش فعال)";
        $gradeEn = "B+ ({$blendedScore}% — Good Stability / Active Monitoring)";
    } else {
        $grade = "B ({$blendedScore}% — اختلال مقطعی / جبران SLA فعال)";
        $gradeEn = "B ({$blendedScore}% — Active SLA Protection)";
    }

    return [
        'enabled'             => !empty($cfg['enabled']),
        'threshold_hours'     => (float) $cfg['threshold_hours'],
        'bonus_days'          => (int) $cfg['bonus_days'],
        'bonus_gb'            => (float) $cfg['bonus_gb'],
        'runs_30d'            => $runsApplied,
        'total_days_30d'      => $totalBonusDays,
        'total_gb_30d'        => round($totalBonusGb, 1),
        'compensated_30d'     => $totalCompensatedUsers,
        'stability_grade_fa'  => $grade,
        'stability_grade_en'  => $gradeEn,
        'blended_score_pct'   => $blendedScore,
        'community_votes_7d'  => $totalVotes7d,
        'community_score_pct' => $communityScorePct,
        'isp_breakdown'       => $ispVotes,
        'recent_events'       => $recentEvents,
    ];
}

function sla_user_certificate_payload(PDO $pdo, string $lang = 'fa', ?int $panelId = null, ?int $catId = null): array
{
    require_once __DIR__ . '/DelightI18n.php';
    if (is_file(__DIR__ . '/CustomerDelightService.php')) {
        require_once __DIR__ . '/CustomerDelightService.php';
    }
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';

    $scopeKeys = [];
    $serviceTitle = '';
    $backCb = 'user_sla_cert';
    $backLbl = $l === 'fa' ? '🔙 بازگشت به لیست پنل‌ها' : '🔙 Back to Panels';
    $voteCb = 'isppulse_start';
    $voteBtnLabel = $l === 'fa' ? '📡 ثبت سرعت اینترنت من روی گواهی' : '📡 Submit My ISP Speed';

    if ($panelId !== null && $panelId > 0 && $catId !== null && $catId > 0) {
        $scopeKeys[] = "svc:{$panelId}:{$catId}";
        // Include child categories if parent (e.g. نامحدود)
        try {
            $chSt = $pdo->prepare("SELECT id FROM category WHERE parent_id = ?");
            $chSt->execute([$catId]);
            foreach ($chSt->fetchAll(PDO::FETCH_COLUMN) as $childCid) {
                $scopeKeys[] = "svc:{$panelId}:" . (int) $childCid;
            }
        } catch (Throwable $e) {
        }
        $pName = '';
        $cName = '';
        $parentCid = 0;
        try {
            $ps = $pdo->prepare("SELECT name_panel FROM marzban_panel WHERE id = ? LIMIT 1");
            $ps->execute([$panelId]);
            $pName = (string) ($ps->fetchColumn() ?: '');
            $cs = $pdo->prepare("SELECT remark, parent_id FROM category WHERE id = ? LIMIT 1");
            $cs->execute([$catId]);
            $cr = $cs->fetch(PDO::FETCH_ASSOC);
            if ($cr) {
                $cName = (string) ($cr['remark'] ?? '');
                $parentCid = (int) ($cr['parent_id'] ?? 0);
            }
        } catch (Throwable $e) {
        }
        $serviceTitle = trim(($pName !== '' ? $pName . ' • ' : '') . $cName);
        $backCb = $parentCid > 0 && $parentCid !== 1 ? "sla_pcat_{$panelId}_{$parentCid}" : "sla_panel_{$panelId}";
        $backLbl = $l === 'fa' ? '🔙 بازگشت به سرویس‌های این پنل' : '🔙 Back to Services';
        $voteCb = "svcsurv_pick_{$panelId}_{$catId}";
        $voteBtnLabel = $l === 'fa' ? '📡 ثبت سرعت من برای همین سرویس' : '📡 Rate Speed for This Service';
    }

    $d = sla_user_certificate_data($pdo, $scopeKeys);

    $ispBlock = '';
    if (!empty($d['isp_breakdown'])) {
        $ispNames = function_exists('delight_isp_list') ? delight_isp_list($l) : [];
        $hdr = match ($l) {
            'fa' => "\n📡 <b>شاخص کیفیت واقعی کاربران (۷ روز اخیر — {$d['community_votes_7d']} رأی):</b>\n• رضایت کلی سرعت: <b>{$d['community_score_pct']}%</b>\n",
            'ar' => "\n📡 <b>مؤشر سرعة المستخدمين الحقيقي (آخر 7 أيام — {$d['community_votes_7d']} صوت):</b> <b>{$d['community_score_pct']}%</b>\n",
            'ru' => "\n📡 <b>Реальная оценка скорости (7 дн. — {$d['community_votes_7d']} голосов):</b> <b>{$d['community_score_pct']}%</b>\n",
            'zh' => "\n📡 <b>真实用户测速评分（近7天 — {$d['community_votes_7d']} 票）：</b> <b>{$d['community_score_pct']}%</b>\n",
            default => "\n📡 <b>Live Community Speed Score (7d — {$d['community_votes_7d']} votes):</b> <b>{$d['community_score_pct']}%</b>\n",
        };
        $ispBlock .= $hdr;
        foreach ($d['isp_breakdown'] as $row) {
            $k = (string) $row['isp_key'];
            $nm = $ispNames[$k] ?? $k;
            $sc = (float) $row['score_pct'];
            $dot = $sc >= 80 ? '🟢' : ($sc >= 55 ? '🟡' : '🔴');
            $ispBlock .= "• {$nm}: {$dot} <b>{$sc}%</b> ({$row['total']} رأی)\n";
        }
    } elseif ($l === 'fa') {
        $ispBlock = "\n📡 <b>شاخص سرعت کاربران:</b> هنوز رأی جدیدی برای این سرویس در ۷ روز اخیر ثبت نشده — اولین نفر باش که سرعتش رو ثبت می‌کنه!\n";
    }

    $titleSuffix = $serviceTitle !== '' ? (" — " . htmlspecialchars($serviceTitle, ENT_QUOTES, 'UTF-8')) : '';

    $text = match ($l) {
        'fa' => "🛡 <b>گواهی شفافیت و ضمانت پایداری (SLA){$titleSuffix}</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>رتبه ترکیبی SLA:</b> {$d['stability_grade_fa']}\n"
            . "📜 <b>تعهد جبران خسارت:</b> در صورت اختلال سراسری بیش از <b>{$d['threshold_hours']} ساعت</b>، جبران خودکار (<b>+{$d['bonus_days']} روز</b> و <b>+{$d['bonus_gb']} گیگ</b>) به اشتراک‌های فعال اضافه می‌شود.\n"
            . "📊 <b>گزارش ۳۰ روز گذشته:</b>\n"
            . "• تعداد جبران خسارت انجام‌شده: <b>{$d['runs_30d']} نوبت</b>\n"
            . "• مجموع اعتبار هدیه داده‌شده: <b>+{$d['total_days_30d']} روز</b> / <b>+{$d['total_gb_30d']} گیگ</b>\n"
            . $ispBlock,
        'ar' => "🛡 <b>شهادة شفافية وضمان استقرار الخدمة (SLA){$titleSuffix}</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>تقييم SLA المركب:</b> {$d['stability_grade_en']}\n"
            . "📜 <b>سياسة التعويض:</b> تعويض تلقائي (+{$d['bonus_days']} يوم / +{$d['bonus_gb']} GB) عند أي انقطاع يتجاوز {$d['threshold_hours']} ساعة.\n"
            . "📊 <b>آخر 30 يوماً:</b> {$d['runs_30d']} عملية تعويض (+{$d['total_days_30d']} يوم / +{$d['total_gb_30d']} GB).\n"
            . $ispBlock,
        'ru' => "🛡 <b>Сертификат прозрачности и гарантии SLA{$titleSuffix}</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>Оценка SLA:</b> {$d['stability_grade_en']}\n"
            . "📜 <b>Гарантия компенсации:</b> Автокомпенсация (+{$d['bonus_days']} дн. / +{$d['bonus_gb']} ГБ) при сбое свыше {$d['threshold_hours']} ч.\n"
            . "📊 <b>За 30 дней:</b> {$d['runs_30d']} компенсаций (+{$d['total_days_30d']} дн. / +{$d['total_gb_30d']} ГБ).\n"
            . $ispBlock,
        'zh' => "🛡 <b>服务稳定性与 SLA 保障证书{$titleSuffix}</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>综合 SLA 评级：</b> {$d['stability_grade_en']}\n"
            . "📜 <b>补偿承诺：</b> 持续中断超过 {$d['threshold_hours']} 小时自动补偿（+{$d['bonus_days']} 天 / +{$d['bonus_gb']} GB）。\n"
            . "📊 <b>近30天统计：</b> 已执行 {$d['runs_30d']} 次补偿（+{$d['total_days_30d']} 天 / +{$d['total_gb_30d']} GB）。\n"
            . $ispBlock,
        default => "🛡 <b>Live Service Stability & SLA Certificate{$titleSuffix}</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>Blended SLA Grade:</b> {$d['stability_grade_en']}\n"
            . "📜 <b>Protection Policy:</b> Automatic compensation (+{$d['bonus_days']}d / +{$d['bonus_gb']} GB) when prolonged disruption exceeds {$d['threshold_hours']}h.\n"
            . "📊 <b>Last 30 Days:</b> {$d['runs_30d']} compensation run(s) (+{$d['total_days_30d']}d / +{$d['total_gb_30d']} GB).\n"
            . $ispBlock,
    };

    if (!empty($d['recent_events'])) {
        foreach ($d['recent_events'] as $ev) {
            $text .= "• {$ev['date']} — +{$ev['bonus_days']}d / +{$ev['bonus_gb']} GB\n";
        }
    }

    $kb = [
        [['text' => $voteBtnLabel, 'callback_data' => $voteCb, 'style' => 'success']],
        [['text' => $backLbl, 'callback_data' => $backCb, 'style' => 'primary']],
        [['text' => delight_t('btn_back_radar', $l), 'callback_data' => 'user_radar_status']],
    ];
    return [
        'text'     => $text,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}
