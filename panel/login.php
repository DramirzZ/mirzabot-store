<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
if (is_file(__DIR__ . '/../core/SecurityAuth.php')) {
  require_once __DIR__ . '/../core/SecurityAuth.php';
}
if (function_exists('panel_start_session')) {
  panel_start_session();
} elseif (session_status() === PHP_SESSION_NONE) {
  session_start();
}

if (!empty($_SESSION['admin_user'])) {
  header('Location: index.php');
  exit;
}

$clientIp = function_exists('security_client_ip') ? security_client_ip() : ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
if (function_exists('security_is_ip_allowed') && !security_is_ip_allowed($pdo, $clientIp)) {
  http_response_code(403);
  echo 'Access denied from this IP.';
  exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $username = trim($_POST['username'] ?? '');
  $password = $_POST['password'] ?? '';
  $ip = $clientIp;

  if (!csrf_check_value($_POST['_csrf'] ?? '')) {
    $error = $textbotlang['panel']['loginWrongCredentials'];
  } elseif ($username === '' || $password === '') {
    $error = $textbotlang['panel']['loginEnterCredentials'];
  } elseif (!check_login_rate($ip)) {

    $error = $textbotlang['panel']['loginTooManyAttempts'];
    error_log("Login rate limit hit for IP: $ip username: $username");
  } else {

    $admin = select("admin", "*", "username", $username, "select");

    $dummyHash = '$2y$10$dummy.hash.for.timing.attack.prevention.xxxxxxxxxxxxxxxx';
    $storedHash = $admin ? (string) $admin['password'] : $dummyHash;

    $isCorrect = false;
    $storedIsHash = str_starts_with($storedHash, '$2') || str_starts_with($storedHash, '$argon2');
    if ($storedIsHash) {
      $isCorrect = password_verify($password, $storedHash);
    } elseif ($admin) {
      // TODO(security-retirement): Remove legacy plaintext password fallback once all installations have migrated to Argon2id/bcrypt hashes (also retire duplicate legacy vpnbot/ copies).
      $isCorrect = hash_equals($storedHash, $password);
    }

    if ($isCorrect && $admin && $admin['rule'] === 'administrator') {

      if (!$storedIsHash) {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        update("admin", "password", $hash, "username", $username);
      }
      clear_login_rate($ip);
      session_regenerate_id(true);
      $_SESSION['admin_user'] = $admin['username'];
      $_SESSION['login_time'] = time();
      $_SESSION['last_activity'] = time();
      if (function_exists('security_alert_admin_login') && !empty($APIKEY) && !empty($admin['id_admin'])) {
        security_alert_admin_login((string) $APIKEY, (string) $admin['id_admin'], 'login_success', $username, $ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
      }
      flash('success', $textbotlang['panel']['loginWelcomeBack'] . $admin['username']);
      header('Location: index.php');
      exit;
    } else {
      $error = $textbotlang['panel']['loginWrongCredentials'];
      error_log("Failed login for username: $username from IP: $ip");
      if (function_exists('security_alert_admin_login') && !empty($APIKEY) && !empty($adminnumber)) {
        security_alert_admin_login((string) $APIKEY, (string) $adminnumber, 'failed', $username, $ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
      }
    }
  }
}
$isRtl = in_array($panelLang, ['fa', 'ar'], true);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>" data-lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1">
  <meta name="theme-color" content="#090A0D" id="mtc">
  <title><?= htmlspecialchars(panelShopT('login_title'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="stylesheet" href="css/<?= $isRtl ? 'style' : 'style-ltr' ?>.css?v=<?= filemtime(__DIR__ . '/css/' . ($isRtl ? 'style' : 'style-ltr') . '.css') ?>">
  <link rel="stylesheet" href="css/modern.css?v=<?= filemtime(__DIR__ . '/css/modern.css') ?>">
  <link rel="stylesheet" href="css/crimson.css?v=<?= filemtime(__DIR__ . '/css/crimson.css') ?>">
  <script>(function () { var t = localStorage.getItem('panel-theme') || 'crimson'; document.documentElement.setAttribute('data-theme', t); var c = { crimson: '#090A0D', navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C', sunset: '#1A0D0D', slate: '#080808', light: '#F7F8FA', linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF' }; document.documentElement.style.backgroundColor = c[t] || '#090A0D'; var m = document.getElementById('mtc'); if (m && c[t]) m.content = c[t]; })();</script>
</head>

<body>
  <div class="auth">
    <aside class="auth-aside">
      <div class="auth-mark">
        <div class="dot">S</div>
        <span><?= htmlspecialchars(panelShopT('login_brand'), ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="auth-quote">
        <h2><?= htmlspecialchars(panelShopT('login_headline'), ENT_QUOTES, 'UTF-8') ?></h2>
        <cite><?= htmlspecialchars(panelShopT('login_subquote'), ENT_QUOTES, 'UTF-8') ?></cite>
      </div>
      <div class="auth-foot">© <?= date('Y') ?> <?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></div>
    </aside>
    <main class="auth-main">
      <div class="auth-box">
        <h1><?= htmlspecialchars(panelShopT('login_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="lede"><?= htmlspecialchars(panelShopT('login_lede'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($error): ?>
          <div class="notice notice-no" style="margin-bottom:20px"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <form class="auth-form" method="POST" autocomplete="on">
          <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
          <div class="field">
            <label for="username"><?= htmlspecialchars(panelShopT('login_username'), ENT_QUOTES, 'UTF-8') ?></label>
            <input type="text" id="username" name="username" class="input" dir="ltr" placeholder="admin"
              value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required autofocus
              maxlength="100">
          </div>
          <div class="field">
            <label for="password"><?= htmlspecialchars(panelShopT('login_password'), ENT_QUOTES, 'UTF-8') ?></label>
            <input type="password" id="password" name="password" class="input" dir="ltr" placeholder="••••••••"
              autocomplete="current-password" required maxlength="200">
          </div>
          <button type="submit" class="btn btn-primary" id="loginBtn" style="width:100%">
            <span id="loginText"><?= htmlspecialchars(panelShopT('login_submit'), ENT_QUOTES, 'UTF-8') ?></span>
            <span id="loginSpin"
              style="display:none;width:16px;height:16px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite"></span>
          </button>
        </form>
        <div class="auth-bottom"><?= htmlspecialchars(panelShopT('login_note'), ENT_QUOTES, 'UTF-8') ?></div>
        <div style="margin-top:16px;display:flex;justify-content:center"><?php include __DIR__ . '/inc/lang_menu.php'; ?></div>
      </div>
    </main>
  </div>
  <script src="js/login.js?v=<?= filemtime(__DIR__ . '/js/login.js') ?>"></script>
</body>

</html>
