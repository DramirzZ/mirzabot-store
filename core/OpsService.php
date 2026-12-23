<?php
declare(strict_types=1);

/**
 * Wave 3 — Operations & Support Service
 * Covers: End-to-End Panel Health Watchdog, 30-Day Status Page Summary,
 * Auto Ticket Triage, 1-Click Bonus GB/Days Compensation, and Calendar Monthly Reset.
 */

/**
 * Probe all active VPN panels via real HTTP/TLS check and record latency + status.
 */
function ops_probe_panels(PDO $pdo): array
{
    $now = time();
    $panels = $pdo->query("SELECT id, name_panel, url_panel, type FROM marzban_panel WHERE status = 'active' ORDER BY id ASC")
        ->fetchAll(PDO::FETCH_ASSOC);
    $results = [];

    foreach ($panels as $p) {
        $url = trim((string) ($p['url_panel'] ?? ''));
        $status = 'down';
        $latencyMs = 0;
        $detail = '';

        if (!function_exists('security_is_safe_public_url') && is_file(__DIR__ . '/SecurityAuth.php')) {
            require_once __DIR__ . '/SecurityAuth.php';
        }
        if ($url === '' || !preg_match('#^https?://#i', $url) || (function_exists('security_is_safe_public_url') && !security_is_safe_public_url($url))) {
            $detail = 'invalid_or_private_url';
        } else {
            $t0 = microtime(true);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOBODY         => false,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'StoreWatchdog/1.0',
            ]);
            curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);

            if ($errno === 0 && $httpCode > 0 && $httpCode < 500) {
                $status = $latencyMs > 2500 ? 'degraded' : 'up';
                $detail = 'HTTP ' . $httpCode;
            } elseif ($errno === 0 && $httpCode >= 500) {
                $status = 'degraded';
                $detail = 'HTTP ' . $httpCode;
            } else {
                $status = 'down';
                $detail = mb_substr($err !== '' ? $err : ('errno_' . $errno), 0, 180);
            }
        }

        $pdo->prepare("
            INSERT INTO service_health_history (panel_id, panel_name, status, latency_ms, detail, checked_at)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([(int) $p['id'], (string) $p['name_panel'], $status, $latencyMs, $detail, $now]);

        $results[] = [
            'panel_id'   => (int) $p['id'],
            'panel_name' => (string) $p['name_panel'],
            'status'     => $status,
            'latency_ms' => $latencyMs,
            'detail'     => $detail,
        ];
    }

    // Prune records older than 35 days
    $pdo->prepare("DELETE FROM service_health_history WHERE checked_at < ?")->execute([$now - (35 * 86400)]);

    return $results;
}

/**
 * Build 30-day uptime summary and daily status bars for public status.php.
 */
function ops_get_status_summary(PDO $pdo, int $days = 30): array
{
    $days = max(7, min(30, $days));
    $since = time() - ($days * 86400);
    $panels = $pdo->query("SELECT id, name_panel, type FROM marzban_panel WHERE status = 'active' ORDER BY display_order ASC, id ASC")
        ->fetchAll(PDO::FETCH_ASSOC);

    $dayKeys = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $dayKeys[] = date('Y-m-d', strtotime("-{$i} days"));
    }

    $out = [];
    foreach ($panels as $p) {
        $pid = (int) $p['id'];
        $stmt = $pdo->prepare("SELECT status, latency_ms, checked_at FROM service_health_history WHERE panel_id = ? AND checked_at >= ? ORDER BY checked_at ASC");
        $stmt->execute([$pid, $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total = count($rows);
        $upCnt = 0;
        $latSum = 0;
        $latest = ['status' => 'unknown', 'latency_ms' => 0, 'checked_at' => 0];
        $byDay = [];
        foreach ($rows as $r) {
            $st = (string) $r['status'];
            if ($st === 'up' || $st === 'degraded') {
                $upCnt++;
            }
            $latSum += (int) $r['latency_ms'];
            $latest = $r;
            $dk = date('Y-m-d', (int) $r['checked_at']);
            if (!isset($byDay[$dk])) {
                $byDay[$dk] = ['up' => 0, 'degraded' => 0, 'down' => 0];
            }
            if (isset($byDay[$dk][$st])) {
                $byDay[$dk][$st]++;
            }
        }

        $bars = [];
        foreach ($dayKeys as $dk) {
            if (!isset($byDay[$dk])) {
                $bars[] = ['day' => $dk, 'state' => 'empty'];
            } elseif ($byDay[$dk]['down'] > 0 && $byDay[$dk]['up'] === 0) {
                $bars[] = ['day' => $dk, 'state' => 'down'];
            } elseif ($byDay[$dk]['down'] > 0 || $byDay[$dk]['degraded'] > 0) {
                $bars[] = ['day' => $dk, 'state' => 'degraded'];
            } else {
                $bars[] = ['day' => $dk, 'state' => 'up'];
            }
        }

        $out[] = [
            'panel_id'   => $pid,
            'panel_name' => (string) $p['name_panel'],
            'type'       => (string) $p['type'],
            'status'     => (string) $latest['status'],
            'latency_ms' => (int) $latest['latency_ms'],
            'avg_ms'     => $total > 0 ? (int) round($latSum / $total) : 0,
            'uptime_pct' => $total > 0 ? round(($upCnt / $total) * 100, 2) : 100.0,
            'bars'       => $bars,
        ];
    }

    return $out;
}

/**
 * Auto Ticket Triage: check user's latest service + OutageRadar before escalating to human admin.
 */
function ops_triage_user(PDO $pdo, string $userId, string $lang = 'fa'): array
{
    $invStmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = ? ORDER BY time_sell DESC LIMIT 3");
    $invStmt->execute([$userId]);
    $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);

    $radar = ['status' => 'unknown', 'is_disrupted' => false, 'label' => ''];
    if (is_file(__DIR__ . '/../panels/OutageRadar.php')) {
        try {
            require_once __DIR__ . '/../panels/OutageRadar.php';
            $radar = radar_cross_reference($pdo, 'IR', $lang);
        } catch (Throwable $e) {
        }
    }

    $findings = [];
    if (empty($invoices)) {
        $findings[] = ['code' => 'no_service', 'severity' => 'info', 'msg' => 'No VPN subscription found for this user.'];
    } else {
        $latest = $invoices[0];
        $st = (string) ($latest['Status'] ?? '');
        if ($st === 'end_of_time') {
            $findings[] = ['code' => 'expired', 'severity' => 'warn', 'msg' => "Latest subscription ({$latest['username']}) has expired — user needs renewal."];
        } elseif ($st === 'end_of_volume') {
            $findings[] = ['code' => 'depleted', 'severity' => 'warn', 'msg' => "Latest subscription ({$latest['username']}) depleted traffic — user needs extra GB or renewal."];
        } else {
            $findings[] = ['code' => 'active', 'severity' => 'ok', 'msg' => "Latest subscription ({$latest['username']} on {$latest['Service_location']}) is {$st}."];
        }
    }

    if (!empty($radar['is_disrupted'])) {
        $findings[] = ['code' => 'country_outage', 'severity' => 'high', 'msg' => 'Country internet disruption currently detected by Outage Radar (' . ($radar['status'] ?? '') . ').'];
    }

    return [
        'user_id'  => $userId,
        'invoices' => $invoices,
        'radar'    => $radar,
        'findings' => $findings,
    ];
}

/**
 * 1-Click Compensation: add Bonus GB and/or Bonus Days to an active invoice & audit-log it.
 *
 * @param callable(array $invoice, float $gb, int $days): array{ok:bool,error?:string} $applyFn
 */
function ops_grant_compensation(PDO $pdo, string $invoiceId, float $bonusGb, int $bonusDays, callable $applyFn, string $actor = 'admin', string $reason = ''): array
{
    $bonusGb = max(0.0, min(500.0, round($bonusGb, 3)));
    $bonusDays = max(0, min(365, $bonusDays));
    if ($bonusGb <= 0 && $bonusDays <= 0) {
        return ['ok' => false, 'error' => 'zero_compensation'];
    }

    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1");
    $stmt->execute([$invoiceId]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) {
        return ['ok' => false, 'error' => 'invoice_not_found'];
    }

    $res = $applyFn($inv, $bonusGb, $bonusDays);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'panel_apply_failed')];
    }

    if (is_file(__DIR__ . '/../shop/features.php')) {
        require_once __DIR__ . '/../shop/features.php';
        if (function_exists('panel_audit_log')) {
            panel_audit_log($pdo, $actor, 'grant_compensation', 'invoice', $invoiceId, [
                'username'   => $inv['username'],
                'bonus_gb'   => $bonusGb,
                'bonus_days' => $bonusDays,
                'reason'     => $reason,
            ]);
        }
    }

    return ['ok' => true, 'invoice' => $inv, 'bonus_gb' => $bonusGb, 'bonus_days' => $bonusDays];
}

/**
 * Calendar-Day Monthly Traffic Reset (runs once per month on product.calendar_reset_day).
 *
 * @param callable(array $invoice): bool $resetFn
 */
function ops_run_calendar_resets(PDO $pdo, callable $resetFn, ?int $now = null): array
{
    $now = $now ?? time();
    $todayDom = (int) date('j', $now);
    $curYm = date('Y-m', $now);
    $stats = ['checked' => 0, 'reset' => 0, 'failed' => 0];

    $stmt = $pdo->prepare("
        SELECT i.id_invoice, i.id_user, i.username, i.Service_location, p.calendar_reset_day
        FROM invoice i
        INNER JOIN product p ON p.name_product = i.name_product AND (p.Location = i.Service_location OR p.Location = '/all')
        WHERE i.Status = 'active'
          AND p.calendar_reset_day = ?
          AND (i.last_calendar_reset_ym IS NULL OR i.last_calendar_reset_ym != ?)
        LIMIT 100
    ");
    $stmt->execute([$todayDom, $curYm]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stats['checked']++;
        if ($resetFn($row)) {
            $pdo->prepare("UPDATE invoice SET last_calendar_reset_ym = ? WHERE id_invoice = ?")
                ->execute([$curYm, (string) $row['id_invoice']]);
            $stats['reset']++;
        } else {
            $stats['failed']++;
        }
    }

    return $stats;
}
