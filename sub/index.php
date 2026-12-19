<?php
ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
if (is_file(__DIR__ . '/../core/RetentionService.php')) {
    require_once __DIR__ . '/../core/RetentionService.php';
}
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
    $officialInfo = function_exists('retention_official_channel_info') ? retention_official_channel_info() : [];
    if (!empty($officialInfo['support_url'])) {
        header('support-url: ' . $officialInfo['support_url']);
    } elseif (!empty($officialInfo['channel_url'])) {
        header('support-url: ' . $officialInfo['channel_url']);
    }
    if (!empty($officialInfo['channel_label'])) {
        header('announce: base64:' . base64_encode('Verified Official Channel: ' . $officialInfo['channel_label']));
    }
    if ($totalBytes > 0 || $expireTs > 0 || $usedBytes > 0) {
        header("subscription-userinfo: upload=0; download={$usedBytes}; total={$totalBytes}; expire={$expireTs}");
    }
    $resetNotice = null;
    $resetSigKey = (string) ($APIKEY ?? '') . '|' . (string) ($nameloc['id_invoice'] ?? '');
    $resetSig = hash_hmac('sha256', 'self_reset:' . $token, $resetSigKey);
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['action'] ?? '') === 'self_reset'
        && isset($pdo) && $pdo instanceof PDO
        && function_exists('retention_self_reset_link')
    ) {
        $postedSig = (string) ($_POST['sig'] ?? '');
        if (hash_equals($resetSig, $postedSig)) {
            $resetNotice = retention_self_reset_link($pdo, $nameloc, static function (array $inv) use ($ManagePanel): array {
                $r = $ManagePanel->Revoke_sub((string) $inv['Service_location'], (string) $inv['username']);
                $ok = is_array($r) ? (!empty($r['status']) || !isset($r['status'])) : (bool) $r;
                return $ok ? ['ok' => true] : ['ok' => false, 'error' => (string) ($r['msg'] ?? 'panel_error')];
            });
        } else {
            $resetNotice = ['ok' => false, 'error' => 'invalid_signature'];
        }
    }
    $payload = implode("\n", $links);
    $format = strtolower(trim((string) ($_GET['format'] ?? '')));
    $rawUa = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (isset($pdo) && $pdo instanceof PDO && is_file(__DIR__ . '/../panels/UserDiagnostics.php')) {
        try {
            require_once __DIR__ . '/../panels/UserDiagnostics.php';
            diag_record_sub_fetch($pdo, $nameloc, $rawUa);
        } catch (Throwable $diagErr) {
            error_log('sub telemetry error: ' . $diagErr->getMessage());
        }
    }
    $ua = strtolower($rawUa);
    $isVpnClient = (bool) preg_match('/(v2rayng|v2rayn|shadowrocket|streisand|hiddify|v2box|nekobox|nekoray|karing|foxray|clash|sing-box|curl|wget)/i', $ua);
    $acceptHtml = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html');
    if ($format === '' && !$isVpnClient && $acceptHtml && is_file(__DIR__ . '/portal.php')) {
        $portalLang = strtolower(trim((string) ($_GET['lang'] ?? 'fa')));
        if (!in_array($portalLang, ['fa', 'en', 'ar', 'ru', 'zh'], true)) {
            $portalLang = 'fa';
        }
        $radarSnap = ['status' => 'unknown', 'label_fa' => 'نامشخص', 'label' => 'Unknown'];
        if (isset($pdo) && $pdo instanceof PDO && is_file(__DIR__ . '/../panels/OutageRadar.php')) {
            require_once __DIR__ . '/../panels/OutageRadar.php';
            $radarSnap = radar_cross_reference($pdo, 'IR', $portalLang);
        }
        header('Content-Type: text/html; charset=utf-8');
        require __DIR__ . '/portal.php';
        exit;
    }
    header('content-disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) $nameloc['username']) . '"');
    $wantsBase64 = $format === 'base64'
        || ($format === '' && preg_match('/(v2rayng|v2rayn|shadowrocket|streisand|hiddify|v2box|nekobox|nekoray|karing|foxray)/i', $ua));
    echo $wantsBase64 ? base64_encode($payload) : $payload;
} catch (Throwable $e) {
    error_log('sub endpoint error: ' . $e->getMessage());
    echo "Error!";
}
