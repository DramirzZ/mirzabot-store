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

        // Default: treat .sql / .txt as SQL dump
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
