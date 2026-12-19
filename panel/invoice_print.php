<?php
require_once __DIR__ . '/inc/config.php';
require_auth();

$type = (string) ($_GET['type'] ?? 'vpn');
$id = trim((string) ($_GET['id'] ?? ''));
$isRtl = in_array($panelLang, ['fa', 'ar'], true);

$doc = null;
if ($type === 'payment' && $id !== '') {
    $row = db_fetch($pdo, "SELECT * FROM payment_report WHERE id_order = ? LIMIT 1", [$id]);
    if ($row) {
        $doc = [
            'kind'    => ($row['payment_Status'] ?? '') === 'paid' ? 'FINAL INVOICE' : 'PROFORMA INVOICE',
            'ref'     => (string) $row['id_order'],
            'user_id' => (string) $row['id_user'],
            'date'    => (string) $row['time'],
            'status'  => (string) $row['payment_Status'],
            'item'    => 'Wallet / Payment (' . (string) $row['Payment_Method'] . ')',
            'amount'  => (int) $row['price'],
        ];
    }
} elseif ($id !== '') {
    $row = db_fetch($pdo, "SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1", [$id]);
    if ($row) {
        $doc = [
            'kind'    => in_array($row['Status'] ?? '', ['active', 'end_of_time', 'end_of_volume', 'sendedwarn'], true) ? 'FINAL INVOICE' : 'PROFORMA INVOICE',
            'ref'     => (string) $row['id_invoice'],
            'user_id' => (string) $row['id_user'],
            'date'    => is_numeric($row['time_sell'] ?? '') ? date('Y-m-d H:i', (int) $row['time_sell']) : (string) ($row['time_sell'] ?? ''),
            'status'  => (string) ($row['Status'] ?? ''),
            'item'    => (string) ($row['name_product'] ?? '') . ' · ' . (string) ($row['username'] ?? '') . ' (' . (string) ($row['Service_location'] ?? '') . ')',
            'amount'  => (int) ($row['price_product'] ?? 0),
        ];
    }
}

if (!$doc) {
    http_response_code(404);
    echo 'Invoice not found.';
    exit;
}
?><!DOCTYPE html>
<html lang="<?= htmlspecialchars($panelLang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= htmlspecialchars(panelShopT('inv_print_title'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($doc['ref'], ENT_QUOTES, 'UTF-8') ?></title>
<style>
@font-face{font-family:'VazirmatnLocal';src:url('fonts/Vazirmatn-Regular.woff2') format('woff2');font-weight:400;font-display:swap}
@font-face{font-family:'VazirmatnLocal';src:url('fonts/Vazirmatn-ExtraBold.woff2') format('woff2');font-weight:700 800;font-display:swap}
body{margin:0;padding:28px 16px;background:#F7F8FA;color:#0F172A;font-family:'VazirmatnLocal',system-ui,-apple-system,sans-serif;line-height:1.6}
.sheet{max-width:720px;margin:0 auto;background:#FFF;border:1px solid #E2E8F0;border-radius:14px;padding:30px}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;padding-bottom:18px;border-bottom:2px solid #0F172A;margin-bottom:20px}
.brand{font-size:1.15rem;font-weight:800}
.badge{display:inline-block;padding:4px 10px;border-radius:6px;background:#FEE2E2;color:#BE123C;font-weight:700;font-size:.76rem}
.mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace}
table{width:100%;border-collapse:collapse;margin:18px 0}
th,td{padding:11px 10px;border-bottom:1px solid #E2E8F0;text-align:start;font-size:.88rem}
th{background:#F8FAFC;color:#475569;font-size:.78rem}
.total{text-align:end;font-size:1.15rem;font-weight:800;margin-top:14px}
.actions{max-width:720px;margin:0 auto 14px;display:flex;justify-content:flex-end;gap:8px}
.btn{padding:8px 16px;border-radius:8px;border:1px solid #CBD5E1;background:#0F172A;color:#FFF;font-family:inherit;font-size:.82rem;font-weight:600;cursor:pointer}
@media print{.actions{display:none}body{background:#FFF;padding:0}.sheet{border:0;border-radius:0;padding:0}}
</style>
</head>
<body>
<div class="actions">
  <button type="button" class="btn" onclick="window.print()"><?= htmlspecialchars(panelShopT('inv_print_btn'), ENT_QUOTES, 'UTF-8') ?></button>
</div>
<div class="sheet">
  <div class="head">
    <div>
      <div class="brand"><?= htmlspecialchars(panelShopT('brand_title'), ENT_QUOTES, 'UTF-8') ?></div>
      <div style="font-size:.82rem;color:#64748B"><?= htmlspecialchars(panelShopT('inv_print_title'), ENT_QUOTES, 'UTF-8') ?></div>
    </div>
    <div style="text-align:end">
      <span class="badge mono"><?= htmlspecialchars($doc['kind'], ENT_QUOTES, 'UTF-8') ?></span>
      <div class="mono" style="font-size:.8rem;color:#475569;margin-top:6px">#<?= htmlspecialchars($doc['ref'], ENT_QUOTES, 'UTF-8') ?></div>
    </div>
  </div>
  <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;font-size:.85rem;color:#334155">
    <div>Customer ID: <strong class="mono"><?= htmlspecialchars($doc['user_id'], ENT_QUOTES, 'UTF-8') ?></strong></div>
    <div>Date: <strong class="mono"><?= htmlspecialchars($doc['date'], ENT_QUOTES, 'UTF-8') ?></strong></div>
    <div>Status: <strong class="mono"><?= htmlspecialchars($doc['status'], ENT_QUOTES, 'UTF-8') ?></strong></div>
  </div>
  <table>
    <thead><tr><th>Description</th><th style="text-align:end">Amount (Toman)</th></tr></thead>
    <tbody>
      <tr>
        <td><?= htmlspecialchars($doc['item'], ENT_QUOTES, 'UTF-8') ?></td>
        <td class="mono" style="text-align:end"><?= number_format($doc['amount']) ?></td>
      </tr>
    </tbody>
  </table>
  <div class="total mono">Total: <?= number_format($doc['amount']) ?> Toman</div>
</div>
</body>
</html>
