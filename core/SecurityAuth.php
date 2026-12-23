<?php
declare(strict_types=1);

/**
 * Wave 4 — Admin Security Auth (IP/CIDR Allowlist, WebAuthn Passkey FIDO2 & Login Alerts)
 */

/**
 * Official Cloudflare IPv4/IPv6 ranges plus local loopback and optional configured proxy CIDRs.
 */
function security_trusted_proxy_cidrs(): array
{
    static $cidrs = null;
    if ($cidrs !== null) {
        return $cidrs;
    }
    $cidrs = [
        '127.0.0.1/32',
        '::1/128',
        // Cloudflare IPv4
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        // Cloudflare IPv6
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    if (function_exists('config_get')) {
        $extra = trim((string) config_get('setting', 'trusted_proxy_cidrs', ''));
        if ($extra !== '') {
            foreach (preg_split('/[\s,;]+/', $extra) ?: [] as $c) {
                $c = trim($c);
                if ($c !== '') {
                    $cidrs[] = $c;
                }
            }
        }
    }
    return $cidrs;
}

function security_is_trusted_proxy(string $remoteAddr): bool
{
    if (!filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
        return false;
    }
    foreach (security_trusted_proxy_cidrs() as $cidr) {
        if (security_ip_in_cidr($remoteAddr, $cidr)) {
            return true;
        }
    }
    return false;
}

function security_client_ip(): string
{
    $rem = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    $validRem = filter_var($rem, FILTER_VALIDATE_IP) ? $rem : '0.0.0.0';
    if ($validRem !== '0.0.0.0' && security_is_trusted_proxy($validRem)) {
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
    }
    return $validRem;
}

/**
 * Validate that a URL uses http/https and resolves only to public, non-reserved IPv4/IPv6 addresses (SSRF guard).
 */
function security_is_safe_public_url(string $url): bool
{
    $parts = @parse_url(trim($url));
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = trim((string) ($parts['host'] ?? ''), '[]');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = (string) $rec['ip'];
                }
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string) $rec['ipv6'];
                }
            }
        }
    }
    if (empty($ips)) {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
    }
    if (empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
    }
    return true;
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
        error_log('security_is_ip_allowed DB error (fail-closed): ' . $e->getMessage());
        return false;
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
