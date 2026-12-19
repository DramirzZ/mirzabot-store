<?php
declare(strict_types=1);

/**
 * Wave 4 — Expiring Scoped API Keys, Key Rotation & SSRF-Guarded Shared Blacklist Sync
 */

function api_token_is_valid(array $keyRow, ?int $now = null): bool
{
    $now = $now ?? time();
    if (empty($keyRow['is_active'])) {
        return false;
    }
    $exp = (int) ($keyRow['expires_at'] ?? 0);
    return $exp === 0 || $exp > $now;
}

function api_token_has_scope(array $keyRow, string $requiredScope): bool
{
    $raw = trim((string) ($keyRow['scopes'] ?? ''));
    if ($raw === '' || $raw === '*') {
        return true;
    }
    $list = array_map('trim', explode(',', $raw));
    return in_array($requiredScope, $list, true) || in_array('*', $list, true);
}

function api_token_rotate(PDO $pdo, int $keyId, int $ttlDays = 90): array
{
    $stmt = $pdo->prepare("SELECT * FROM shop_api_keys WHERE id = ? LIMIT 1");
    $stmt->execute([$keyId]);
    $old = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$old) {
        return ['ok' => false, 'error' => 'key_not_found'];
    }
    $newRaw = 'sk_live_' . bin2hex(random_bytes(20));
    $newHash = hash('sha256', $newRaw);
    $newPrefix = substr($newRaw, 0, 14);
    $exp = $ttlDays > 0 ? (time() + ($ttlDays * 86400)) : 0;

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE shop_api_keys SET is_active = 0 WHERE id = ?")->execute([$keyId]);
        $pdo->prepare("
            INSERT INTO shop_api_keys (user_id, label, api_key_hash, key_prefix, is_active, scopes, expires_at, rotated_from_id)
            VALUES (?, ?, ?, ?, 1, ?, ?, ?)
        ")->execute([
            (string) $old['user_id'],
            (string) ($old['label'] ?? 'Rotated Key'),
            $newHash,
            $newPrefix,
            (string) ($old['scopes'] ?? 'catalog:read,orders:write,balance:read'),
            $exp,
            $keyId,
        ]);
        $pdo->commit();
        return ['ok' => true, 'raw_key' => $newRaw, 'expires_at' => $exp];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function blacklist_is_blocked(PDO $pdo, string $identifier, string $type = 'telegram_id'): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM shared_blacklist WHERE identifier = ? AND id_type = ? LIMIT 1");
    $stmt->execute([trim($identifier), $type]);
    return $stmt->fetchColumn() !== false;
}

/**
 * SSRF-guarded remote blacklist feed sync (JSON array or newline-delimited IDs).
 */
function blacklist_sync_feed(PDO $pdo, string $feedUrl, string $source = 'remote_feed'): array
{
    $feedUrl = trim($feedUrl);
    $p = parse_url($feedUrl);
    if (!$p || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['https', 'http'], true) || empty($p['host'])) {
        return ['ok' => false, 'error' => 'invalid_url'];
    }
    $host = (string) $p['host'];
    $ip = gethostbyname($host);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return ['ok' => false, 'error' => 'ssrf_blocked'];
    }

    $ch = curl_init($feedUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'StoreBlacklistSync/1.0',
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code >= 400 || strlen((string) $raw) > 524288) {
        return ['ok' => false, 'error' => 'fetch_failed_' . $code];
    }

    $items = [];
    $dec = json_decode((string) $raw, true);
    if (is_array($dec)) {
        foreach ($dec as $entry) {
            if (is_scalar($entry)) {
                $items[] = trim((string) $entry);
            } elseif (is_array($entry) && !empty($entry['id'])) {
                $items[] = trim((string) $entry['id']);
            }
        }
    } else {
        foreach (preg_split('/\r?\n/', (string) $raw) as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $items[] = $line;
            }
        }
    }

    $added = 0;
    $ins = $pdo->prepare("INSERT IGNORE INTO shared_blacklist (identifier, id_type, source, reason) VALUES (?, ?, ?, 'feed_sync')");
    foreach (array_slice(array_unique($items), 0, 5000) as $id) {
        $type = filter_var($id, FILTER_VALIDATE_IP) ? 'ip' : (ctype_digit($id) ? 'telegram_id' : 'username');
        $ins->execute([$id, $type, $source]);
        if ($ins->rowCount() > 0) {
            $added++;
        }
    }
    return ['ok' => true, 'total_parsed' => count($items), 'added' => $added];
}
