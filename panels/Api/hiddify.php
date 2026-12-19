<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../request.php';
#-----------------------------#
function getdatauser($username, $location)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $url = $marzban_list_get['url_panel'] . '/api/v2/admin/user/';
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_HTTPGET, true);
    $allowInsecure = in_array(strtolower(trim((string) (getenv('MIRZA_ALLOW_INSECURE_SSL') ?: '0'))), ['1', 'true', 'on', 'yes'], true);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$allowInsecure);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $allowInsecure ? 0 : 2);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Basic ' . base64_encode("{$marzban_list_get['secret_code']}:")
    ));

    $output = curl_exec($ch);
    if ($output === false) {
        return ['message' => curl_error($ch) ?: 'Hiddify request failed', 'error' => true];
    }
    $data_useer = json_decode($output, true);
    if (!is_array($data_useer)) {
        return ['message' => 'Invalid JSON response from Hiddify', 'error' => true];
    }
    if (isset($data_useer['message']))
        return $data_useer;
    if (count($data_useer) == 0)
        return [];
    foreach ($data_useer as $data) {
        if (!isset($data['name']))
            continue;
        if ($data['name'] == $username) {
            return $data;
        }
    }
    return null;
}
function serverstatus($location)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $url = $marzban_list_get['url_panel'] . '/api/v2/admin/server_status/';
    $headers = array(
        'Authorization: Basic ' . base64_encode("{$marzban_list_get['secret_code']}:")
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $response = $req->get();
    return $response;
}
// #-----------------------------#
function adduserhi($location, array $data)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $url = $marzban_list_get['url_panel'] . '/api/v2/admin/user/';
    $payload = json_encode($data, true);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
        'Hiddify-API-Key: ' . $marzban_list_get['secret_code']
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $response = $req->post($payload);
    return $response;
}
// #-----------------------------#
function updateuserhi($username, $location, array $data)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $paneldata = getdatauser($username, $location);
    if (!is_array($paneldata) || empty($paneldata['uuid'])) {
        return ['status' => null, 'body' => null, 'error' => 'user not found on panel'];
    }
    $url = $marzban_list_get['url_panel'] . '/api/v2/admin/user/' . $paneldata['uuid'] . "/";
    $payload = json_encode($data, true);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
        'Hiddify-API-Key: ' . $marzban_list_get['secret_code']
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $response = $req->PATCH($payload);
    return $response;
}
//----------------------------------
function removeuserhi($location, $uuid)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    $url = $marzban_list_get['url_panel'] . "/api/v2/admin/user/$uuid/";
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
        'Hiddify-API-Key: ' . $marzban_list_get['secret_code']
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $response = $req->delete();
    return $response;
}
