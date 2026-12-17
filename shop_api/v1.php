<?php

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../shop/schema.php';
require_once __DIR__ . '/../shop/service.php';

shopEnsureSchema($pdo);

function shopApiJson(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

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
    shopApiJson(401, ['error' => 'Invalid or revoked API key']);
}

// Lightweight per-key rate limit (120 requests / 60 seconds)
$rlFile = sys_get_temp_dir() . '/shop_api_rl_' . hash('sha256', $apiKey);
$rlNow = time();
$rlData = @json_decode(@file_get_contents($rlFile) ?: '[]', true);
$rlData = is_array($rlData) ? array_values(array_filter($rlData, fn($t) => ($rlNow - (int) $t) < 60)) : [];
if (count($rlData) >= 120) {
    header('Retry-After: 60');
    shopApiJson(429, ['error' => 'Rate limit exceeded. Try again shortly.']);
}
$rlData[] = $rlNow;
@file_put_contents($rlFile, json_encode($rlData), LOCK_EX);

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
        $products[] = [
            'id' => (int) $p['id'],
            'category' => (string) ($p['category_name'] ?? ''),
            'name' => (string) $p['name'],
            'description' => (string) ($p['description'] ?? ''),
            'type' => (string) $p['product_type'],
            'price' => (int) $p['price'],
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
    $productId = (int) ($body['product_id'] ?? 0);
    $quantity = max(1, min(50, (int) ($body['quantity'] ?? 1)));
    $customerInput = trim((string) ($body['customer_input'] ?? ''));

    if ($productId <= 0) {
        shopApiJson(422, ['error' => 'product_id is required']);
    }

    $res = shopPurchaseProduct($pdo, (string) $user['id'], $productId, $quantity, $customerInput, 'api');
    if (empty($res['ok'])) {
        $httpCode = ($res['code'] ?? '') === 'INSUFFICIENT_BALANCE' ? 402 : (($res['code'] ?? '') === 'NOT_FOUND' ? 404 : 400);
        shopApiJson($httpCode, ['error' => $res['error'] ?? 'Order failed', 'code' => $res['code'] ?? 'ERROR']);
    }

    shopApiJson(201, [
        'order_id' => $res['order_code'],
        'product_name' => $res['product_name'],
        'quantity' => $res['quantity'],
        'total_price' => $res['total_price'],
        'status' => $res['status'],
        'delivery' => $res['delivery_data'],
    ]);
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

shopApiJson(404, ['error' => 'Endpoint not found', 'route' => $route]);
