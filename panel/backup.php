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
        $fname = 'mirzabot_backup_' . date('Ymd_His') . (function_exists('gzencode') ? '.sql.gz' : '.sql');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo function_exists('gzencode') ? gzencode($sql, 6) : $sql;
        exit;
    }
    if ($kind === 'json') {
        $json = backupExportJsonString($pdo);
        $fname = 'mirzabot_backup_' . date('Ymd_His') . '.json';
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

$pageTitle = $panelLang === 'fa' ? 'بکاپ و بازیابی جامع' : 'Universal Backup & Restore';
$pageLede = $panelLang === 'fa'
    ? 'دریافت بکاپ کامل و ایمپورت انواع فایل‌های بکاپ (.sql, .sql.gz, .zip, .json, .csv) با اسنپ‌شات امنیتی خودکار'
    : 'Export full backups or import any backup format (.sql, .sql.gz, .zip, .json, .csv) with automatic pre-import safety snapshot.';
$activeNav = 'backup';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="two-col fade-up">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $panelLang === 'fa' ? '📥 ایمپورت هر نوع بکاپ' : '📥 Import Any Backup' ?></div>
                <div class="card-subtitle">.sql · .sql.gz · .zip · .json · .csv · .txt</div>
            </div>
        </div>
        <div class="card-body">
            <form method="POST" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:14px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="import_backup">

                <div class="field">
                    <label><?= $panelLang === 'fa' ? 'فایل بکاپ (حداکثر ۶۴ مگابایت)' : 'Backup File (Max 64MB)' ?></label>
                    <input type="file" name="backup_file" class="input" accept=".sql,.gz,.zip,.json,.csv,.txt" required>
                </div>

                <div class="field">
                    <label><?= $panelLang === 'fa' ? 'حالت ایمپورت' : 'Import Mode' ?></label>
                    <select name="mode" class="select">
                        <option value="merge"><?= $panelLang === 'fa' ? 'ادغام امن (Safe Merge — بدون حذف داده‌های فعلی)' : 'Safe Merge (Keep existing data, add missing rows)' ?></option>
                        <option value="replace"><?= $panelLang === 'fa' ? 'جایگزینی کامل (Full Restore — بازگردانی کامل جداول)' : 'Full Restore (Replace tables & rows from backup)' ?></option>
                    </select>
                </div>

                <div class="field">
                    <label><?= $panelLang === 'fa' ? 'رمز فایل ZIP (اختیاری — فقط برای بکاپ‌های رمزدار)' : 'ZIP Password (optional — for encrypted .zip backups)' ?></label>
                    <input type="password" name="zip_password" class="input" placeholder="••••••••" autocomplete="off">
                </div>

                <label style="display:flex;align-items:center;gap:8px;font-size:.82rem;color:var(--text2);cursor:pointer">
                    <input type="checkbox" name="preserve_admin" value="1" checked>
                    <span><?= $panelLang === 'fa' ? 'حفظ نام کاربری و رمز ادمین فعلی پس از ایمپورت' : 'Preserve current web admin credentials after import' ?></span>
                </label>

                <button type="submit" class="btn btn-primary" style="justify-content:center">
                    <?= $panelLang === 'fa' ? '⚡ شروع ایمپورت و ارتقای خودکار دیتابیس' : '⚡ Import & Auto-Upgrade Schema' ?>
                </button>
            </form>

            <?php if (is_array($importResult)): ?>
                <div style="margin-top:18px;padding:14px;border-radius:10px;background:var(--sf2);border:1px solid var(--bd);font-size:.82rem">
                    <div style="font-weight:700;margin-bottom:8px;color:var(--text)">
                        <?= $panelLang === 'fa' ? 'گزارش عملیات ایمپورت:' : 'Import Summary:' ?>
                    </div>
                    <?php if (!empty($importResult['snapshot'])): ?>
                        <div style="color:var(--ok);margin-bottom:6px">🛡 Snapshot: <code><?= htmlspecialchars($importResult['snapshot']) ?></code></div>
                    <?php endif; ?>
                    <?php foreach ($importResult['files'] ?? [] as $finfo): ?>
                        <div>• <?= htmlspecialchars($finfo) ?></div>
                    <?php endforeach; ?>
                    <?php if (!empty($importResult['errors'])): ?>
                        <div style="margin-top:8px;color:var(--warn)">
                            ⚠️ <?= count($importResult['errors']) ?> warnings:<br>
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
                <div class="card-title"><?= $panelLang === 'fa' ? '📤 دریافت بکاپ کامل و اسنپ‌شات‌ها' : '📤 Export Backup & Safety Snapshots' ?></div>
                <div class="card-subtitle"><?= $panelLang === 'fa' ? 'شامل کل جداول VPN و فروشگاه' : 'Includes all VPN & Digital Shop tables' ?></div>
            </div>
        </div>
        <div class="card-body">
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">
                <a class="btn btn-primary" href="?download=sql&_csrf=<?= csrf_token() ?>">
                    <?= $panelLang === 'fa' ? '⬇️ دانلود بکاپ کامل SQL (.sql.gz)' : '⬇️ Download SQL (.sql.gz)' ?>
                </a>
                <a class="btn btn-ghost" href="?download=json&_csrf=<?= csrf_token() ?>">
                    <?= $panelLang === 'fa' ? '⬇️ دانلود بکاپ JSON' : '⬇️ Download JSON' ?>
                </a>
            </div>

            <div style="font-size:.76rem;font-weight:700;color:var(--mute);margin-bottom:10px">
                <?= $panelLang === 'fa' ? 'اسنپ‌شات‌های خودکار اخیر (storage/backups):' : 'Recent Automatic Snapshots:' ?>
            </div>
            <?php if (empty($snapshots)): ?>
                <div style="font-size:.82rem;color:var(--dim)"><?= $panelLang === 'fa' ? 'هنوز اسنپ‌شاتی ذخیره نشده است.' : 'No snapshots saved yet.' ?></div>
            <?php else: ?>
                <div class="kv-list">
                    <?php foreach ($snapshots as $snap): ?>
                        <div class="kv">
                            <span class="kv-key cm"><?= htmlspecialchars($snap['name']) ?></span>
                            <span class="kv-val">
                                <small style="color:var(--dim);margin-inline-end:8px"><?= number_format($snap['size'] / 1024, 1) ?> KB</small>
                                <a class="btn-link" href="?download=snapshot&file=<?= urlencode($snap['name']) ?>&_csrf=<?= csrf_token() ?>">⬇️</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
