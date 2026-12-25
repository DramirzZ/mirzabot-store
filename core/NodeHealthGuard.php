<?php
declare(strict_types=1);

/**
 * Wave 6 — Live Node Health Badges & Auto-Pause Down Panel Guard
 * Tracks consecutive watchdog failures per panel; auto-pauses sales at >=3 failures
 * and auto-resumes when panel recovers.
 */

function node_health_auto_pause_enabled(): bool
{
    if (function_exists('config_get')) {
        return (string) config_get('setting', 'auto_pause_down_panel', '0') === '1';
    }
    return false;
}

function node_health_fail_threshold(int $fallback = 3): int
{
    if (function_exists('config_get')) {
        $v = (int) config_get('setting', 'auto_pause_fail_threshold', (string) $fallback);
        if ($v >= 1 && $v <= 20) {
            return $v;
        }
    }
    return max(1, $fallback);
}

/**
 * Update node_pause_state from latest watchdog probe results.
 *
 * @param array<int, array{panel_id:int,panel_name:string,status:string,latency_ms:int}> $probeResults
 */
function node_health_sync_from_probes(PDO $pdo, array $probeResults, int $failThreshold = 3, ?int $now = null): array
{
    $now = $now ?? time();
    $autoPause = node_health_auto_pause_enabled();
    $failThreshold = node_health_fail_threshold($failThreshold);
    $summary = ['updated' => 0, 'paused' => 0, 'resumed' => 0];

    foreach ($probeResults as $r) {
        $pid = (int) ($r['panel_id'] ?? 0);
        if ($pid <= 0) {
            continue;
        }
        $pname = (string) ($r['panel_name'] ?? '');
        $status = (string) ($r['status'] ?? 'unknown');
        $lat = (int) ($r['latency_ms'] ?? 0);

        $stmt = $pdo->prepare("SELECT * FROM node_pause_state WHERE panel_id = ? LIMIT 1");
        $stmt->execute([$pid]);
        $cur = $stmt->fetch(PDO::FETCH_ASSOC);

        $failures = $cur ? (int) $cur['consecutive_failures'] : 0;
        $isPaused = $cur ? (int) $cur['is_paused'] : 0;
        $manual = $cur ? (int) $cur['manual_override'] : 0;
        $pausedAt = $cur ? (int) $cur['paused_at'] : 0;
        $resumedAt = $cur ? (int) $cur['resumed_at'] : 0;

        if ($status === 'down') {
            $failures++;
            if ($autoPause && !$manual && $failures >= $failThreshold && $isPaused === 0) {
                $isPaused = 1;
                $pausedAt = $now;
                $summary['paused']++;
                try {
                    $pdo->prepare("UPDATE marzban_panel SET status = 'inactive' WHERE id = ? AND status = 'active'")->execute([$pid]);
                } catch (Throwable $e) {
                }
                if (function_exists('telegram') && function_exists('config_get')) {
                    $chan = (string) config_get('setting', 'Channel_Report', '');
                    $errTopic = config_get('topic', 'errorreport');
                    $alertMsg = "🚨 <b>غیرفعال‌سازی خودکار پنل قطع‌شده</b>\n\n🖥 پنل: <b>" . htmlspecialchars($pname, ENT_QUOTES, 'UTF-8') . "</b>\n❌ تعداد خطاهای متوالی: <b>{$failures}</b>\n⏸ وضعیت پنل به‌صورت خودکار غیرفعال شد و پس از اتصال مجدد دوباره فعال می‌شود.";
                    if ($chan !== '') {
                        telegram('sendmessage', ['chat_id' => $chan, 'message_thread_id' => $errTopic ?: null, 'text' => $alertMsg, 'parse_mode' => 'HTML']);
                    }
                }
            }
        } elseif ($status === 'up' || $status === 'degraded') {
            $failures = 0;
            if (!$manual && $isPaused === 1) {
                $isPaused = 0;
                $resumedAt = $now;
                $summary['resumed']++;
                try {
                    $pdo->prepare("UPDATE marzban_panel SET status = 'active' WHERE id = ? AND status = 'inactive'")->execute([$pid]);
                } catch (Throwable $e) {
                }
                if (function_exists('telegram') && function_exists('config_get')) {
                    $chan = (string) config_get('setting', 'Channel_Report', '');
                    $errTopic = config_get('topic', 'errorreport');
                    $okMsg = "✅ <b>بازگشت خودکار پنل</b>\n\n🖥 پنل <b>" . htmlspecialchars($pname, ENT_QUOTES, 'UTF-8') . "</b> دوباره آنلاین شد و وضعیت آن به <b>فعال</b> بازگشت.";
                    if ($chan !== '') {
                        telegram('sendmessage', ['chat_id' => $chan, 'message_thread_id' => $errTopic ?: null, 'text' => $okMsg, 'parse_mode' => 'HTML']);
                    }
                }
            }
        }

        $pdo->prepare("
            INSERT INTO node_pause_state (panel_id, panel_name, consecutive_failures, is_paused, manual_override, last_status, last_latency_ms, paused_at, resumed_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                panel_name = VALUES(panel_name),
                consecutive_failures = VALUES(consecutive_failures),
                is_paused = VALUES(is_paused),
                last_status = VALUES(last_status),
                last_latency_ms = VALUES(last_latency_ms),
                paused_at = VALUES(paused_at),
                resumed_at = VALUES(resumed_at),
                updated_at = VALUES(updated_at)
        ")->execute([$pid, $pname, $failures, $isPaused, $manual, $status, $lat, $pausedAt, $resumedAt, $now]);

        $summary['updated']++;
    }

    return $summary;
}

/**
 * Lightweight badge & pause map keyed by panel_id and panel_name.
 */
function node_health_badge_map(PDO $pdo): array
{
    $byId = [];
    $byName = [];
    try {
        $rows = $pdo->query("SELECT * FROM node_pause_state")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $st = (string) ($r['last_status'] ?? 'unknown');
            $badge = match ($st) {
                'up'       => '🟢',
                'degraded' => '🟡',
                'down'     => '🔴',
                default    => '⚪',
            };
            $item = [
                'panel_id'   => (int) $r['panel_id'],
                'panel_name' => (string) $r['panel_name'],
                'status'     => $st,
                'badge'      => $badge,
                'is_paused'  => (int) $r['is_paused'] === 1,
                'manual'     => (int) $r['manual_override'] === 1,
                'failures'   => (int) $r['consecutive_failures'],
                'latency_ms' => (int) $r['last_latency_ms'],
                'updated_at' => (int) $r['updated_at'],
            ];
            $byId[(int) $r['panel_id']] = $item;
            if ($item['panel_name'] !== '') {
                $byName[$item['panel_name']] = $item;
            }
        }
    } catch (Throwable $e) {
    }

    return ['by_id' => $byId, 'by_name' => $byName];
}

function node_health_manual_toggle(PDO $pdo, int $panelId, string $panelName, bool $pause): void
{
    $now = time();
    $pdo->prepare("
        INSERT INTO node_pause_state (panel_id, panel_name, consecutive_failures, is_paused, manual_override, last_status, paused_at, resumed_at, updated_at)
        VALUES (?, ?, 0, ?, ?, 'unknown', ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            panel_name = VALUES(panel_name),
            is_paused = VALUES(is_paused),
            manual_override = VALUES(manual_override),
            paused_at = IF(VALUES(is_paused)=1, ?, paused_at),
            resumed_at = IF(VALUES(is_paused)=0, ?, resumed_at),
            updated_at = VALUES(updated_at)
    ")->execute([
        $panelId,
        $panelName,
        $pause ? 1 : 0,
        $pause ? 1 : 0,
        $pause ? $now : 0,
        $pause ? 0 : $now,
        $now,
        $now,
        $now,
    ]);
}
