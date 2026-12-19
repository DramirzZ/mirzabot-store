<?php
declare(strict_types=1);

/**
 * Wave 4 — Admin Security Auth (IP/CIDR Allowlist, WebAuthn Passkey FIDO2 & Login Alerts)
 */

function security_client_ip(): string
{
    $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        return $cf;
    }
    $rem = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return filter_var($rem, FILTER_VALIDATE_IP) ? $rem : '0.0.0.0';
}

function security_ip_in_cidr(string $ip, string $cidr): bool
{
    $cidr = trim($cidr);
    if ($cidr === $ip) {
        return true;
    }
    if (!str_contains($cidr, '/')) {
        return false;
    }
    [$subnet, $bitsStr] = explode('/', $cidr, 2);
    $ipBin = @inet_pton($ip);
    $subBin = @inet_pton($subnet);
    if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
        return false;
    }
    $bits = (int) $bitsStr;
    $maxBits = strlen($ipBin) * 8;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
        return false;
    }
    if ($rem === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mask) === (ord($subBin[$bytes]) & $mask);
}

function security_is_ip_allowed(PDO $pdo, string $ip): bool
{
    if (!function_exists('config_get') || config_get('setting', 'ip_allowlist_enabled', '0') !== '1') {
        return true;
    }
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    try {
        $rows = $pdo->query("SELECT cidr FROM admin_ip_allowlist")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($rows)) {
            return true;
        }
        foreach ($rows as $cidr) {
            if (security_ip_in_cidr($ip, (string) $cidr)) {
                return true;
            }
        }
        return false;
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Send instant Telegram security alert to main admin on failed or new-device login.
 */
function security_alert_admin_login(string $botToken, string $adminChatId, string $event, string $username, string $ip, string $ua = ''): void
{
    if ($botToken === '' || $adminChatId === '') {
        return;
    }
    if (function_exists('config_get') && config_get('setting', 'login_alerts_enabled', '1') === '0') {
        return;
    }
    $icon = $event === 'failed' ? '🚨' : '🔐';
    $shortUa = mb_substr(preg_replace('/\s+/', ' ', $ua), 0, 90);
    $msg = "{$icon} <b>Panel Security Alert ({$event})</b>\n"
         . "👤 User: <code>{$username}</code>\n"
         . "🌐 IP: <code>{$ip}</code>\n"
         . "🖥 Agent: <code>{$shortUa}</code>\n"
         . "🕒 Time: " . date('Y-m-d H:i:s');
    $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_POSTFIELDS     => ['chat_id' => $adminChatId, 'text' => $msg, 'parse_mode' => 'HTML'],
    ]);
    curl_exec($ch);
    curl_close($ch);
}

/**
 * Generate a WebAuthn FIDO2 base64url challenge stored in session.
 */
function security_webauthn_challenge(): string
{
    $chal = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $_SESSION['webauthn_challenge'] = $chal;
    $_SESSION['webauthn_challenge_ts'] = time();
    return $chal;
}

/**
 * Verify a WebAuthn assertion signature (ES256/RS256) with native PHP OpenSSL.
 */
function security_webauthn_verify_assertion(string $publicKeyPem, string $authenticatorDataB64, string $clientDataJsonB64, string $signatureB64, string $expectedChallenge): bool
{
    $authData = base64_decode(strtr($authenticatorDataB64, '-_', '+/'), true);
    $clientDataRaw = base64_decode(strtr($clientDataJsonB64, '-_', '+/'), true);
    $sig = base64_decode(strtr($signatureB64, '-_', '+/'), true);
    if ($authData === false || $clientDataRaw === false || $sig === false) {
        return false;
    }
    $clientData = json_decode($clientDataRaw, true);
    if (!is_array($clientData) || ($clientData['type'] ?? '') !== 'webauthn.get') {
        return false;
    }
    if (!hash_equals($expectedChallenge, (string) ($clientData['challenge'] ?? ''))) {
        return false;
    }
    $signedData = $authData . hash('sha256', $clientDataRaw, true);
    $ok = @openssl_verify($signedData, $sig, $publicKeyPem, OPENSSL_ALGO_SHA256);
    return $ok === 1;
}
