<?php

function _mikrotik_curl_exec(string $url, array $panelOrCreds, string $method = 'GET', ?array $data = null): array
{
    $timeoutMs = (int) (($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    $allowInsecure = in_array(strtolower(trim((string) (getenv('MIRZA_ALLOW_INSECURE_SSL') ?: '0'))), ['1', 'true', 'on', 'yes'], true);
    $curl = curl_init();
    $opts = array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $panelOrCreds['username'] . ':' . $panelOrCreds['password'],
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_SSL_VERIFYPEER => !$allowInsecure,
        CURLOPT_SSL_VERIFYHOST => $allowInsecure ? 0 : 2,
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
    );
    if ($data !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($data);
    }
    curl_setopt_array($curl, $opts);
    $response = curl_exec($curl);
    if ($response === false) {
        $err = curl_error($curl) ?: 'cURL error';
        return array('error' => $err);
    }
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $decoded = json_decode($response, true);
    if ($httpCode >= 400) {
        $msg = is_array($decoded) ? ($decoded['detail'] ?? $decoded['message'] ?? ('HTTP ' . $httpCode)) : ('HTTP ' . $httpCode);
        return array('error' => $msg, 'status' => $httpCode);
    }
    return is_array($decoded) ? $decoded : array('error' => 'Invalid JSON response from MikroTik');
}

function login_mikrotik($url, $username, $password)
{
    return _mikrotik_curl_exec(
        rtrim((string) $url, '/') . '/rest/system/resource',
        array('username' => $username, 'password' => $password),
        'GET'
    );
}

function addUser_mikrotik($name_panel, $username, $password, $group)
{
    $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
    if (!is_array($panel)) {
        return array('error' => 'Panel not found');
    }
    $res = _mikrotik_curl_exec(
        rtrim((string) $panel['url_panel'], '/') . '/rest/user-manager/user/add',
        array('username' => $panel['username_panel'], 'password' => $panel['password_panel']),
        'POST',
        array('name' => $username, 'password' => $password)
    );
    if (isset($res['error'])) {
        return $res;
    }
    set_profile_mikrotik($name_panel, $username, $group);
    return $res;
}

function set_profile_mikrotik($name_panel, $username, $prof_name)
{
    $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
    if (!is_array($panel)) {
        return array('error' => 'Panel not found');
    }
    return _mikrotik_curl_exec(
        rtrim((string) $panel['url_panel'], '/') . '/rest/user-manager/user-profile/add',
        array('username' => $panel['username_panel'], 'password' => $panel['password_panel']),
        'POST',
        array('user' => $username, 'profile' => $prof_name)
    );
}

function GetUsermikrotik($name_panel, $username)
{
    $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
    if (!is_array($panel)) {
        return array('error' => 'Panel not found');
    }
    return _mikrotik_curl_exec(
        rtrim((string) $panel['url_panel'], '/') . '/rest/user-manager/user?name=' . rawurlencode((string) $username),
        array('username' => $panel['username_panel'], 'password' => $panel['password_panel']),
        'GET'
    );
}

function GetUsermikrotik_volume($name_panel, $id)
{
    $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
    if (!is_array($panel)) {
        return array('error' => 'Panel not found');
    }
    $res = _mikrotik_curl_exec(
        rtrim((string) $panel['url_panel'], '/') . '/rest/user-manager/user/monitor',
        array('username' => $panel['username_panel'], 'password' => $panel['password_panel']),
        'POST',
        array('once' => true, '.id' => $id)
    );
    if (isset($res['error'])) {
        return $res;
    }
    return isset($res[0]) && is_array($res[0]) ? $res[0] : array();
}

function deleteUser_mikrotik($name_panel, $username)
{
    $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
    if (!is_array($panel)) {
        return array('error' => 'Panel not found');
    }
    return _mikrotik_curl_exec(
        rtrim((string) $panel['url_panel'], '/') . '/rest/user-manager/user/remove',
        array('username' => $panel['username_panel'], 'password' => $panel['password_panel']),
        'POST',
        array('.id' => $username)
    );
}
