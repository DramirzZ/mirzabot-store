<?php

function token_guard(array $panel, bool $forceRefresh = false)
{
    static $tokenCache = [];
    $cacheKey = (string) ($panel['name_panel'] ?? ($panel['url_panel'] ?? ''));
    if (!$forceRefresh && !empty($tokenCache[$cacheKey])) {
        return ['status' => 200] + $tokenCache[$cacheKey];
    }

    $username = trim((string) ($panel['username_panel'] ?? ''));
    $rawPass = (string) ($panel['password_panel'] ?? '');
    $password = trim(function_exists('panel_decrypt_secret') ? panel_decrypt_secret($rawPass) : $rawPass);

    if (str_starts_with($password, 'enc:')) {
        return [
            'status' => 400,
            'error' => 'رمز این پنل از بکاپ قبلی به صورت رمزنگاری‌شده (enc:) منتقل شده است. روی ✏️ کلیک کرده و نام کاربری و رمز واقعی پنل گارد را وارد کنید.',
        ];
    }

    // Support direct API Key (X-API-Key) or raw JWT Bearer token when username is empty/null
    if ($username === '' || strtolower($username) === 'null') {
        if ($password === '') {
            return ['status' => 400, 'error' => 'Guard username/password or API key is not configured'];
        }
        $mode = substr_count($password, '.') === 2 ? 'bearer' : 'apikey';
        $entry = ['token' => $password, 'mode' => $mode];
        $tokenCache[$cacheKey] = $entry;
        return ['status' => 200] + $entry;
    }

    $cacheFile = sys_get_temp_dir() . '/mirza_guard_tok_' . hash('sha256', $cacheKey) . '.json';
    if (!$forceRefresh && is_file($cacheFile)) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['token']) && (int) ($cached['exp'] ?? 0) > time() + 60) {
            $entry = ['token' => (string) $cached['token'], 'mode' => 'bearer'];
            $tokenCache[$cacheKey] = $entry;
            return ['status' => 200] + $entry;
        }
    }

    $req = new CurlRequest(rtrim($panel['url_panel'], '/') . '/api/admins/token');
    if (!empty($panel['proxy_url'])) {
        $req->setProxy((string) $panel['proxy_url']);
    }
    $req->setHeaders([
        'Accept: application/json',
        'Content-Type: application/json',
    ]);
    $response = $req->post(json_encode([
        'username' => $username,
        'password' => $password,
    ]));

    if (!empty($response['error'])) {
        return ['status' => 0, 'error' => $response['error']];
    }

    $decoded = json_decode($response['body'] ?? '', true);
    if (($response['status'] ?? 0) >= 400 || empty($decoded['token'])) {
        return [
            'status' => $response['status'] ?? 500,
            'error' => $decoded['detail'] ?? $decoded['message'] ?? ('Guard auth failed (HTTP ' . ($response['status'] ?? '?') . ')'),
        ];
    }

    $entry = ['token' => (string) $decoded['token'], 'mode' => 'bearer'];
    $tokenCache[$cacheKey] = $entry;
    $ttl = isset($decoded['expires_in']) && is_numeric($decoded['expires_in']) ? max(120, (int) $decoded['expires_in']) : 3000;
    @file_put_contents($cacheFile, json_encode(['token' => $decoded['token'], 'exp' => time() + $ttl]), LOCK_EX);
    @chmod($cacheFile, 0600);
    return ['status' => 200] + $entry;
}

function request_guard(string $location, string $method, string $path, $body = null, bool $retry = true)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!$panel) {
        return ['status' => 404, 'error' => 'Guard panel not found: ' . $location, 'body' => ''];
    }

    $auth = token_guard($panel, !$retry);
    if (!empty($auth['error'])) {
        return ['status' => $auth['status'] ?? 401, 'error' => $auth['error'], 'body' => ''];
    }

    $req = new CurlRequest(rtrim($panel['url_panel'], '/') . $path);
    if (!empty($panel['proxy_url'])) {
        $req->setProxy((string) $panel['proxy_url']);
    }
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
    ];
    if (($auth['mode'] ?? 'bearer') === 'apikey') {
        $headers[] = 'X-API-Key: ' . $auth['token'];
        $req->setHeaders($headers);
    } else {
        $req->setHeaders($headers);
        $req->setBearerToken($auth['token']);
    }

    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE);
    $upper = strtoupper($method);
    if ($upper === 'GET') {
        $response = $req->get();
    } elseif ($upper === 'POST') {
        $response = $req->post($payload);
    } elseif ($upper === 'PUT') {
        $response = $req->put($payload);
    } else {
        $response = $req->delete($payload);
    }

    if ($retry && ($response['status'] ?? 0) === 401) {
        return request_guard($location, $method, $path, $body, false);
    }

    return $response;
}

function get_services_guard(string $location): array
{
    $response = request_guard($location, 'GET', '/api/services');
    if (!empty($response['error']) || ($response['status'] ?? 500) >= 400) {
        return [];
    }
    $decoded = json_decode($response['body'] ?? '', true);
    $items = $decoded['items'] ?? (is_array($decoded) ? $decoded : []);
    $ids = [];
    foreach ($items as $item) {
        if (is_array($item) && isset($item['id'])) {
            $ids[] = (int) $item['id'];
        }
    }
    return $ids;
}

function getuser_guard(string $username_account, string $location): array
{
    $response = request_guard($location, 'GET', '/api/subscriptions?limit=10&usernames=' . urlencode($username_account));
    $response['user'] = null;
    $decoded = json_decode($response['body'] ?? '', true);
    $items = $decoded['items'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
    foreach ($items as $item) {
        if (is_array($item) && isset($item['username']) && strcasecmp($item['username'], $username_account) === 0) {
            $response['user'] = $item;
            break;
        }
    }
    if ($response['user'] === null && empty($response['error']) && ($response['status'] ?? 200) < 400) {
        $response['status'] = 404;
        $response['body'] = json_encode(['detail' => 'Subscription not found']);
    }
    return $response;
}

function links_guard(string $location, string $username_account, string $sub_url = ''): array
{
    $response = request_guard($location, 'GET', '/api/subscriptions/' . rawurlencode($username_account) . '/links');
    if (empty($response['error']) && ($response['status'] ?? 500) < 400) {
        $decoded = json_decode($response['body'] ?? '', true);
        if (!empty($decoded['links']) && is_array($decoded['links'])) {
            $out = [];
            foreach ($decoded['links'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                } elseif (is_array($item) && !empty($item['link'])) {
                    $out[] = trim((string) $item['link']);
                }
            }
            if (!empty($out)) {
                return $out;
            }
        }
    }

    if ($sub_url !== '') {
        $links = (string) outputlink($sub_url);
        if (isBase64($links)) {
            $links = base64_decode($links);
        }
        return array_values(array_filter(array_map('trim', explode("\n", $links))));
    }

    return [];
}

function used_traffic_guard(array $sub): int
{
    $totalUsage = (int) ($sub['total_usage'] ?? 0);
    $resetUsage = (int) ($sub['reset_usage'] ?? 0);
    return max(0, $totalUsage - $resetUsage);
}

function status_guard(array $sub): string
{
    if (isset($sub['enabled']) && !$sub['enabled']) {
        return 'disabled';
    }
    if (isset($sub['activated']) && !$sub['activated'] && !empty($sub['on_hold_since'])) {
        return 'on_hold';
    }
    if (!empty($sub['expired_at'])) {
        $expTs = strtotime((string) $sub['expired_at']);
        if ($expTs !== false && $expTs > 0 && $expTs < time()) {
            return 'expired';
        }
    } elseif (!empty($sub['limit_expire']) && (int) $sub['limit_expire'] > 0 && (int) $sub['limit_expire'] < time()) {
        return 'expired';
    }
    if (!empty($sub['limited_at'])) {
        return 'limited';
    }
    $limitUsage = (int) ($sub['limit_usage'] ?? 0);
    $usedUsage = used_traffic_guard($sub);
    if ($limitUsage > 0 && $usedUsage >= $limitUsage) {
        return 'limited';
    }
    return 'active';
}

function adduser_guard(string $location, $data_limit, string $username_ac, $timestamp, string $name_product, string $note = '', string $product_code = '')
{
    $product = false;
    if ($product_code !== '') {
        $stmtCode = $GLOBALS['pdo']->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') ORDER BY Location = '/all' LIMIT 1");
        $stmtCode->execute([$product_code, $location]);
        $product = $stmtCode->fetch(PDO::FETCH_ASSOC);
    }
    if (!$product) {
        $stmt = $GLOBALS['pdo']->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') ORDER BY Location = '/all' LIMIT 1");
        $stmt->execute([$name_product, $location]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");

    $serviceIds = [];
    $rawServices = json_decode($product['inbounds'] ?? $panel['proxies'] ?? '', true);
    if (is_array($rawServices)) {
        if (isset($rawServices['services']) && is_array($rawServices['services'])) {
            $serviceIds = array_values(array_map('intval', $rawServices['services']));
        } else {
            foreach ($rawServices as $v) {
                if (is_numeric($v)) {
                    $serviceIds[] = (int) $v;
                }
            }
        }
    }
    if (empty($serviceIds)) {
        $serviceIds = get_services_guard($location);
    }

    $on_hold = $name_product === "usertest"
        ? (($panel['on_hold_test'] ?? '0') != "0")
        : (($panel['conecton'] ?? 'offconecton') != "offconecton");

    $limitExpire = (int) $timestamp;
    if ($on_hold && $limitExpire > 0) {
        $limitExpire = -max(60, $limitExpire - time());
    }

    $payload = [
        'username' => $username_ac,
        'limit_usage' => (int) $data_limit,
        'limit_expire' => $limitExpire,
        'note' => $note,
    ];
    if (!empty($serviceIds)) {
        $payload['services'] = $serviceIds;
    }

    return request_guard($location, 'POST', '/api/subscriptions', [$payload]);
}

function Modifyuser_guard(string $location, string $username_account, array $data)
{
    $payload = array_merge(['usernames' => [$username_account]], $data);
    return request_guard($location, 'PUT', '/api/subscriptions', $payload);
}

function removeuser_guard(string $location, string $username_account)
{
    return request_guard($location, 'DELETE', '/api/subscriptions', ['usernames' => [$username_account]]);
}

function ResetUserDataUsage_guard(string $username_account, string $location)
{
    return request_guard($location, 'POST', '/api/subscriptions/reset', ['usernames' => [$username_account]]);
}

function revoke_sub_guard(string $username_account, string $location)
{
    return request_guard($location, 'POST', '/api/subscriptions/revoke', ['usernames' => [$username_account]]);
}

function enableuser_guard(string $location, string $username_account)
{
    return request_guard($location, 'POST', '/api/subscriptions/enable', ['usernames' => [$username_account]]);
}

function disableduser_guard(string $location, string $username_account)
{
    return request_guard($location, 'POST', '/api/subscriptions/disable', ['usernames' => [$username_account]]);
}
