<?php
declare(strict_types=1);

/**
 * Wave 5 — Webhook Dead-Letter Queue (DLQ) Inspector & SSRF-Guarded Replay
 */

function dlq_record(PDO $pdo, string $targetUrl, string $eventType, array $payload, int $httpCode, string $error): int
{
    $pdo->prepare("
        INSERT INTO webhook_dlq (target_url, event_type, payload_json, last_http_code, last_error, attempts, status, updated_at)
        VALUES (?, ?, ?, ?, ?, 1, 'failed', ?)
    ")->execute([
        mb_substr($targetUrl, 0, 250),
        mb_substr($eventType, 0, 60),
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $httpCode,
        mb_substr($error, 0, 240),
        time(),
    ]);
    return (int) $pdo->lastInsertId();
}

function dlq_replay(PDO $pdo, int $dlqId): array
{
    $stmt = $pdo->prepare("SELECT * FROM webhook_dlq WHERE id = ? LIMIT 1");
    $stmt->execute([$dlqId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $url = trim((string) $row['target_url']);
    $p = parse_url($url);
    if (!$p || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['https', 'http'], true) || empty($p['host'])) {
        return ['ok' => false, 'error' => 'invalid_url'];
    }
    $ip = gethostbyname((string) $p['host']);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return ['ok' => false, 'error' => 'ssrf_blocked'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Webhook-Replay: 1'],
        CURLOPT_POSTFIELDS     => (string) $row['payload_json'],
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $ok = ($code >= 200 && $code < 300);
    $pdo->prepare("UPDATE webhook_dlq SET attempts = attempts + 1, last_http_code = ?, last_error = ?, status = ?, updated_at = ? WHERE id = ?")
        ->execute([$code, $ok ? null : mb_substr($err ?: (string) $res, 0, 240), $ok ? 'replayed' : 'failed', time(), $dlqId]);

    return ['ok' => $ok, 'http_code' => $code, 'error' => $ok ? null : ($err ?: 'http_' . $code)];
}
