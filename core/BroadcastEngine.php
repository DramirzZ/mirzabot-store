<?php
declare(strict_types=1);

/**
 * Wave 3 — Segmented Broadcast Queue Engine
 * Supports audience filtering (status, lang, campaign, panel), scheduling,
 * instant cancellation, retry-failed queue, and rate-limit safe batching.
 */

function bcast_resolve_targets(PDO $pdo, array $segment): array
{
    $where = ["u.User_Status != 'block'"];
    $params = [];

    if (!empty($segment['lang']) && is_string($segment['lang'])) {
        $where[] = "u.lang = ?";
        $params[] = trim($segment['lang']);
    }
    if (!empty($segment['campaign_slug']) && is_string($segment['campaign_slug'])) {
        $where[] = "u.campaign_slug = ?";
        $params[] = trim($segment['campaign_slug']);
    }
    if (!empty($segment['has_active_sub'])) {
        $where[] = "EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Status = 'active')";
    } elseif (!empty($segment['expired_only'])) {
        $where[] = "EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Status IN ('end_of_time','end_of_volume'))";
    }
    if (!empty($segment['panel']) && is_string($segment['panel'])) {
        $where[] = "EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Service_location = ?)";
        $params[] = trim($segment['panel']);
    }

    $sql = "SELECT DISTINCT u.id FROM user u WHERE " . implode(' AND ', $where) . " ORDER BY u.id ASC LIMIT 10000";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function bcast_create_job(PDO $pdo, string $title, string $html, array $segment, int $scheduledAt = 0, string $actor = 'admin'): array
{
    $title = trim($title);
    $html = trim($html);
    if ($title === '' || $html === '') {
        return ['ok' => false, 'error' => 'empty_title_or_message'];
    }

    $targets = bcast_resolve_targets($pdo, $segment);
    $total = count($targets);
    if ($total === 0) {
        return ['ok' => false, 'error' => 'no_matching_users'];
    }

    $sched = $scheduledAt > 0 ? $scheduledAt : time();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO broadcast_jobs (title, message_html, segment_json, status, scheduled_at, total_targets, created_by)
            VALUES (?, ?, ?, 'scheduled', ?, ?, ?)
        ")->execute([$title, $html, json_encode($segment, JSON_UNESCAPED_UNICODE), $sched, $total, $actor]);
        $jobId = (int) $pdo->lastInsertId();

        $ins = $pdo->prepare("INSERT IGNORE INTO broadcast_deliveries (job_id, user_id, status, updated_at) VALUES (?, ?, 'pending', ?)");
        $now = time();
        foreach ($targets as $uid) {
            $ins->execute([$jobId, $uid, $now]);
        }
        $pdo->commit();
        return ['ok' => true, 'job_id' => $jobId, 'total_targets' => $total];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function bcast_cancel_job(PDO $pdo, int $jobId): bool
{
    $stmt = $pdo->prepare("UPDATE broadcast_jobs SET status = 'cancelled' WHERE id = ? AND status IN ('scheduled','running') LIMIT 1");
    $stmt->execute([$jobId]);
    return $stmt->rowCount() > 0;
}

function bcast_retry_failed(PDO $pdo, int $jobId): int
{
    $upd = $pdo->prepare("UPDATE broadcast_deliveries SET status = 'pending', error_msg = NULL WHERE job_id = ? AND status = 'failed'");
    $upd->execute([$jobId]);
    $count = $upd->rowCount();
    if ($count > 0) {
        $pdo->prepare("UPDATE broadcast_jobs SET status = 'running', failed_count = 0 WHERE id = ?")->execute([$jobId]);
    }
    return $count;
}

/**
 * Process one rate-limited batch of pending deliveries for due jobs.
 *
 * @param callable(string $userId, string $html): array{ok:bool,error?:string,retry_after?:int} $sendFn
 */
function bcast_process_batch(PDO $pdo, callable $sendFn, int $batchSize = 40): array
{
    $now = time();
    $jobStmt = $pdo->prepare("
        SELECT * FROM broadcast_jobs
        WHERE status IN ('scheduled', 'running') AND scheduled_at <= ?
        ORDER BY id ASC LIMIT 1
    ");
    $jobStmt->execute([$now]);
    $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) {
        return ['processed' => 0, 'sent' => 0, 'failed' => 0];
    }

    $jobId = (int) $job['id'];
    if ($job['status'] === 'scheduled') {
        $pdo->prepare("UPDATE broadcast_jobs SET status = 'running' WHERE id = ?")->execute([$jobId]);
    }

    $delStmt = $pdo->prepare("SELECT id, user_id FROM broadcast_deliveries WHERE job_id = ? AND status = 'pending' ORDER BY id ASC LIMIT ?");
    $delStmt->bindValue(1, $jobId, PDO::PARAM_INT);
    $delStmt->bindValue(2, max(1, min(100, $batchSize)), PDO::PARAM_INT);
    $delStmt->execute();
    $rows = $delStmt->fetchAll(PDO::FETCH_ASSOC);

    $sent = 0;
    $failed = 0;
    foreach ($rows as $r) {
        $res = $sendFn((string) $r['user_id'], (string) $job['message_html']);
        if (!empty($res['ok'])) {
            $pdo->prepare("UPDATE broadcast_deliveries SET status = 'sent', attempts = attempts + 1, updated_at = ? WHERE id = ?")
                ->execute([time(), (int) $r['id']]);
            $sent++;
        } else {
            $err = mb_substr((string) ($res['error'] ?? 'send_failed'), 0, 190);
            $pdo->prepare("UPDATE broadcast_deliveries SET status = 'failed', error_msg = ?, attempts = attempts + 1, updated_at = ? WHERE id = ?")
                ->execute([$err, time(), (int) $r['id']]);
            $failed++;
            if (!empty($res['retry_after'])) {
                break; // Respect Telegram 429 Retry-After cleanly
            }
        }
    }

    $cntStmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS s_cnt,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS f_cnt,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS p_cnt
        FROM broadcast_deliveries WHERE job_id = ?
    ");
    $cntStmt->execute([$jobId]);
    $counts = $cntStmt->fetch(PDO::FETCH_ASSOC) ?: ['s_cnt' => 0, 'f_cnt' => 0, 'p_cnt' => 0];
    $newStatus = ((int) $counts['p_cnt'] === 0) ? 'completed' : 'running';

    $pdo->prepare("UPDATE broadcast_jobs SET sent_count = ?, failed_count = ?, status = ? WHERE id = ?")
        ->execute([(int) $counts['s_cnt'], (int) $counts['f_cnt'], $newStatus, $jobId]);

    return ['job_id' => $jobId, 'processed' => count($rows), 'sent' => $sent, 'failed' => $failed, 'status' => $newStatus];
}
