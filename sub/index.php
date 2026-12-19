<?php
ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
$ManagePanel = new ManagePanel();
header('Content-Type: text/plain; charset=utf-8');
$url = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$parts = explode("/sub/", (string) $url);
$token = trim($parts[1] ?? '');
if ($token === '' || !preg_match('/^[a-f0-9]{4,64}$/i', $token)) {
    echo "ERROR!";
    exit;
}
try {
    $nameloc = select("invoice", "*", "id_invoice", $token, "select");
    if (!is_array($nameloc) || !in_array($nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {
        echo "ERROR!";
        exit;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    $links = [];
    if (is_array($DataUserOut) && isset($DataUserOut['links']) && is_array($DataUserOut['links'])) {
        foreach ($DataUserOut['links'] as $link) {
            $trimmed = trim((string) $link);
            if ($trimmed !== '') {
                $links[] = $trimmed;
            }
        }
    }
    $usedBytes = max(0, (int) ($DataUserOut['used_traffic'] ?? 0));
    $totalBytes = max(0, (int) ($DataUserOut['data_limit'] ?? 0));
    $expireTs = max(0, (int) ($DataUserOut['expire'] ?? 0));
    header('profile-update-interval: 6');
    header('content-disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) $nameloc['username']) . '"');
    if ($totalBytes > 0 || $expireTs > 0 || $usedBytes > 0) {
        header("subscription-userinfo: upload=0; download={$usedBytes}; total={$totalBytes}; expire={$expireTs}");
    }
    $payload = implode("\n", $links);
    $format = strtolower(trim((string) ($_GET['format'] ?? '')));
    $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $wantsBase64 = $format === 'base64'
        || ($format === '' && preg_match('/(v2rayng|v2rayn|shadowrocket|streisand|hiddify|v2box|nekobox|nekoray|karing|foxray)/i', $ua));
    echo $wantsBase64 ? base64_encode($payload) : $payload;
} catch (Throwable $e) {
    error_log('sub endpoint error: ' . $e->getMessage());
    echo "Error!";
}
