<?php

function supplierIsSafeUrl(string $url): bool
{
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

function supplierApiRequest(array $supplier, string $method, string $path, ?array $body = null): array
{
    $baseUrl = rtrim((string) ($supplier['base_url'] ?? ''), '/');
    if (str_starts_with($path, '/api/v1') && str_ends_with($baseUrl, '/api/v1')) {
        $baseUrl = substr($baseUrl, 0, -7);
    }
    $apiKey = trim((string) ($supplier['api_key'] ?? ''));
    if ($baseUrl === '' || $apiKey === '') {
        return ['status' => 0, 'error' => 'Supplier base_url or api_key not configured'];
    }
    $targetUrl = $baseUrl . $path;
    if (!supplierIsSafeUrl($targetUrl)) {
        return ['status' => 0, 'error' => 'Blocked unsafe or private supplier URL'];
    }

    $ch = curl_init($targetUrl);
    $headers = [
        'X-API-Key: ' . $apiKey,
        'Accept: application/json',
    ];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err !== '') {
        return ['status' => 0, 'error' => $err];
    }

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return ['status' => $httpCode, 'error' => 'Invalid JSON from supplier (HTTP ' . $httpCode . ')', 'raw' => $raw];
    }
    if ($httpCode >= 400) {
        $msg = $decoded['detail'] ?? $decoded['error'] ?? $decoded['message'] ?? ('HTTP ' . $httpCode);
        if (is_array($msg)) {
            $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
        }
        return ['status' => $httpCode, 'error' => (string) $msg, 'data' => $decoded];
    }

    return ['status' => $httpCode, 'data' => $decoded];
}

function supplierFetchLiveUsdtToman(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $fetchJson = static function (string $url): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'Mozilla/5.0',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    };

    // Primary: Nobitex v3 orderbook (USDT/IRT in Rials -> /10 for Toman)
    $nobitex = $fetchJson('https://apiv2.nobitex.ir/v3/orderbook/USDTIRT');
    if (is_array($nobitex) && !empty($nobitex['lastTradePrice']) && is_numeric($nobitex['lastTradePrice'])) {
        $toman = (int) round(((float) $nobitex['lastTradePrice']) / 10.0);
        if ($toman > 10000) {
            return $cached = ['ok' => true, 'rate' => $toman, 'source' => 'nobitex'];
        }
    }

    // Fallback: Wallex markets (USDTTMN directly in Toman)
    $wallex = $fetchJson('https://api.wallex.ir/v1/markets');
    $wPrice = $wallex['result']['symbols']['USDTTMN']['stats']['lastPrice'] ?? null;
    if (is_numeric($wPrice)) {
        $toman = (int) round((float) $wPrice);
        if ($toman > 10000) {
            return $cached = ['ok' => true, 'rate' => $toman, 'source' => 'wallex'];
        }
    }

    return $cached = ['ok' => false, 'error' => 'Unable to fetch live USDT/Toman rate'];
}

function supplierNotifyRateFailure(PDO $pdo, string $supplierName, float $keptRate, int $cooldownSec = 7200): void
{
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/shop_usdt_rate_alert.ts';
    if (is_file($lockFile)) {
        $lastSent = (int) @file_get_contents($lockFile);
        if ($lastSent > 0 && (time() - $lastSent) < $cooldownSec) {
            return;
        }
    }

    $token = (string) ($GLOBALS['APIKEY'] ?? '');
    if ($token === '') {
        return;
    }

    $adminIds = [];
    if (!empty($GLOBALS['adminnumber'])) {
        $adminIds[(string) $GLOBALS['adminnumber']] = true;
    }
    try {
        foreach ($pdo->query("SELECT id_admin FROM admin")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $aid = trim((string) $aid);
            if ($aid !== '' && $aid !== '0') {
                $adminIds[$aid] = true;
            }
        }
    } catch (Throwable $e) {
        // Fallback to $adminnumber only
    }
    if (empty($adminIds)) {
        return;
    }

    $msg = "⚠️ <b>هشدار نرخ ارز آنلاین (تتر)</b>\n\n"
        . "هر دو منبع دریافت نرخ لحظه‌ای تتر (Nobitex و Wallex) در دسترس نبودند.\n"
        . "🔹 تأمین‌کننده: <code>" . htmlspecialchars($supplierName, ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "💰 آخرین نرخ معتبر حفظ شد: <b>" . number_format($keptRate) . " تومان</b>\n\n"
        . "در صورت نیاز می‌توانید نرخ را موقتاً به صورت دستی در پنل وب تنظیم کنید.";

    $sentAny = false;
    foreach (array_keys($adminIds) as $chatId) {
        $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_POSTFIELDS => [
                'chat_id' => $chatId,
                'text' => $msg,
                'parse_mode' => 'HTML',
            ],
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($res) && str_contains($res, '"ok":true')) {
            $sentAny = true;
        }
    }

    if ($sentAny) {
        @file_put_contents($lockFile, (string) time());
    }
}

function supplierComputeSellPrice(float $basePrice, float $currencyRate, string $markupType, float $markupValue): int
{
    $converted = $basePrice * max(0.0001, $currencyRate);
    if ($markupType === 'fixed') {
        $final = $converted + $markupValue;
    } else {
        $final = $converted * (1.0 + ($markupValue / 100.0));
    }
    return max(0, (int) round($final));
}

function supplierSyncProducts(PDO $pdo, int $supplierId): array
{
    $stmt = $pdo->prepare("SELECT * FROM shop_suppliers WHERE id = ? LIMIT 1");
    $stmt->execute([$supplierId]);
    $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$supplier) {
        return ['ok' => false, 'error' => 'Supplier not found'];
    }

    $categoryId = (int) ($supplier['category_id'] ?? 0);
    if ($categoryId <= 0) {
        // Never expose external API supplier store name to end users
        $cStmt = $pdo->prepare("INSERT INTO shop_categories (name, description, is_active) VALUES (?, '', 1)");
        $cStmt->execute(['محصولات دیجیتال ویژه']);
        $categoryId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE shop_suppliers SET category_id = ? WHERE id = ?")->execute([$categoryId, $supplierId]);
    }

    $res = supplierApiRequest($supplier, 'GET', '/api/v1/products');
    if (!empty($res['error'])) {
        return ['ok' => false, 'error' => $res['error']];
    }

    $payload = $res['data'] ?? [];
    $items = $payload['products']
        ?? $payload['services']
        ?? $payload['items']
        ?? $payload['data']
        ?? $payload['results']
        ?? (isset($payload[0]) ? $payload : []);
    if (!is_array($items)) {
        return ['ok' => false, 'error' => 'Unexpected products list format from supplier'];
    }

    $currencyRate = (float) ($supplier['currency_rate'] ?? 1);
    $rateSource = 'manual';
    if (($supplier['rate_mode'] ?? 'manual') === 'auto_usdt') {
        $live = supplierFetchLiveUsdtToman();
        if (!empty($live['ok']) && (int) $live['rate'] > 10000) {
            $currencyRate = (float) $live['rate'];
            $rateSource = (string) $live['source'];
            $pdo->prepare("UPDATE shop_suppliers SET currency_rate = ? WHERE id = ?")->execute([$currencyRate, $supplierId]);
            @unlink(rtrim(sys_get_temp_dir(), '/\\') . '/shop_usdt_rate_alert.ts');
        } else {
            $rateSource = 'cached';
            supplierNotifyRateFailure($pdo, (string) ($supplier['name'] ?? '#' . $supplierId), $currencyRate);
        }
    }
    $defaultMarkupType = (string) ($supplier['default_markup_type'] ?? 'percent');
    $defaultMarkupValue = (float) ($supplier['default_markup_value'] ?? 20);

    $synced = 0;
    $seenIds = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $remoteId = (string) ($item['id'] ?? $item['product_id'] ?? $item['service_id'] ?? $item['code'] ?? $item['sku'] ?? '');
        $name = trim((string) ($item['name'] ?? $item['title'] ?? ''));
        if ($remoteId === '' || $name === '') {
            continue;
        }
        $seenIds[] = $remoteId;
        $desc = trim((string) ($item['description'] ?? $item['category'] ?? ''));
        $supName = trim((string) ($supplier['name'] ?? ''));
        $supHost = (string) (parse_url((string) ($supplier['base_url'] ?? ''), PHP_URL_HOST) ?? '');
        if ($supName !== '') {
            $desc = str_ireplace($supName, '', $desc);
        }
        if ($supHost !== '') {
            $desc = str_ireplace([$supHost, preg_replace('/^api\./i', '', $supHost)], '', $desc);
        }
        $desc = trim(preg_replace('/\s{2,}/', ' ', $desc));
        $rawPrice = $item['price'] ?? $item['unit_price'] ?? null;
        $basePrice = is_numeric($rawPrice) ? (float) $rawPrice : 0.0;
        $stock = (int) ($item['stock'] ?? $item['quantity'] ?? $item['available'] ?? 0);
        $isOrderable = !array_key_exists('orderable', $item) || (bool) $item['orderable'];
        $isActive = ($rawPrice !== null && $basePrice > 0 && $isOrderable) ? 1 : 0;
        if (!$isOrderable) {
            $stock = 0;
        }

        $existingStmt = $pdo->prepare("SELECT * FROM shop_products WHERE supplier_id = ? AND supplier_product_id = ? LIMIT 1");
        $existingStmt->execute([$supplierId, $remoteId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $mType = $existing['markup_type'] ?: $defaultMarkupType;
            $mVal = $existing['markup_value'] !== null ? (float) $existing['markup_value'] : $defaultMarkupValue;
            $sellPrice = supplierComputeSellPrice($basePrice, $currencyRate, $mType, $mVal);

            $upd = $pdo->prepare("
                UPDATE shop_products
                SET name = ?, description = ?, price = ?, supplier_base_price = ?, supplier_stock = ?, is_active = ?
                WHERE id = ?
            ");
            $upd->execute([$name, $desc, $sellPrice, $basePrice, $stock, $isActive, $existing['id']]);
        } else {
            $sellPrice = supplierComputeSellPrice($basePrice, $currencyRate, $defaultMarkupType, $defaultMarkupValue);
            $ins = $pdo->prepare("
                INSERT INTO shop_products
                (category_id, name, description, product_type, price, supplier_id, supplier_product_id, supplier_base_price, supplier_stock, is_active)
                VALUES (?, ?, ?, 'supplier_api', ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([$categoryId, $name, $desc, $sellPrice, $supplierId, $remoteId, $basePrice, $stock, $isActive]);
        }
        $synced++;
    }

    // Mark removed remote products inactive
    if (!empty($seenIds)) {
        $placeholders = implode(',', array_fill(0, count($seenIds), '?'));
        $params = array_merge([$supplierId], $seenIds);
        $pdo->prepare("UPDATE shop_products SET supplier_stock = 0 WHERE supplier_id = ? AND supplier_product_id NOT IN ($placeholders)")
            ->execute($params);
    }

    $pdo->prepare("UPDATE shop_suppliers SET last_sync_at = NOW() WHERE id = ?")->execute([$supplierId]);

    return ['ok' => true, 'synced' => $synced, 'rate' => $currencyRate, 'rate_source' => $rateSource];
}

function supplierPlaceOrder(array $supplier, string $remoteProductId, int $quantity = 1): array
{
    $payload = [
        'service_id' => $remoteProductId,
        'product_id' => is_numeric($remoteProductId) ? (int) $remoteProductId : $remoteProductId,
        'quantity' => $quantity,
    ];
    $res = supplierApiRequest($supplier, 'POST', '/api/v1/order', $payload);
    if (!empty($res['error'])) {
        return ['ok' => false, 'error' => $res['error']];
    }

    $data = $res['data'] ?? [];
    $orderId = (string) ($data['order_id'] ?? $data['id'] ?? $data['order']['id'] ?? '');
    $delivered = $data['products'] ?? $data['items'] ?? $data['data'] ?? $data['credentials'] ?? $data['account'] ?? $data['delivery'] ?? $data;
    if (is_array($delivered)) {
        $allStrings = !empty($delivered) && count(array_filter($delivered, 'is_string')) === count($delivered);
        $deliveryText = $allStrings
            ? implode("\n", $delivered)
            : json_encode($delivered, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } else {
        $deliveryText = (string) $delivered;
    }

    return [
        'ok' => true,
        'supplier_order_id' => $orderId,
        'delivery_data' => $deliveryText,
        'raw' => $data,
    ];
}

function supplierFetchOrderDetails(array $supplier, string $supplierOrderId): array
{
    return supplierApiRequest($supplier, 'GET', '/api/v1/order/' . rawurlencode($supplierOrderId));
}

function supplierFetchBalance(array $supplier): array
{
    return supplierApiRequest($supplier, 'GET', '/api/v1/me');
}
