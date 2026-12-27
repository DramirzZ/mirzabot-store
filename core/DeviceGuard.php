<?php
declare(strict_types=1);

/**
 * Wave 4 — Multi-Node Concurrent IP / HWID Device Limiter
 * Correlates distinct client fingerprints across sub_fetch_telemetry & panels
 * with configurable policy: warn_admin | warn_user | suspend.
 */

function device_guard_scan(PDO $pdo, callable $notifyAdminFn, callable $notifyUserFn, ?callable $suspendFn = null): array
{
    $stats = ['checked' => 0, 'violations' => 0, 'suspended' => 0];
    if (function_exists('config_get') && config_get('setting', 'device_guard_enabled', '0') !== '1') {
        return $stats;
    }

    $maxDevices = max(1, min(20, (int) (function_exists('config_get') ? config_get('setting', 'device_guard_max_devices', 3) : 3)));
    $policy = (string) (function_exists('config_get') ? config_get('setting', 'device_guard_policy', 'warn_admin') : 'warn_admin');
    if (!in_array($policy, ['warn_admin', 'warn_user', 'suspend'], true)) {
        $policy = 'warn_admin';
    }

    $since = date('Y-m-d H:i:s', time() - 86400);
    $now = time();

    try {
        $stmt = $pdo->prepare("
            SELECT t.id_invoice, t.username, COUNT(DISTINCT CONCAT(COALESCE(t.client_app,''), '|', COALESCE(t.client_os,''), '|', COALESCE(t.client_version,''))) AS dev_cnt
            FROM sub_fetch_telemetry t
            WHERE t.last_fetch_at >= ?
            GROUP BY t.id_invoice, t.username
            HAVING dev_cnt > ?
            LIMIT 50
        ");
        $stmt->execute([$since, $maxDevices]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $stats;
    }

    foreach ($rows as $r) {
        $stats['checked']++;
        $invId = (string) $r['id_invoice'];
        $uname = (string) $r['username'];
        $cnt = (int) $r['dev_cnt'];

        // Controlled exemption for active Family Pool root subscriptions (up to pool max_members + 2 devices)
        try {
            $fpStmt = $pdo->prepare("SELECT max_members FROM family_pools WHERE root_invoice_id = ? AND status = 'active' LIMIT 1");
            $fpStmt->execute([$invId]);
            $fpMax = $fpStmt->fetchColumn();
            if ($fpMax !== false && $cnt <= ((int) $fpMax + 2)) {
                continue;
            }
        } catch (Throwable $e) {
        }

        // Cooldown: at most 1 alert/action per 12 hours per invoice
        $cool = $pdo->prepare("SELECT 1 FROM device_guard_events WHERE id_invoice = ? AND created_at > ? LIMIT 1");
        $cool->execute([$invId, $now - 43200]);
        if ($cool->fetchColumn() !== false) {
            continue;
        }

        $invStmt = $pdo->prepare("SELECT id_user, Service_location FROM invoice WHERE id_invoice = ? LIMIT 1");
        $invStmt->execute([$invId]);
        $inv = $invStmt->fetch(PDO::FETCH_ASSOC) ?: ['id_user' => '0', 'Service_location' => ''];
        $uid = (string) $inv['id_user'];

        $actionTaken = $policy;
        if ($policy === 'suspend' && $suspendFn !== null && $inv['Service_location'] !== '') {
            if ($suspendFn($uname, (string) $inv['Service_location'])) {
                $stats['suspended']++;
            } else {
                $actionTaken = 'warn_admin';
            }
        }

        $pdo->prepare("
            INSERT INTO device_guard_events (id_invoice, user_id, username, observed_count, max_allowed, action_taken, detail, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$invId, $uid, $uname, $cnt, $maxDevices, $actionTaken, 'Distinct client/OS fingerprints in 24h', $now]);

        $stats['violations']++;
        $notifyAdminFn("⚠️ <b>Device Guard Alert</b>\n👤 Service: <code>{$uname}</code>\n📱 Observed: <b>{$cnt}</b> / Max: <b>{$maxDevices}</b>\n🛡 Action: <code>{$actionTaken}</code>");
        if (($policy === 'warn_user' || $policy === 'suspend') && $uid !== '0') {
            $notifyUserFn($uid, "⚠️ تعداد دستگاه‌های متصل به سرویس <code>{$uname}</code> بیش از حد مجاز ({$maxDevices} دستگاه) تشخیص داده شد. لطفاً از اشتراک‌گذاری لینک خودداری کنید.");
        }
    }

    return $stats;
}
