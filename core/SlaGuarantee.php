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

function sla_user_certificate_data(PDO $pdo): array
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

    // Coarse 30-day stability grade derived from SLA runs (no raw latency or internal panel names)
    $grade = $runsApplied === 0 ? 'A+ (پایداری عالی)' : ($runsApplied === 1 ? 'A (پایداری بالا)' : 'B+ (پایش و جبران فعال)');
    $gradeEn = $runsApplied === 0 ? 'A+ (Excellent Stability)' : ($runsApplied === 1 ? 'A (High Stability)' : 'B+ (Active SLA Protection)');

    return [
        'enabled'          => !empty($cfg['enabled']),
        'threshold_hours'  => (float) $cfg['threshold_hours'],
        'bonus_days'       => (int) $cfg['bonus_days'],
        'bonus_gb'         => (float) $cfg['bonus_gb'],
        'runs_30d'         => $runsApplied,
        'total_days_30d'   => $totalBonusDays,
        'total_gb_30d'     => round($totalBonusGb, 1),
        'compensated_30d'  => $totalCompensatedUsers,
        'stability_grade_fa' => $grade,
        'stability_grade_en' => $gradeEn,
        'recent_events'    => $recentEvents,
    ];
}

function sla_user_certificate_payload(PDO $pdo, string $lang = 'fa'): array
{
    require_once __DIR__ . '/DelightI18n.php';
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';
    $d = sla_user_certificate_data($pdo);

    $text = match ($l) {
        'fa' => "🛡 <b>گواهی شفافیت و ضمانت پایداری سرویس (SLA)</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>رتبه پایداری ۳۰ روز اخیر:</b> {$d['stability_grade_fa']}\n"
            . "📜 <b>تعهد جبران خسارت:</b> در صورت اختلال سراسری بیش از <b>{$d['threshold_hours']} ساعت</b>، جبران خودکار (<b>+{$d['bonus_days']} روز</b> و <b>+{$d['bonus_gb']} گیگ</b>) به اشتراک‌های فعال اضافه می‌شود.\n"
            . "📊 <b>گزارش ۳۰ روز گذشته:</b>\n"
            . "• تعداد جبران خسارت انجام‌شده: <b>{$d['runs_30d']} نوبت</b>\n"
            . "• مجموع اعتبار هدیه داده‌شده: <b>+{$d['total_days_30d']} روز</b> / <b>+{$d['total_gb_30d']} گیگ</b>\n",
        'ar' => "🛡 <b>شهادة شفافية وضمان استقرار الخدمة (SLA)</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>تقييم الاستقرار (30 يوماً):</b> {$d['stability_grade_en']}\n"
            . "📜 <b>سياسة التعويض:</b> تعويض تلقائي (+{$d['bonus_days']} يوم / +{$d['bonus_gb']} GB) عند أي انقطاع يتجاوز {$d['threshold_hours']} ساعة.\n"
            . "📊 <b>آخر 30 يوماً:</b> {$d['runs_30d']} عملية تعويض (+{$d['total_days_30d']} يوم / +{$d['total_gb_30d']} GB).\n",
        'ru' => "🛡 <b>Сертификат прозрачности и гарантии SLA</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>Оценка стабильности (30 дн.):</b> {$d['stability_grade_en']}\n"
            . "📜 <b>Гарантия компенсации:</b> Автокомпенсация (+{$d['bonus_days']} дн. / +{$d['bonus_gb']} ГБ) при сбое свыше {$d['threshold_hours']} ч.\n"
            . "📊 <b>За 30 дней:</b> {$d['runs_30d']} компенсаций (+{$d['total_days_30d']} дн. / +{$d['total_gb_30d']} ГБ).\n",
        'zh' => "🛡 <b>服务稳定性与 SLA 保障证书</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>近30天稳定性评级：</b> {$d['stability_grade_en']}\n"
            . "📜 <b>补偿承诺：</b> 持续中断超过 {$d['threshold_hours']} 小时自动补偿（+{$d['bonus_days']} 天 / +{$d['bonus_gb']} GB）。\n"
            . "📊 <b>近30天统计：</b> 已执行 {$d['runs_30d']} 次补偿（+{$d['total_days_30d']} 天 / +{$d['total_gb_30d']} GB）。\n",
        default => "🛡 <b>Live Service Stability & SLA Guarantee Certificate</b>\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "🏆 <b>30-Day Stability Grade:</b> {$d['stability_grade_en']}\n"
            . "📜 <b>Protection Policy:</b> Automatic compensation (+{$d['bonus_days']}d / +{$d['bonus_gb']} GB) when prolonged disruption exceeds {$d['threshold_hours']}h.\n"
            . "📊 <b>Last 30 Days:</b> {$d['runs_30d']} compensation run(s) (+{$d['total_days_30d']}d / +{$d['total_gb_30d']} GB).\n",
    };

    if (!empty($d['recent_events'])) {
        foreach ($d['recent_events'] as $ev) {
            $text .= "• {$ev['date']} — +{$ev['bonus_days']}d / +{$ev['bonus_gb']} GB\n";
        }
    }

    $kb = [
        [['text' => delight_t('btn_back_radar', $l), 'callback_data' => 'user_radar_status', 'style' => 'primary']],
        [['text' => delight_t('btn_back_tools', $l), 'callback_data' => 'user_smart_hub', 'style' => 'danger']],
    ];
    return [
        'text'     => $text,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}
