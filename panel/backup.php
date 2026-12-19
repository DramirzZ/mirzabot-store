<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/backup_importer.php';
require_auth();

// Export download handlers
if (isset($_GET['download'])) {
    csrf_check_get();
    $kind = (string) $_GET['download'];
    if ($kind === 'sql') {
        $sql = backupExportSqlString($pdo);
        $fname = 'bot_backup_' . date('Ymd_His') . (function_exists('gzencode') ? '.sql.gz' : '.sql');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo function_exists('gzencode') ? gzencode($sql, 6) : $sql;
        exit;
    }
    if ($kind === 'json') {
        $json = backupExportJsonString($pdo);
        $fname = 'bot_backup_' . date('Ymd_His') . '.json';
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo $json;
        exit;
    }
    if ($kind === 'snapshot' && !empty($_GET['file'])) {
        $safe = basename((string) $_GET['file']);
        $path = backupStorageDir() . '/' . $safe;
        if (preg_match('/^[a-zA-Z0-9._-]+\.(sql|sql\.gz|json)$/', $safe) && is_file($path)) {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $safe . '"');
            readfile($path);
            exit;
        }
        http_response_code(404);
        exit('Not found');
    }
}

$importResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_backup') {
    csrf_check_post();
    $mode = ($_POST['mode'] ?? 'merge') === 'replace' ? 'replace' : 'merge';
    $preserveAdmin = !empty($_POST['preserve_admin']);
    $zipPassword = trim((string) ($_POST['zip_password'] ?? ''));

    if (empty($_FILES['backup_file']['tmp_name']) || ($_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash('error', 'فایل بکاپ ارسال نشد یا خطا در آپلود رخ داد.');
    } elseif ((int) ($_FILES['backup_file']['size'] ?? 0) > 64 * 1024 * 1024) {
        flash('error', 'حداکثر حجم آپلود از پنل وب ۶۴ مگابایت است. برای فایل‌های بزرگ‌تر از دستور CLI استفاده کنید.');
    } else {
        $importResult = backupImportFile(
            $pdo,
            (string) $_FILES['backup_file']['tmp_name'],
            (string) ($_FILES['backup_file']['name'] ?? 'backup.sql'),
            $mode,
            $preserveAdmin,
            $zipPassword
        );
        if (!empty($importResult['ok'])) {
            flash('success', 'ایمپورت بکاپ با موفقیت انجام شد (' . (int) $importResult['executed'] . ' عملیات). اسنپ‌شات امنیتی قبل از ایمپورت ذخیره شد.');
        } else {
            flash('error', 'خطا در ایمپورت بکاپ: ' . ($importResult['error'] ?? 'نامشخص'));
        }
    }
}

$snapshots = [];
$dir = backupStorageDir();
foreach (glob($dir . '/*.{sql,gz,json}', GLOB_BRACE) ?: [] as $fp) {
    $snapshots[] = [
        'name' => basename($fp),
        'size' => filesize($fp),
        'time' => filemtime($fp),
    ];
}
usort($snapshots, fn($a, $b) => $b['time'] <=> $a['time']);
$snapshots = array_slice($snapshots, 0, 15);

$pageTitle = panelShopT('bk_title');
$pageLede = panelShopT('bk_lede');
$activeNav = 'backup';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="two-col">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title"><?= htmlspecialchars(panelShopT('bk_import_title'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="card-subtitle">.sql · .sql.gz · .zip · .json · .csv · .txt</div>
            </div>
        </div>
        <div class="card-body">
            <form method="POST" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:14px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="import_backup">

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('bk_file_lbl'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="file" name="backup_file" class="input" accept=".sql,.gz,.zip,.json,.csv,.txt" required>
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('bk_mode_lbl'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="mode" class="select">
                        <option value="merge"><?= htmlspecialchars(panelShopT('bk_mode_merge'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="replace"><?= htmlspecialchars(panelShopT('bk_mode_replace'), ENT_QUOTES, 'UTF-8') ?></option>
                    </select>
                </div>

                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('bk_zip_pw'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="password" name="zip_password" class="input" placeholder="••••••••" autocomplete="off">
                </div>

                <label class="sw-row">
                    <span class="sw-title"><?= htmlspecialchars(panelShopT('bk_keep_admin'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="sw-ctrl">
                        <input type="checkbox" name="preserve_admin" value="1" checked>
                        <span class="sw-track"></span>
                    </span>
                </label>

                <button type="submit" class="btn btn-primary" style="justify-content:center">
                    <?= htmlspecialchars(panelShopT('bk_import_btn'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </form>

            <?php if (is_array($importResult)): ?>
                <div style="margin-top:18px;padding:14px;border-radius:10px;background:var(--sf2);border:1px solid var(--bd);font-size:.82rem">
                    <div style="font-weight:700;margin-bottom:8px;color:var(--text)">Import Summary:</div>
                    <?php if (!empty($importResult['snapshot'])): ?>
                        <div style="color:var(--ok);margin-bottom:6px">Snapshot: <code><?= htmlspecialchars($importResult['snapshot']) ?></code></div>
                    <?php endif; ?>
                    <?php foreach ($importResult['files'] ?? [] as $finfo): ?>
                        <div>• <?= htmlspecialchars($finfo) ?></div>
                    <?php endforeach; ?>
                    <?php if (!empty($importResult['errors'])): ?>
                        <div style="margin-top:8px;color:var(--warn)">
                            <?= count($importResult['errors']) ?> warnings:<br>
                            <small><?= htmlspecialchars(implode(' | ', array_slice($importResult['errors'], 0, 5))) ?></small>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title"><?= htmlspecialchars(panelShopT('bk_export_title'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="card-subtitle"><?= htmlspecialchars(panelShopT('bk_export_sub'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
        <div class="card-body">
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">
                <a class="btn btn-primary" href="?download=sql&_csrf=<?= csrf_token() ?>">
                    <?= htmlspecialchars(panelShopT('bk_dl_sql'), ENT_QUOTES, 'UTF-8') ?>
                </a>
                <a class="btn btn-ghost" href="?download=json&_csrf=<?= csrf_token() ?>">
                    <?= htmlspecialchars(panelShopT('bk_dl_json'), ENT_QUOTES, 'UTF-8') ?>
                </a>
            </div>

            <div style="font-size:.76rem;font-weight:700;color:var(--mute);margin-bottom:10px">
                <?= htmlspecialchars(panelShopT('bk_snaps_lbl'), ENT_QUOTES, 'UTF-8') ?>
            </div>
            <?php if (empty($snapshots)): ?>
                <div style="font-size:.82rem;color:var(--dim)"><?= htmlspecialchars(panelShopT('bk_no_snaps'), ENT_QUOTES, 'UTF-8') ?></div>
            <?php else: ?>
                <div class="kv-list">
                    <?php foreach ($snapshots as $snap): ?>
                        <div class="kv">
                            <span class="kv-key cm"><?= htmlspecialchars($snap['name']) ?></span>
                            <span class="kv-val">
                                <small style="color:var(--dim);margin-inline-end:8px"><?= number_format($snap['size'] / 1024, 1) ?> KB</small>
                                <a class="btn-link" href="?download=snapshot&file=<?= urlencode($snap['name']) ?>&_csrf=<?= csrf_token() ?>">⬇</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
