<?php

require_once __DIR__ . '/schema.php';

function backupStorageDir(): string
{
    $dir = __DIR__ . '/../storage/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes\nRequire all denied\n");
    }
    return $dir;
}

function backupListTables(PDO $pdo): array
{
    $rows = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
    return array_map(fn($r) => (string) $r[0], $rows);
}

function backupExportSqlString(PDO $pdo): string
{
    $tables = backupListTables($pdo);
    $out = "-- MirzaBot Store Full SQL Backup\n";
    $out .= "-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC\n\n";
    $out .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $table) {
        $safeTable = str_replace('`', '``', $table);
        $createRow = $pdo->query("SHOW CREATE TABLE `{$safeTable}`")->fetch(PDO::FETCH_NUM);
        if (!$createRow) {
            continue;
        }
        $out .= "DROP TABLE IF EXISTS `{$safeTable}`;\n";
        $out .= $createRow[1] . ";\n\n";

        $stmt = $pdo->query("SELECT * FROM `{$safeTable}`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols = array_map(fn($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));
            $vals = array_map(function ($v) use ($pdo) {
                if ($v === null) {
                    return 'NULL';
                }
                return $pdo->quote((string) $v);
            }, array_values($row));
            $out .= "INSERT INTO `{$safeTable}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
        }
        $out .= "\n";
    }

    $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    return $out;
}

function backupCreateSafetySnapshot(PDO $pdo, string $prefix = 'snapshot'): ?string
{
    try {
        $sql = backupExportSqlString($pdo);
        $dir = backupStorageDir();
        $name = $prefix . '_' . date('Ymd_His') . '.sql.gz';
        $path = $dir . '/' . $name;
        if (function_exists('gzencode')) {
            @file_put_contents($path, gzencode($sql, 6));
        } else {
            $name = $prefix . '_' . date('Ymd_His') . '.sql';
            $path = $dir . '/' . $name;
            @file_put_contents($path, $sql);
        }
        return is_file($path) ? $name : null;
    } catch (Throwable $e) {
        error_log('backupCreateSafetySnapshot error: ' . $e->getMessage());
        return null;
    }
}

function backupExportJsonString(PDO $pdo): string
{
    $tables = backupListTables($pdo);
    $dump = [
        'meta' => [
            'format' => 'mirzabot-store-json-v1',
            'exported_at' => gmdate('c'),
            'tables' => count($tables),
        ],
        'tables' => [],
    ];
    foreach ($tables as $table) {
        $safeTable = str_replace('`', '``', $table);
        $dump['tables'][$table] = $pdo->query("SELECT * FROM `{$safeTable}`")->fetchAll(PDO::FETCH_ASSOC);
    }
    return json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

function backupSplitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if (($ch === '-' && $next === '-') || $ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                // Keep MySQL conditional comments /*! ... */
                $after = ($i + 2 < $len) ? $sql[$i + 2] : '';
                if ($after !== '!') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $escaped = ($i > 0 && $sql[$i - 1] === '\\' && !($i > 1 && $sql[$i - 2] === '\\'));
            if (!$escaped) {
                $inSingle = !$inSingle;
            }
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $escaped = ($i > 0 && $sql[$i - 1] === '\\' && !($i > 1 && $sql[$i - 2] === '\\'));
            if (!$escaped) {
                $inDouble = !$inDouble;
            }
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

function backupExecuteSql(PDO $pdo, string $sql, string $mode = 'merge'): array
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
    $statements = backupSplitSqlStatements($sql);
    $executed = 0;
    $skipped = 0;
    $errors = [];

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($statements as $stmt) {
            $upper = ltrim(strtoupper($stmt));
            if ($upper === '' || str_starts_with($upper, 'DELIMITER ') || str_starts_with($upper, 'USE ') || str_starts_with($upper, 'CREATE DATABASE')) {
                $skipped++;
                continue;
            }

            if ($mode === 'merge') {
                if (str_starts_with($upper, 'DROP TABLE') || str_starts_with($upper, 'TRUNCATE ')) {
                    $skipped++;
                    continue;
                }
                if (preg_match('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', $stmt)) {
                    $stmt = preg_replace('/^CREATE\s+TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $stmt, 1);
                }
                if (preg_match('/^INSERT\s+INTO\s+/i', $stmt)) {
                    $stmt = preg_replace('/^INSERT\s+INTO\s+/i', 'INSERT IGNORE INTO ', $stmt, 1);
                }
            }

            try {
                $pdo->exec($stmt);
                $executed++;
            } catch (Throwable $e) {
                if (count($errors) < 15) {
                    $errors[] = mb_substr($e->getMessage(), 0, 180);
                }
            }
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    return ['executed' => $executed, 'skipped' => $skipped, 'errors' => $errors];
}

function backupImportTableRows(PDO $pdo, string $table, array $rows, string $mode = 'merge'): array
{
    $existingTables = backupListTables($pdo);
    if (!in_array($table, $existingTables, true)) {
        return ['inserted' => 0, 'error' => "Table {$table} does not exist"];
    }
    if (empty($rows)) {
        return ['inserted' => 0, 'error' => null];
    }

    $safeTable = str_replace('`', '``', $table);
    $colsMeta = $pdo->query("SHOW COLUMNS FROM `{$safeTable}`")->fetchAll(PDO::FETCH_COLUMN);
    $validCols = array_flip($colsMeta);

    $verb = $mode === 'replace' ? 'REPLACE INTO' : 'INSERT IGNORE INTO';
    $inserted = 0;

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $filtered = [];
            foreach ($row as $k => $v) {
                if (isset($validCols[$k])) {
                    $filtered[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
                }
            }
            if (empty($filtered)) {
                continue;
            }
            $colList = implode(',', array_map(fn($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($filtered)));
            $placeholders = implode(',', array_fill(0, count($filtered), '?'));
            $stmt = $pdo->prepare("{$verb} `{$safeTable}` ({$colList}) VALUES ({$placeholders})");
            $stmt->execute(array_values($filtered));
            $inserted += $stmt->rowCount() > 0 ? 1 : 0;
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    return ['inserted' => $inserted, 'error' => null];
}

function backupImportJson(PDO $pdo, string $rawJson, string $mode = 'merge'): array
{
    $data = json_decode($rawJson, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Invalid JSON file'];
    }

    $tablesMap = [];
    if (isset($data['tables']) && is_array($data['tables'])) {
        $tablesMap = $data['tables'];
    } elseif (!array_is_list($data)) {
        // Associative map of tableName => rows
        foreach ($data as $k => $v) {
            if (is_array($v) && array_is_list($v)) {
                $tablesMap[$k] = $v;
            }
        }
    } else {
        // Flat array: auto-detect target table by column signature
        $first = $data[0] ?? [];
        if (is_array($first)) {
            if (isset($first['Balance']) || isset($first['step']) || isset($first['id_user'])) {
                $tablesMap['user'] = $data;
            } elseif (isset($first['item_data']) && isset($first['product_id'])) {
                $tablesMap['shop_stock_items'] = $data;
            } elseif (isset($first['product_type']) || (isset($first['name']) && isset($first['price']))) {
                $tablesMap['shop_products'] = $data;
            }
        }
    }

    if (empty($tablesMap)) {
        return ['ok' => false, 'error' => 'No recognized table arrays found in JSON'];
    }

    $totalRows = 0;
    $tablesDone = [];
    $errors = [];

    foreach ($tablesMap as $tbl => $rows) {
        if (!is_array($rows)) {
            continue;
        }
        $res = backupImportTableRows($pdo, (string) $tbl, $rows, $mode);
        if (!empty($res['error'])) {
            $errors[] = $res['error'];
        } else {
            $totalRows += (int) $res['inserted'];
            $tablesDone[] = $tbl . ' (' . $res['inserted'] . ')';
        }
    }

    return [
        'ok' => true,
        'format' => 'json',
        'executed' => $totalRows,
        'tables' => $tablesDone,
        'errors' => $errors,
    ];
}

function backupImportCsv(PDO $pdo, string $rawCsv, string $mode = 'merge'): array
{
    $lines = preg_split('/\r\n|\r|\n/', trim($rawCsv));
    if (count($lines) < 2) {
        return ['ok' => false, 'error' => 'CSV must contain a header row and at least one data row'];
    }
    $headers = array_map('trim', str_getcsv((string) array_shift($lines)));
    $rows = [];
    foreach ($lines as $line) {
        if (trim($line) === '') {
            continue;
        }
        $vals = str_getcsv($line);
        $row = [];
        foreach ($headers as $idx => $h) {
            if ($h !== '' && array_key_exists($idx, $vals)) {
                $row[$h] = $vals[$idx];
            }
        }
        if (!empty($row)) {
            $rows[] = $row;
        }
    }

    // Auto-detect destination table
    $headerSet = array_flip($headers);
    if (isset($headerSet['item_data']) && isset($headerSet['product_id'])) {
        $target = 'shop_stock_items';
    } elseif (isset($headerSet['category_id']) && isset($headerSet['name'])) {
        $target = 'shop_products';
    } elseif (isset($headerSet['id']) && (isset($headerSet['Balance']) || isset($headerSet['username']))) {
        $target = 'user';
    } elseif (isset($headerSet['name_product']) && isset($headerSet['price_product'])) {
        $target = 'product';
    } else {
        return ['ok' => false, 'error' => 'Could not auto-detect CSV target table from headers: ' . implode(', ', $headers)];
    }

    $res = backupImportTableRows($pdo, $target, $rows, $mode);
    if (!empty($res['error'])) {
        return ['ok' => false, 'error' => $res['error']];
    }
    return [
        'ok' => true,
        'format' => 'csv',
        'executed' => (int) $res['inserted'],
        'tables' => ["{$target} ({$res['inserted']})"],
        'errors' => [],
    ];
}

function backupIsDdBotSql(string $sql): bool
{
    return (bool) (
        preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?panel`?\s*\(/i', $sql)
        && (stripos($sql, 'state_parameter1') !== false || stripos($sql, 'server_name') !== false || stripos($sql, 'test_acc_count') !== false)
    );
}

function backupMapDdPanelType(string $ddType): string
{
    $map = [
        'marzban' => 'marzban',
        'marzneshin' => 'marzneshin',
        'pasarguard' => 'pasarguard',
        'guard' => 'guard',
        'guardv2' => 'guard',
        'sanaei' => 'x-ui_single',
        'sanaeiv3' => 'x-ui_single',
        'alireza' => 'x-ui_single',
        'sui' => 'x-ui_single',
        'hiddify' => 'hiddify',
        'rebecca' => 'rebecca',
        'mikrotik' => 'mikrotik',
        'wireguard' => 'WGDashboard',
    ];
    return $map[strtolower(trim($ddType))] ?? 'marzban';
}

function backupMigrateFromDdBotTables(PDO $pdo, string $prefix = '_dd_tmp_', ?string $sourceDb = null): array
{
    shopEnsureSchema($pdo);
    $pdo->exec("SET SESSION sql_mode = ''");

    $tbl = function (string $name) use ($prefix, $sourceDb): string {
        $full = $prefix . $name;
        return $sourceDb ? "`{$sourceDb}`.`{$full}`" : "`{$full}`";
    };

    $tableExists = function (string $name) use ($pdo, $prefix, $sourceDb): bool {
        $full = $prefix . $name;
        try {
            if ($sourceDb) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?");
                $st->execute([$sourceDb, $full]);
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
                $st->execute([$full]);
            }
            return (int) $st->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    };

    $stats = ['users' => 0, 'categories' => 0, 'panels' => 0, 'products' => 0, 'invoices' => 0, 'discounts' => 0, 'payments' => 0, 'shop_products' => 0, 'shop_stock' => 0];
    $panelIdToName = [];
    $serviceIdToConfig = [];
    $catIdToName = [];

    // 0. Product Categories -> category (preserve parent_id hierarchy)
    if ($tableExists('product_category')) {
        $cRows = $pdo->query("SELECT id, name, sort_order, parent_id FROM " . $tbl('product_category') . " ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $checkCat = $pdo->prepare("SELECT id FROM category WHERE remark = ? LIMIT 1");
        $insCat = $pdo->prepare("INSERT INTO category (remark, display_order, parent_id) VALUES (?, ?, 0)");
        $ddCatToLocalId = [];
        foreach ($cRows as $cr) {
            $cleanName = trim(strip_tags((string) ($cr['name'] ?? '')));
            if ($cleanName === '') {
                continue;
            }
            $catIdToName[(int) $cr['id']] = $cleanName;
            $checkCat->execute([$cleanName]);
            if ($existingCid = $checkCat->fetchColumn()) {
                $ddCatToLocalId[(int) $cr['id']] = (int) $existingCid;
                continue;
            }
            $insCat->execute([$cleanName, (int) ($cr['sort_order'] ?? 0)]);
            $ddCatToLocalId[(int) $cr['id']] = (int) $pdo->lastInsertId();
            $stats['categories']++;
        }
        $updParent = $pdo->prepare("UPDATE category SET parent_id = ? WHERE id = ? AND (parent_id IS NULL OR parent_id = 0)");
        foreach ($cRows as $cr) {
            $ddPid = (int) ($cr['parent_id'] ?? 0);
            $localId = $ddCatToLocalId[(int) $cr['id']] ?? 0;
            $localPid = $ddPid > 0 ? ($ddCatToLocalId[$ddPid] ?? 0) : 0;
            if ($localId > 0 && $localPid > 0 && $localPid !== $localId) {
                $updParent->execute([$localPid, $localId]);
            }
        }
    }

    // 1. Users
    if ($tableExists('user')) {
        $rows = $pdo->query("SELECT * FROM " . $tbl('user'))->fetchAll(PDO::FETCH_ASSOC);
        $ins = $pdo->prepare("
            INSERT INTO user (id, step, username, Balance, number, User_Status, lang, register, agent, limit_usertest, roll_Status, verify)
            VALUES (?, 'home', 'none', ?, ?, ?, 'fa', ?, 'f', 1, 0, 'none')
            ON DUPLICATE KEY UPDATE Balance = VALUES(Balance), number = IF(VALUES(number) != 'none' AND VALUES(number) != '', VALUES(number), number)
        ");
        foreach ($rows as $r) {
            $id = (string) ($r['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $bal = max(0, (int) floor((float) ($r['balance'] ?? $r['Balance'] ?? 0)));
            $phone = (string) (!empty($r['phone_number']) ? $r['phone_number'] : (!empty($r['number']) ? $r['number'] : 'none'));
            $stLower = strtolower((string) ($r['user_status'] ?? $r['User_Status'] ?? ''));
            $status = ($stLower === 'block' || $stLower === 'blocked') ? 'block' : 'Active';
            $regRaw = $r['created_at'] ?? $r['register'] ?? '';
            $reg = is_numeric($regRaw) ? (string) $regRaw : (!empty($regRaw) ? (string) (strtotime((string) $regRaw) ?: time()) : (string) time());
            $ins->execute([$id, $bal, $phone, $status, $reg]);
            $stats['users']++;
        }
    }

    // 2. Services (for mapping Guard/Marzneshin service_ids onto products)
    if ($tableExists('service')) {
        $sRows = $pdo->query("SELECT id, panel_id, name, service_config FROM " . $tbl('service'))->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sRows as $sr) {
            $cfg = json_decode((string) ($sr['service_config'] ?? ''), true);
            $ids = [];
            if (is_array($cfg) && !empty($cfg['service_ids']) && is_array($cfg['service_ids'])) {
                foreach (array_keys($cfg['service_ids']) as $sid) {
                    if (is_numeric($sid)) {
                        $ids[] = (int) $sid;
                    }
                }
            }
            $serviceIdToConfig[(int) $sr['id']] = [
                'name' => (string) ($sr['name'] ?? ''),
                'services' => $ids,
            ];
        }
    }

    // 3. Panels -> marzban_panel
    if ($tableExists('panel')) {
        $pRows = $pdo->query("SELECT * FROM " . $tbl('panel'))->fetchAll(PDO::FETCH_ASSOC);
        $checkPanel = $pdo->prepare("SELECT id FROM marzban_panel WHERE name_panel = ? LIMIT 1");
        $insPanel = $pdo->prepare("
            INSERT INTO marzban_panel
            (code_panel, name_panel, status, url_panel, username_panel, password_panel, agent, sublink, config, MethodUsername, TestAccount, conecton, linksubx, type, display_order)
            VALUES (?, ?, ?, ?, ?, ?, 'all', 'onsublink', 'offconfig', 'usernameSequential', 'ONTestAccount', ?, ?, ?, ?)
        ");
        foreach ($pRows as $pr) {
            $name = trim((string) ($pr['server_name'] ?? ('panel_' . $pr['id'])));
            $panelIdToName[(int) $pr['id']] = $name;
            $checkPanel->execute([$name]);
            if ($checkPanel->fetchColumn()) {
                continue;
            }
            $code = 'dd_' . bin2hex(random_bytes(4));
            $status = !empty($pr['panel_enabled']) ? 'active' : 'inactive';
            $url = rtrim((string) ($pr['server_url'] ?? ''), '/');
            $uname = (string) ($pr['server_username'] ?? '');
            $pass = (string) (!empty($pr['server_password']) ? $pr['server_password'] : ($pr['server_token'] ?? ''));
            $onHold = !empty($pr['create_acc_on_hold']) ? 'onconecton' : 'offconecton';
            $subOverride = (string) ($pr['subscription_url_override'] ?? '');
            $mType = backupMapDdPanelType((string) ($pr['type'] ?? 'marzban'));
            $order = (int) ($pr['sort_order'] ?? 0);
            $insPanel->execute([$code, $name, $status, $url, $uname, $pass, $onHold, $subOverride, $mType, $order]);
            $stats['panels']++;
        }
    }

    // 4. VPN Products -> product
    if ($tableExists('product')) {
        $prRows = $pdo->query("SELECT * FROM " . $tbl('product'))->fetchAll(PDO::FETCH_ASSOC);
        $checkProd = $pdo->prepare("SELECT id FROM product WHERE name_product = ? AND Location = ? LIMIT 1");
        $insProd = $pdo->prepare("
            INSERT INTO product
            (code_product, name_product, price_product, Volume_constraint, Location, Service_time, agent, data_limit_reset, inbounds, category, status_product, display_order, limit_ip)
            VALUES (?, ?, ?, ?, ?, ?, 'f', ?, ?, ?, ?, ?, ?)
        ");
        foreach ($prRows as $p) {
            $name = trim(strip_tags((string) ($p['product_name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $loc = $panelIdToName[(int) ($p['server_id'] ?? 0)] ?? '/all';
            $catLabel = $catIdToName[(int) ($p['product_category_id'] ?? 0)] ?? null;
            $checkProd->execute([$name, $loc]);
            if ($existingProdId = $checkProd->fetchColumn()) {
                if ($catLabel !== null) {
                    $pdo->prepare("UPDATE product SET category = ? WHERE id = ? AND (category IS NULL OR category = '')")->execute([$catLabel, $existingProdId]);
                }
                continue;
            }
            $code = 'ddp_' . (int) $p['id'] . '_' . bin2hex(random_bytes(2));
            $price = max(0, (int) round((float) ($p['product_price'] ?? 0)));
            $vol = max(0, (float) ($p['product_traffic'] ?? 0));
            $days = (int) ($p['product_expiry'] ?? 0);
            if (($p['product_expiry_unit'] ?? 'day') === 'hour' && $days > 0) {
                $days = max(1, (int) ceil($days / 24));
            }
            $reset = (string) ($p['data_limit_reset_strategy'] ?? 'no_reset');
            $svcCfg = $serviceIdToConfig[(int) ($p['service_id'] ?? 0)] ?? null;
            $inboundsJson = ($svcCfg && !empty($svcCfg['services']))
                ? json_encode(['services' => $svcCfg['services']], JSON_UNESCAPED_UNICODE)
                : null;
            $status = !empty($p['enabled']) ? 'active' : 'inactive';
            $order = (int) ($p['sort_order'] ?? 0);
            $limitIp = (int) ($p['limit_ip'] ?? 0);

            $insProd->execute([$code, $name, $price, $vol, $loc, $days, $reset, $inboundsJson, $catLabel, $status, $order, $limitIp]);
            $stats['products']++;
        }
    }

    // 4b. Gift / Discount Codes -> discount
    if ($tableExists('gift_code')) {
        $gRows = $pdo->query("SELECT gift_code, amount, `limit`, use_count FROM " . $tbl('gift_code'))->fetchAll(PDO::FETCH_ASSOC);
        $checkDisc = $pdo->prepare("SELECT id FROM discount WHERE code = ? LIMIT 1");
        $insDisc = $pdo->prepare("INSERT INTO discount (code, price, limituse, limitused) VALUES (?, ?, ?, ?)");
        foreach ($gRows as $gr) {
            $code = trim((string) ($gr['gift_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $checkDisc->execute([$code]);
            if ($checkDisc->fetchColumn()) {
                continue;
            }
            $insDisc->execute([
                $code,
                max(0, (int) round((float) ($gr['amount'] ?? 0))),
                max(1, (int) ($gr['limit'] ?: 100)),
                max(0, (int) ($gr['use_count'] ?? 0)),
            ]);
            $stats['discounts']++;
        }
    }

    // 4c. Payment / Transaction History -> payment_report
    foreach (['payment_report', 'payment', 'payments', 'transaction', 'transactions'] as $payTbl) {
        if (!$tableExists($payTbl)) {
            continue;
        }
        $pCols = $pdo->query("SHOW COLUMNS FROM " . $tbl($payTbl))->fetchAll(PDO::FETCH_COLUMN);
        $colSet = array_flip($pCols);
        $pRows = $pdo->query("SELECT * FROM " . $tbl($payTbl) . " ORDER BY id DESC LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
        $checkPay = $pdo->prepare("SELECT id FROM payment_report WHERE id_order = ? LIMIT 1");
        $insPay = $pdo->prepare("
            INSERT INTO payment_report (id_user, id_order, time, price, Payment_Method, payment_Status, dec_not_confirmed)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($pRows as $pr) {
            $uid = (string) ($pr['id_user'] ?? $pr['user_id'] ?? $pr['telegram_id'] ?? '');
            $price = (int) round((float) ($pr['price'] ?? $pr['amount'] ?? 0));
            if ($uid === '' || $price <= 0) {
                continue;
            }
            $ordId = (string) ($pr['id_order'] ?? $pr['order_id'] ?? $pr['track_id'] ?? ('DDP-' . ($pr['id'] ?? bin2hex(random_bytes(4)))));
            $checkPay->execute([$ordId]);
            if ($checkPay->fetchColumn()) {
                continue;
            }
            $rawTime = (string) ($pr['time'] ?? $pr['payment_time'] ?? $pr['created_at'] ?? date('Y/m/d H:i:s'));
            $method = (string) ($pr['Payment_Method'] ?? $pr['gw_type'] ?? $pr['gateway'] ?? $pr['method'] ?? 'imported');
            $rawStatus = strtolower((string) ($pr['payment_Status'] ?? $pr['payment_status'] ?? $pr['status'] ?? 'paid'));
            $status = in_array($rawStatus, ['paid', 'completed', 'success', 'confirmed', 'accepted', '1', 'true'], true) ? 'paid' : 'Unpaid';
            $ref = (string) ($pr['dec_not_confirmed'] ?? $pr['ref_id'] ?? $pr['authority'] ?? '');
            $insPay->execute([$uid, $ordId, $rawTime, $price, $method, $status, $ref]);
            $stats['payments']++;
        }
        break;
    }

    // 4d. Active VPN Subscriptions & Orders -> invoice
    if ($tableExists('subscription') || $tableExists('invoice')) {
        $latestInvBySub = [];
        $latestInvByUser = [];
        if ($tableExists('invoice')) {
            $iRows = $pdo->query("SELECT * FROM " . $tbl('invoice') . " ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($iRows as $ir) {
                $sid = (int) ($ir['subscription_id'] ?? 0);
                $un = trim((string) ($ir['username'] ?? ''));
                if ($sid > 0) {
                    $latestInvBySub[$sid] = $ir;
                }
                if ($un !== '') {
                    $latestInvByUser[$un] = $ir;
                }
            }
        }

        $checkInv = $pdo->prepare("SELECT id_invoice FROM invoice WHERE username = ? AND Service_location = ? LIMIT 1");
        $insInv = $pdo->prepare("
            INSERT INTO invoice
            (id_invoice, id_user, username, Service_location, time_sell, name_product, price_product, Volume, Service_time, uuid, note, Status, payable_amount, discount_code, sales_channel)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'bot')
        ");

        if ($tableExists('subscription')) {
            $subRows = $pdo->query("SELECT * FROM " . $tbl('subscription') . " ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($subRows as $sr) {
                $uname = trim((string) ($sr['username'] ?? ''));
                $uid = (string) ($sr['user_id'] ?? '');
                if ($uname === '' || $uid === '') {
                    continue;
                }
                $invMeta = $latestInvBySub[(int) $sr['id']] ?? $latestInvByUser[$uname] ?? [];
                $loc = trim((string) ($invMeta['server_name'] ?? ''));
                if ($loc === '') {
                    $loc = $panelIdToName[(int) ($sr['server_id'] ?? 0)] ?? 'main';
                }
                $checkInv->execute([$uname, $loc]);
                if ($checkInv->fetchColumn()) {
                    continue;
                }
                $idInv = 'DD' . (int) $sr['id'] . '_' . substr(md5($uname . ':' . $loc), 0, 6);
                $rawDate = $sr['insert_date'] ?? ($invMeta['creation_date'] ?? '');
                $timeSell = is_numeric($rawDate) ? (string) $rawDate : (!empty($rawDate) ? (string) (strtotime((string) $rawDate) ?: time()) : (string) time());
                $prodName = trim((string) ($invMeta['product_name'] ?? (!empty($sr['is_test']) ? 'اکانت تست' : 'سرویس انتقال‌یافته')));
                $price = max(0, (int) round((float) ($invMeta['product_price'] ?? $invMeta['total_amount'] ?? 0)));
                $vol = max(0, (float) ($invMeta['product_traffic'] ?? 0));
                $days = (int) ($invMeta['product_expiry'] ?? 0);
                if (($invMeta['product_expiry_unit'] ?? 'day') === 'hour' && $days > 0) {
                    $days = max(1, (int) ceil($days / 24));
                }
                $uuid = (string) ($sr['uuid'] ?? '');
                $note = (string) ($sr['account_note'] ?? '');
                $st = !empty($sr['delete_requested']) ? 'disabled' : 'active';
                $payable = max(0, (int) round((float) ($invMeta['payable_amount'] ?? $price)));
                $disc = (string) ($invMeta['gift_code'] ?? '');
                $insInv->execute([$idInv, $uid, $uname, $loc, $timeSell, $prodName, (string) $price, (string) $vol, (string) $days, $uuid, $note, $st, (string) $payable, $disc]);
                $stats['invoices']++;
            }
        }
    }

    // 5. Custom Digital Products & Stock -> shop_categories, shop_products, shop_stock_items
    if ($tableExists('custom_product')) {
        $cpRows = $pdo->query("SELECT * FROM " . $tbl('custom_product'))->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($cpRows)) {
            $catName = 'محصولات دیجیتال (ایمپورت‌شده)';
            $catStmt = $pdo->prepare("SELECT id FROM shop_categories WHERE name = ? LIMIT 1");
            $catStmt->execute([$catName]);
            $catId = (int) $catStmt->fetchColumn();
            if ($catId <= 0) {
                $pdo->prepare("INSERT INTO shop_categories (name, description, is_active) VALUES (?, 'Imported from external backup', 1)")->execute([$catName]);
                $catId = (int) $pdo->lastInsertId();
            }

            $cpMap = [];
            $checkShopProd = $pdo->prepare("SELECT id FROM shop_products WHERE name = ? AND category_id = ? LIMIT 1");
            $insShopProd = $pdo->prepare("
                INSERT INTO shop_products (category_id, name, description, product_type, price, is_active)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($cpRows as $cp) {
                $name = trim((string) ($cp['product_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $checkShopProd->execute([$name, $catId]);
                $existingId = (int) $checkShopProd->fetchColumn();
                if ($existingId > 0) {
                    $cpMap[(int) $cp['id']] = $existingId;
                    continue;
                }
                $type = (($cp['product_type'] ?? 'stock') === 'manual') ? 'manual' : 'stock';
                $price = max(0, (int) round((float) ($cp['product_price'] ?? 0)));
                $desc = trim((string) ($cp['description'] ?? ''));
                $active = !empty($cp['enabled']) ? 1 : 0;
                $insShopProd->execute([$catId, $name, $desc, $type, $price, $active]);
                $cpMap[(int) $cp['id']] = (int) $pdo->lastInsertId();
                $stats['shop_products']++;
            }

            if ($tableExists('custom_product_stock') && !empty($cpMap)) {
                $stRows = $pdo->query("SELECT custom_product_id, serial_code, is_used FROM " . $tbl('custom_product_stock') . " WHERE is_used = 0")->fetchAll(PDO::FETCH_ASSOC);
                $insStock = $pdo->prepare("INSERT INTO shop_stock_items (product_id, item_data, is_sold) VALUES (?, ?, 0)");
                foreach ($stRows as $st) {
                    $targetPid = $cpMap[(int) ($st['custom_product_id'] ?? 0)] ?? 0;
                    $code = trim((string) ($st['serial_code'] ?? ''));
                    if ($targetPid > 0 && $code !== '') {
                        $insStock->execute([$targetPid, $code]);
                        $stats['shop_stock']++;
                    }
                }
            }
        }
    }

    return $stats;
}

function backupImportDdBotSql(PDO $pdo, string $sql): array
{
    $prefix = '_dd_tmp_';
    $wanted = ['user', 'product_category', 'panel', 'product', 'service', 'subscription', 'invoice', 'gift_code', 'payment_report', 'payment', 'payments', 'transaction', 'transactions', 'custom_product', 'custom_product_stock'];
    $statements = backupSplitSqlStatements(preg_replace('/^\xEF\xBB\xBF/', '', $sql));
    $errors = [];

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec("SET SESSION sql_mode = ''");
    try {
        foreach ($wanted as $w) {
            $pdo->exec("DROP TABLE IF EXISTS `{$prefix}{$w}`");
        }

        foreach ($statements as $stmt) {
            // Only execute CREATE TABLE and INSERT INTO for the 6 relevant DD Bot tables, redirected to _dd_tmp_*
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) {
                $t = strtolower($m[1]);
                if (!in_array($t, $wanted, true)) {
                    continue;
                }
                $rewritten = preg_replace('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?' . preg_quote($m[1], '/') . '`?/i', "CREATE TABLE `{$prefix}{$t}`", $stmt, 1);
                // Strip FOREIGN KEY constraint lines cleanly (handles multi-clause ON DELETE / ON UPDATE)
                $rewritten = preg_replace('/,?\s*\r?\n\s*CONSTRAINT\s+[^\r\n]*FOREIGN\s+KEY[^\r\n]*/i', '', $rewritten);
                $rewritten = preg_replace('/,\s*(\r?\n\s*\))/', '$1', $rewritten);
                try {
                    $pdo->exec($rewritten);
                } catch (Throwable $e) {
                    $errors[] = "CREATE {$t}: " . mb_substr($e->getMessage(), 0, 140);
                }
            } elseif (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) {
                $t = strtolower($m[1]);
                if (!in_array($t, $wanted, true)) {
                    continue;
                }
                $rewritten = preg_replace('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?' . preg_quote($m[1], '/') . '`?/i', "INSERT IGNORE INTO `{$prefix}{$t}`", $stmt, 1);
                try {
                    $pdo->exec($rewritten);
                } catch (Throwable $e) {
                    if (count($errors) < 10) {
                        $errors[] = "INSERT {$t}: " . mb_substr($e->getMessage(), 0, 140);
                    }
                }
            }
        }

        $stats = backupMigrateFromDdBotTables($pdo, $prefix, null);
    } finally {
        foreach ($wanted as $w) {
            try {
                $pdo->exec("DROP TABLE IF EXISTS `{$prefix}{$w}`");
            } catch (Throwable $e) {
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    $total = array_sum($stats);
    return [
        'executed' => $total,
        'skipped' => 0,
        'errors' => $errors,
        'summary' => sprintf(
            'DD Bot Auto-Converted: %d users, %d categories, %d panels, %d VPN products, %d subscriptions/invoices, %d discounts, %d payments, %d shop products, %d stock items',
            $stats['users'],
            $stats['categories'],
            $stats['panels'],
            $stats['products'],
            $stats['invoices'],
            $stats['discounts'],
            $stats['payments'],
            $stats['shop_products'],
            $stats['shop_stock']
        ),
    ];
}

function backupRunSchemaUpgrade(PDO $pdo): void
{
    try {
        shopEnsureSchema($pdo);
        if (is_file(__DIR__ . '/../db/Schema.php')) {
            require_once __DIR__ . '/../db/Schema.php';
            if (class_exists('Schema') && method_exists('Schema', 'sync')) {
                Schema::sync($pdo);
            }
        }
    } catch (Throwable $e) {
        error_log('backupRunSchemaUpgrade warning: ' . $e->getMessage());
    }
}

function backupImportFile(PDO $pdo, string $filePath, string $originalName, string $mode = 'merge', bool $preserveAdmins = true, string $zipPassword = ''): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return ['ok' => false, 'error' => 'Backup file is not readable'];
    }

    $mode = ($mode === 'replace') ? 'replace' : 'merge';

    // Ensure latest schema columns (e.g. product.limit_ip, payment_report.delivery_status) exist BEFORE importing
    backupRunSchemaUpgrade($pdo);

    // Capture current admins if preserveAdmins is requested
    $savedAdmins = [];
    if ($preserveAdmins) {
        try {
            $savedAdmins = $pdo->query("SELECT * FROM admin")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $savedAdmins = [];
        }
    }

    // Create automatic safety snapshot before any modification
    $snapshot = backupCreateSafetySnapshot($pdo, 'pre_import');

    $lowerName = strtolower($originalName);
    $summary = ['ok' => true, 'snapshot' => $snapshot, 'files' => [], 'executed' => 0, 'skipped' => 0, 'errors' => []];

    $processSinglePayload = function (string $name, string $content) use ($pdo, $mode, &$summary): void {
        $lname = strtolower($name);
        $trimmed = ltrim($content);

        if (str_ends_with($lname, '.json') || str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $res = backupImportJson($pdo, $content, $mode);
            if (empty($res['ok'])) {
                $summary['errors'][] = "{$name}: " . ($res['error'] ?? 'JSON error');
            } else {
                $summary['files'][] = "{$name} (JSON: " . implode(', ', $res['tables'] ?? []) . ")";
                $summary['executed'] += (int) ($res['executed'] ?? 0);
                $summary['errors'] = array_merge($summary['errors'], $res['errors'] ?? []);
            }
            return;
        }

        if (str_ends_with($lname, '.csv')) {
            $res = backupImportCsv($pdo, $content, $mode);
            if (empty($res['ok'])) {
                $summary['errors'][] = "{$name}: " . ($res['error'] ?? 'CSV error');
            } else {
                $summary['files'][] = "{$name} (CSV: " . implode(', ', $res['tables'] ?? []) . ")";
                $summary['executed'] += (int) ($res['executed'] ?? 0);
            }
            return;
        }

        // Auto-detect DD Bot SQL backup and convert cleanly without breaking MirzaBot schema
        if (backupIsDdBotSql($content)) {
            $res = backupImportDdBotSql($pdo, $content);
            $summary['files'][] = "{$name} ({$res['summary']})";
            $summary['executed'] += (int) $res['executed'];
            $summary['errors'] = array_merge($summary['errors'], $res['errors']);
            return;
        }

        // Default: treat .sql / .txt as standard MirzaBot SQL dump
        $res = backupExecuteSql($pdo, $content, $mode);
        $summary['files'][] = "{$name} (SQL: {$res['executed']} statements)";
        $summary['executed'] += (int) $res['executed'];
        $summary['skipped'] += (int) $res['skipped'];
        $summary['errors'] = array_merge($summary['errors'], $res['errors']);
    };

    if (str_ends_with($lowerName, '.zip')) {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'PHP ZipArchive extension is not enabled'];
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return ['ok' => false, 'error' => 'Unable to open ZIP archive'];
        }
        if ($zipPassword !== '') {
            $zip->setPassword($zipPassword);
        }
        $encryptedSkipped = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (!$entryName || str_ends_with($entryName, '/') || str_contains($entryName, '..') || str_contains($entryName, '__MACOSX')) {
                continue;
            }
            $ext = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['sql', 'json', 'csv', 'gz', 'txt'], true)) {
                continue;
            }
            $stat = $zip->statIndex($i);
            $isEncrypted = is_array($stat) && !empty($stat['encryption_method']);
            $data = @$zip->getFromIndex($i);
            if ($data === false) {
                if ($isEncrypted) {
                    $encryptedSkipped = true;
                }
                continue;
            }
            if ($ext === 'gz' && function_exists('gzdecode')) {
                $decoded = @gzdecode($data);
                if ($decoded !== false) {
                    $data = $decoded;
                    $entryName = preg_replace('/\.gz$/i', '', $entryName);
                }
            }
            $processSinglePayload(basename($entryName), $data);
        }
        $zip->close();
        if ($encryptedSkipped && empty($summary['files'])) {
            return [
                'ok' => false,
                'error' => $zipPassword === ''
                    ? 'این فایل ZIP رمزدار است! لطفاً رمز فایل ZIP را وارد کنید (ZIP archive is password-protected).'
                    : 'رمز فایل ZIP اشتباه است (Invalid ZIP password).',
            ];
        }
    } elseif (str_ends_with($lowerName, '.gz')) {
        $raw = @file_get_contents($filePath);
        $decoded = ($raw !== false && function_exists('gzdecode')) ? @gzdecode($raw) : false;
        if ($decoded === false) {
            return ['ok' => false, 'error' => 'Failed to decompress .gz archive'];
        }
        $innerName = preg_replace('/\.gz$/i', '', $originalName);
        $processSinglePayload($innerName, $decoded);
    } else {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Failed to read backup file'];
        }
        $processSinglePayload($originalName, $raw);
    }

    // Upgrade schema so older backups seamlessly support all latest columns & shop tables
    backupRunSchemaUpgrade($pdo);

    // Restore current admin accounts if preserveAdmins was enabled
    if ($preserveAdmins && !empty($savedAdmins)) {
        try {
            backupImportTableRows($pdo, 'admin', $savedAdmins, 'replace');
        } catch (Throwable $e) {
            error_log('preserveAdmins restore warning: ' . $e->getMessage());
        }
    }

    if (empty($summary['files'])) {
        $summary['ok'] = false;
        $summary['error'] = !empty($summary['errors']) ? $summary['errors'][0] : 'No supported backup data (.sql, .sql.gz, .zip, .json, .csv) found inside file';
    }

    return $summary;
}
