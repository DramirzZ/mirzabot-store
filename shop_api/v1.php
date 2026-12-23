<?php

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../shop/schema.php';
require_once __DIR__ . '/../shop/service.php';
require_once __DIR__ . '/../shop/features.php';

shopEnsureFeatureSchema($pdo);

function shopApiJson(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function shopApiRateLimit(string $bucket, int $maxRequests = 60, int $windowSeconds = 60): void
{
    $file = sys_get_temp_dir() . '/mirza_shop_rl_' . hash('sha256', $bucket) . '.json';
    $now = time();
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return;
    }
    @chmod($file, 0600);
    $exceeded = false;
    try {
        if (flock($fh, LOCK_EX)) {
            rewind($fh);
            $raw = stream_get_contents($fh);
            $hits = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($hits)) {
                $hits = [];
            }
            $hits = array_values(array_filter($hits, fn($t) => is_int($t) && ($now - $t) < $windowSeconds));
            if (count($hits) >= $maxRequests) {
                $exceeded = true;
            } else {
                $hits[] = $now;
                rewind($fh);
                ftruncate($fh, 0);
                fwrite($fh, (string) json_encode($hits));
                fflush($fh);
            }
            flock($fh, LOCK_UN);
        }
    } finally {
        fclose($fh);
    }
    if ($exceeded) {
        header('Retry-After: ' . $windowSeconds);
        shopApiJson(429, ['error' => 'Rate limit exceeded']);
    }
}

require_once __DIR__ . '/../core/SecurityAuth.php';
$clientIp = security_client_ip();
shopApiRateLimit('ip:' . $clientIp, 120, 60);

// Extract X-API-Key header
$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($apiKey === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strtolower($k) === 'x-api-key') {
            $apiKey = trim((string) $v);
            break;
        }
    }
}

if ($apiKey === '') {
    shopApiJson(401, ['error' => 'Missing X-API-Key header']);
}

$user = shopFindUserByApiKey($pdo, $apiKey);
if (!$user) {
    shopApiRateLimit('badkey:' . $clientIp, 15, 60);
    shopApiJson(401, ['error' => 'Invalid or revoked API key']);
}
if (is_file(__DIR__ . '/../core/ApiTokenGuard.php')) {
    require_once __DIR__ . '/../core/ApiTokenGuard.php';
    $kRow = $pdo->prepare("SELECT is_active, scopes, expires_at FROM shop_api_keys WHERE api_key_hash = ? LIMIT 1");
    $kRow->execute([hash('sha256', $apiKey)]);
    $keyMeta = $kRow->fetch(PDO::FETCH_ASSOC);
    if ($keyMeta && !api_token_is_valid($keyMeta)) {
        shopApiJson(401, ['error' => 'API key expired or inactive']);
    }
    if (blacklist_is_blocked($pdo, $clientIp, 'ip') || blacklist_is_blocked($pdo, (string) $user['id'], 'telegram_id')) {
        shopApiJson(403, ['error' => 'Access denied by security blacklist']);
    }
}
shopApiRateLimit('user:' . (string) $user['id'], 60, 60);

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = trim((string) ($_GET['route'] ?? ''), '/');
if ($route === '') {
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (preg_match('#/shop_api/v1/(.*)$#', $uriPath, $m)) {
        $route = trim($m[1], '/');
    }
}

// GET /me
if ($method === 'GET' && $route === 'me') {
    shopApiJson(200, [
        'telegram_id' => (string) $user['id'],
        'username' => (string) ($user['username'] ?? ''),
        'balance' => (int) ($user['Balance'] ?? 0),
        'currency' => 'IRT',
    ]);
}

// GET /products
if ($method === 'GET' && $route === 'products') {
    $rows = $pdo->query("
        SELECT p.*, c.name AS category_name
        FROM shop_products p
        LEFT JOIN shop_categories c ON c.id = p.category_id
        WHERE p.is_active = 1
        ORDER BY p.category_id ASC, p.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $products = [];
    foreach ($rows as $p) {
        $pricing = shopGetEffectivePrice($pdo, $p, (string) $user['id']);
        $products[] = [
            'id' => (int) $p['id'],
            'category' => (string) ($p['category_name'] ?? ''),
            'name' => (string) $p['name'],
            'description' => (string) ($p['description'] ?? ''),
            'type' => (string) $p['product_type'],
            'base_price' => (int) $pricing['base_price'],
            'price' => (int) $pricing['unit_price'],
            'flash_sale' => $pricing['flash_sale'],
            'reseller_tier' => $pricing['reseller_tier'],
            'stock' => shopProductStockCount($pdo, $p),
        ];
    }
    shopApiJson(200, ['products' => $products]);
}

// POST /order
if ($method === 'POST' && $route === 'order') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) {
        shopApiJson(400, ['error' => 'Invalid JSON body']);
    }
    $idemKey = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    $idemReserved = false;
    if ($idemKey !== '' && strlen($idemKey) <= 128) {
        $reserveStmt = $pdo->prepare("INSERT IGNORE INTO shop_idempotency_keys (user_id, idem_key, response_code, response_body) VALUES (?, ?, 0, '__IN_PROGRESS__')");
        $reserveStmt->execute([(string) $user['id'], $idemKey]);
        if ($reserveStmt->rowCount() === 0) {
            $iStmt = $pdo->prepare("SELECT response_code, response_body FROM shop_idempotency_keys WHERE user_id = ? AND idem_key = ? LIMIT 1");
            $iStmt->execute([(string) $user['id'], $idemKey]);
            $cached = $iStmt->fetch(PDO::FETCH_ASSOC);
            if ($cached) {
                if ((int) $cached['response_code'] === 0) {
                    shopApiJson(409, ['error' => 'Request with this Idempotency-Key is already in progress']);
                }
                http_response_code((int) $cached['response_code']);
                echo (string) $cached['response_body'];
                exit;
            }
        } else {
            $idemReserved = true;
        }
    }

    $productId = (int) ($body['product_id'] ?? 0);
    $quantity = max(1, min(50, (int) ($body['quantity'] ?? 1)));
    $customerInput = trim((string) ($body['customer_input'] ?? ''));
    $couponCode = trim((string) ($body['coupon_code'] ?? ''));

    if ($productId <= 0) {
        if ($idemReserved) {
            $pdo->prepare("DELETE FROM shop_idempotency_keys WHERE user_id = ? AND idem_key = ? AND response_code = 0")
                ->execute([(string) $user['id'], $idemKey]);
        }
        shopApiJson(422, ['error' => 'product_id is required']);
    }

    // Wave 5: Reseller API Sandbox Mode (X-Sandbox: 1) — zero balance deduction, zero stock touch
    if (trim((string) ($_SERVER['HTTP_X_SANDBOX'] ?? '')) === '1' || !empty($body['sandbox'])) {
        if ($idemReserved) {
            $pdo->prepare("DELETE FROM shop_idempotency_keys WHERE user_id = ? AND idem_key = ? AND response_code = 0")
                ->execute([(string) $user['id'], $idemKey]);
        }
        $pStmt = $pdo->prepare("SELECT id, name, sell_price, is_active FROM shop_products WHERE id = ? LIMIT 1");
        $pStmt->execute([$productId]);
        $sp = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$sp) {
            shopApiJson(404, ['error' => 'Product not found', 'sandbox' => true]);
        }
        shopApiJson(200, [
            'sandbox'      => true,
            'order_id'     => 'SBX-' . strtoupper(bin2hex(random_bytes(4))),
            'product_name' => (string) $sp['name'],
            'quantity'     => $quantity,
            'total_price'  => (int) $sp['sell_price'] * $quantity,
            'status'       => 'completed',
            'delivery'     => 'SANDBOX-SAMPLE-DELIVERY-ITEM',
        ]);
    }

    $res = shopPurchaseProduct($pdo, (string) $user['id'], $productId, $quantity, $customerInput, 'api', $couponCode);
    if (empty($res['ok'])) {
        if ($idemReserved) {
            $pdo->prepare("DELETE FROM shop_idempotency_keys WHERE user_id = ? AND idem_key = ? AND response_code = 0")
                ->execute([(string) $user['id'], $idemKey]);
        }
        $httpCode = ($res['code'] ?? '') === 'INSUFFICIENT_BALANCE' ? 402 : (($res['code'] ?? '') === 'NOT_FOUND' ? 404 : 400);
        shopApiJson($httpCode, ['error' => $res['error'] ?? 'Order failed', 'code' => $res['code'] ?? 'ERROR']);
    }

    $payload = [
        'order_id' => $res['order_code'],
        'product_name' => $res['product_name'],
        'quantity' => $res['quantity'],
        'total_price' => $res['total_price'],
        'status' => $res['status'],
        'delivery' => $res['delivery_data'],
    ];
    if ($idemReserved) {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo->prepare("UPDATE shop_idempotency_keys SET response_code = 201, response_body = ? WHERE user_id = ? AND idem_key = ?")
            ->execute([$encoded, (string) $user['id'], $idemKey]);
    }
    shopApiJson(201, $payload);
}

// GET /orders
if ($method === 'GET' && $route === 'orders') {
    $stmt = $pdo->prepare("
        SELECT order_code AS order_id, product_id, product_name, quantity, total_price, status, created_at
        FROM shop_orders
        WHERE user_id = ?
        ORDER BY id DESC
        LIMIT 50
    ");
    $stmt->execute([(string) $user['id']]);
    shopApiJson(200, ['orders' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// GET /order/{id}
if ($method === 'GET' && preg_match('#^order/([^/]+)$#', $route, $m)) {
    $order = shopRecoverOrder($pdo, (string) $user['id'], $m[1]);
    if (!$order) {
        shopApiJson(404, ['error' => 'Order not found']);
    }
    shopApiJson(200, [
        'order_id' => $order['order_code'],
        'product_id' => (int) $order['product_id'],
        'product_name' => $order['product_name'],
        'quantity' => (int) $order['quantity'],
        'total_price' => (int) $order['total_price'],
        'status' => $order['status'],
        'delivery' => $order['delivery_data'],
        'created_at' => $order['created_at'],
    ]);
}

// GET /stats
if ($method === 'GET' && $route === 'stats') {
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_orders,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_orders,
            COALESCE(SUM(CASE WHEN status IN ('completed','manual_pending') THEN total_price ELSE 0 END), 0) AS total_spent
        FROM shop_orders
        WHERE user_id = ?
    ");
    $stmt->execute([(string) $user['id']]);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    shopApiJson(200, [
        'balance' => (int) ($user['Balance'] ?? 0),
        'total_orders' => (int) ($stats['total_orders'] ?? 0),
        'completed_orders' => (int) ($stats['completed_orders'] ?? 0),
        'total_spent' => (int) ($stats['total_spent'] ?? 0),
    ]);
}

// POST /bundle/{id}/order
if ($method === 'POST' && preg_match('#^bundle/(\d+)/order$#', $route, $m)) {
    $res = shopPurchaseBundle($pdo, (string) $user['id'], (int) $m[1], 'api');
    if (empty($res['ok'])) {
        shopApiJson(400, ['error' => $res['error'] ?? 'Bundle order failed']);
    }
    shopApiJson(201, $res);
}

// POST /voucher/redeem
if ($method === 'POST' && $route === 'voucher/redeem') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $res = shopRedeemVoucher($pdo, (string) $user['id'], (string) ($body['code'] ?? ''));
    if (empty($res['ok'])) {
        shopApiJson(400, ['error' => $res['error'] ?? 'Voucher failed']);
    }
    shopApiJson(200, $res);
}

// POST /checkin
if ($method === 'POST' && $route === 'checkin') {
    $res = shopClaimDailyCheckin($pdo, (string) $user['id']);
    if (empty($res['ok'])) {
        shopApiJson(400, ['error' => $res['error'] ?? 'Check-in failed']);
    }
    shopApiJson(200, $res);
}

shopApiJson(404, ['error' => 'Endpoint not found', 'route' => $route]);
