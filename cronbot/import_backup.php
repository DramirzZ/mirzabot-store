<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI access only\n");
}

if ($argc < 2) {
    fwrite(STDERR, "Usage: php cronbot/import_backup.php <backup_file_path> [merge|replace] [--no-preserve-admin]\n");
    exit(1);
}

$filePath = $argv[1];
$mode = ($argv[2] ?? 'merge') === 'replace' ? 'replace' : 'merge';
$preserveAdmins = !in_array('--no-preserve-admin', $argv, true);
$zipPassword = '';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--password=')) {
        $zipPassword = substr($arg, 11);
    }
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../shop/backup_importer.php';

$result = backupImportFile($pdo, $filePath, basename($filePath), $mode, $preserveAdmins, $zipPassword);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit(!empty($result['ok']) ? 0 : 1);
