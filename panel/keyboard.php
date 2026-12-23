<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/i18n.php';
require_once __DIR__ . '/../shop/menu_styles.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['_csrf'] ?? ''));
    if (!csrf_check_value($csrf) || !is_array($payload)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF or payload']);
        exit;
    }

    $action = (string) ($payload['action'] ?? '');
    $sec = (string) ($payload['section'] ?? 'main');

    if ($action === 'reset_layout' && in_array($sec, ['main', 'shop', 'wallet'], true)) {
        $def = $sec === 'main' ? menuDefaultMainKeyboard() : ($sec === 'shop' ? menuDefaultShopKeyboard() : menuDefaultWalletKeyboard());
        menuLayoutSave($sec, $def);
        $styles = menuStylesLoad();
        unset($styles[$sec]);
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'save_layout' && in_array($sec, ['main', 'shop', 'wallet'], true)) {
        $rows = $payload['rows'] ?? null;
        $labels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
        if (!is_array($rows) || empty($rows)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'حداقل یک ردیف الزامی است']);
            exit;
        }
        $cleanRows = [];
        $btnStyleMap = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cleanRow = [];
            foreach ($row as $btn) {
                if (!is_array($btn) || empty($btn['text']) || !is_string($btn['text'])) {
                    continue;
                }
                $k = trim($btn['text']);
                $entry = ['text' => $k];
                $st = menuStyleNormalize($btn['style'] ?? '');
                if ($st !== '') {
                    $entry['style'] = $st;
                }
                $btnStyleMap[$k] = $st;
                $cleanRow[] = $entry;
            }
            if (!empty($cleanRow)) {
                $cleanRows[] = $cleanRow;
            }
        }
        if (empty($cleanRows)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'منو نمی‌تواند خالی باشد']);
            exit;
        }
        menuLayoutSave($sec, $cleanRows);

        $styles = menuStylesLoad();
        $styles[$sec] = [];
        foreach ($labels as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $styles[$sec][$k] = [
                    'label' => trim($v),
                    'style' => $btnStyleMap[$k] ?? '',
                ];
            }
        }
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'save_payment') {
        $items = $payload['items'] ?? null;
        if (!is_array($items)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Invalid items']);
            exit;
        }
        $styles = menuStylesLoad();
        $styles['payment'] = [];
        foreach ($items as $k => $item) {
            if (is_string($k) && is_array($item)) {
                $styles['payment'][$k] = [
                    'label' => trim((string) ($item['label'] ?? '')),
                    'style' => menuStyleNormalize($item['style'] ?? ''),
                ];
            }
        }
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'reset_payment') {
        $styles = menuStylesLoad();
        unset($styles['payment']);
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit;
}

$botLang = languagechange(null, $panelLang);
$fakeUser = ['lang' => $panelLang];
$allStyles = menuStylesLoad();

$layoutMenus = [
    'main' => [
        'title' => '🏠 منوی اصلی ربات',
        'catalog' => [
            'text_shop' => shopT('btn_shop', $fakeUser),
            'text_shop_orders' => shopT('btn_orders', $fakeUser),
            'text_sell' => customEmojiLabelText($botLang['textbot']['sell'] ?? '🔐 خرید اشتراک'),
            'text_extend' => customEmojiLabelText($botLang['textbot']['extend'] ?? '♻️ تمدید سرویس'),
            'text_usertest' => customEmojiLabelText($botLang['textbot']['userTest'] ?? '🔑 اکانت تست'),
            'text_wheel_luck' => customEmojiLabelText($botLang['textbot']['wheelLuck'] ?? '🎲 گردونه شانس'),
            'text_Purchased_services' => customEmojiLabelText($botLang['textbot']['purchasedServices'] ?? '🛍 سرویس‌های من'),
            'accountwallet' => customEmojiLabelText($botLang['textbot']['accountWallet'] ?? '🏦 کیف پول + شارژ'),
            'text_affiliates' => customEmojiLabelText($botLang['textbot']['affiliates'] ?? '👥 زیرمجموعه‌گیری'),
            'text_Tariff_list' => customEmojiLabelText($botLang['textbot']['tariffList'] ?? '💵 تعرفه اشتراک‌ها'),
            'text_support' => customEmojiLabelText($botLang['textbot']['support'] ?? '☎️ پشتیبانی'),
            'text_help' => customEmojiLabelText($botLang['textbot']['help'] ?? '📚 آموزش'),
            'text_agentpanel' => customEmojiLabelText($botLang['textbot']['agentPanel'] ?? '🧑‍💼 پنل نمایندگی'),
            'text_requestagent' => customEmojiLabelText($botLang['textbot']['requestAgent'] ?? '📝 درخواست نمایندگی'),
        ],
        'rows' => menuLayoutLoad('main', menuDefaultMainKeyboard()),
    ],
    'shop' => [
        'title' => '🛒 منوی اصلی فروشگاه محصولات',
        'catalog' => [
            'btn_shop' => shopT('btn_shop', $fakeUser),
            'btn_orders' => shopT('btn_orders', $fakeUser),
            'btn_recover' => shopT('btn_recover', $fakeUser),
            'btn_apikey' => shopT('btn_apikey', $fakeUser),
        ],
        'rows' => menuLayoutLoad('shop', menuDefaultShopKeyboard()),
    ],
    'wallet' => [
        'title' => '🏦 منوی کیف پول و حساب',
        'catalog' => [
            'discount' => customEmojiLabelText($botLang['textbot']['discount'] ?? '🎁 کد هدیه'),
            'addBalance' => customEmojiLabelText($botLang['textbot']['addBalance'] ?? '💳 شارژ حساب'),
            'changeButton' => customEmojiLabelText($botLang['language']['changeButton'] ?? '🌏 تغییر زبان'),
            'backbtn' => customEmojiLabelText($botLang['users']['backbtn'] ?? '🔙 بازگشت'),
        ],
        'rows' => menuLayoutLoad('wallet', menuDefaultWalletKeyboard()),
    ],
];

foreach ($layoutMenus as $sec => &$meta) {
    $meta['labels'] = [];
    foreach ($meta['catalog'] as $k => $def) {
        $meta['labels'][$k] = !empty($allStyles[$sec][$k]['label']) ? (string) $allStyles[$sec][$k]['label'] : $def;
    }
}
unset($meta);

$paymentItems = [];
$payDefs = [
    'tetrapay' => [$botLang['textbot']['tetrapay'] ?? '💳 درگاه تتراپی (TetraPay)', 'primary'],
    'zarinPal' => [customEmojiLabelText($botLang['textbot']['zarinPal'] ?? '💳 زرین‌پال'), ''],
    'variza' => [customEmojiLabelText($botLang['textbot']['variza'] ?? '💳 واریزا'), ''],
    'starTelegram' => [customEmojiLabelText($botLang['textbot']['starTelegram'] ?? '⭐ Telegram Stars'), 'success'],
];
foreach ($payDefs as $pk => [$pDef, $pSt]) {
    $cfg = menuBtnConfig('payment', $pk, $pDef, $pSt);
    $paymentItems[$pk] = ['label' => $cfg['text'], 'style' => $cfg['style']];
}

$pageTitle = panelShopT('nav_keyboard');
$pageLede = $panelLang === 'fa'
    ? 'چیدمان سطرها، متن و رنگ تلگرامی تک‌تک دکمه‌ها را برای منوی اصلی، فروشگاه، کیف پول و درگاه‌ها به صورت بصری ویرایش کنید.'
    : 'Visually edit row layout, labels, and Telegram button colors for Main, Shop, Wallet, and Payment menus.';
$activeNav = 'keyboard';
include __DIR__ . '/inc/layout_head.php';
?>

<style>
.ke-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:12px;padding:6px}
.ke-tab{padding:8px 14px;border-radius:8px;border:0;background:transparent;color:var(--mute);font-size:.82rem;font-weight:600;transition:all .16s}
.ke-tab:hover{color:var(--text);background:var(--sf2)}
.ke-tab.active{background:var(--grad);color:#fff;box-shadow:0 4px 14px var(--acg)}
.ke-grid{display:grid;grid-template-columns:1.2fr .9fr;gap:18px;align-items:start}
@media(max-width:960px){.ke-grid{grid-template-columns:1fr}}
.tg-phone{background:#0B0D12;border:1px solid var(--bd);border-radius:14px;padding:16px}
.tg-row{display:flex;gap:8px;margin-bottom:8px;align-items:center}
.tg-row-ctrl{display:flex;flex-direction:column;gap:3px}
.tg-row-ctrl button{width:24px;height:20px;border:1px solid var(--bd);background:var(--sf2);color:var(--mute);border-radius:5px;font-size:10px;display:grid;place-items:center}
.tg-row-ctrl button:hover{border-color:var(--ac);color:var(--text)}
.tg-btns{display:flex;gap:8px;flex:1}
.tg-btn{flex:1;padding:11px 12px;border-radius:10px;border:1.5px solid #2A2D39;background:#1A1D26;color:#F8FAFC;font-size:.83rem;font-weight:600;text-align:center;cursor:pointer;transition:transform .14s,box-shadow .16s,border-color .16s;user-select:none}
.tg-btn:hover{transform:translateY(-1px);border-color:#4B5166}
.tg-btn.st-primary{background:#1F6FEB;border-color:#388BFD;color:#fff}
.tg-btn.st-success{background:#1F883D;border-color:#2DA44E;color:#fff}
.tg-btn.st-danger{background:#CF222E;border-color:#F85149;color:#fff}
.tg-btn.selected{outline:2px solid #FB375F;outline-offset:2px;box-shadow:0 0 18px rgba(225,29,72,.45)}
.color-pills{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
.cpill{padding:10px 6px;border-radius:9px;border:1.5px solid var(--bd);background:var(--sf2);color:var(--text2);font-size:.76rem;font-weight:600;display:flex;flex-direction:column;align-items:center;gap:6px;transition:all .15s}
.cpill .sw{width:22px;height:22px;border-radius:50%;border:2px solid rgba(255,255,255,.15)}
.cpill.active{border-color:var(--ac);background:var(--acs);color:#fff}
.pool-chip{display:inline-flex;align-items:center;gap:6px;padding:7px 11px;border-radius:8px;border:1px dashed var(--bds);background:var(--sf2);color:var(--text2);font-size:.78rem;margin:4px}
.pool-chip:hover{border-color:var(--ac);color:#fff}
</style>

<div class="ke-tabs fade-up">
    <button class="ke-tab active" data-tab="main" onclick="switchTab('main')">🏠 منوی اصلی ربات</button>
    <button class="ke-tab" data-tab="shop" onclick="switchTab('shop')">🛒 منوی فروشگاه</button>
    <button class="ke-tab" data-tab="wallet" onclick="switchTab('wallet')">🏦 منوی کیف پول و حساب</button>
    <button class="ke-tab" data-tab="payment" onclick="switchTab('payment')">💳 دکمه‌های درگاه‌ها</button>
</div>

<div id="pane-visual" class="ke-grid fade-up">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title" id="visTitle">🏠 منوی اصلی ربات</div>
                <div class="card-subtitle">روی هر دکمه (تک‌به‌تک) کلیک کنید تا متن، رنگ و چیدمانش را تغییر دهید</div>
            </div>
            <div style="display:flex;gap:8px">
                <a href="flow.php" class="btn btn-ghost btn-sm">🗺 نقشه درختی</a>
                <button class="btn btn-ghost btn-sm" onclick="resetCurrentLayout()">♻️ پیش‌فرض</button>
                <button class="btn btn-primary btn-sm" onclick="saveCurrentLayout()">💾 ذخیره تغییرات</button>
            </div>
        </div>
        <div class="card-body">
            <div class="tg-phone" id="visPreview"></div>
            <div style="margin-top:14px">
                <div style="font-size:.76rem;color:var(--mute);margin-bottom:6px">دکمه‌های مخفی (برای اضافه کردن به منو کلیک کنید):</div>
                <div id="visPool"></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><div class="card-title">🎨 ویرایشگر دکمه انتخاب‌شده</div></div>
        <div class="card-body" id="visInspector">
            <div style="color:var(--dim);font-size:.84rem;padding:20px 0;text-align:center">روی یک دکمه کلیک کنید.</div>
        </div>
    </div>
</div>

<div id="pane-payment" class="card fade-up" style="display:none">
    <div class="card-head">
        <div>
            <div class="card-title">💳 ویرایش متن و رنگ دکمه‌های درگاه‌های پرداخت</div>
            <div class="card-subtitle">رنگ و عنوان دکمه‌های نمایش داده‌شده در صفحه انتخاب درگاه</div>
        </div>
        <div style="display:flex;gap:8px">
            <button class="btn btn-ghost btn-sm" onclick="resetPayment()">♻️ پیش‌فرض</button>
            <button class="btn btn-primary btn-sm" onclick="savePayment()">💾 ذخیره تغییرات</button>
        </div>
    </div>
    <div class="card-body" id="paymentBody"></div>
</div>

<script>
const CSRF = <?= json_encode(csrf_token()) ?>;
const MENUS = <?= json_encode($layoutMenus, JSON_UNESCAPED_UNICODE) ?>;
let paymentItems = <?= json_encode($paymentItems, JSON_UNESCAPED_UNICODE) ?>;
let activeTab = 'main';
let sel = null;

const COLOR_OPTS = [
  { val: '',        label: 'پیش‌فرض', sw: '#2A2D39' },
  { val: 'primary', label: 'آبی',     sw: '#1F6FEB' },
  { val: 'success', label: 'سبز',     sw: '#1F883D' },
  { val: 'danger',  label: 'قرمز',    sw: '#CF222E' },
];

function switchTab(t) {
  activeTab = t;
  sel = null;
  document.querySelectorAll('.ke-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === t));
  if (t === 'payment') {
    document.getElementById('pane-visual').style.display = 'none';
    document.getElementById('pane-payment').style.display = '';
    renderPayment();
  } else {
    document.getElementById('pane-visual').style.display = '';
    document.getElementById('pane-payment').style.display = 'none';
    document.getElementById('visTitle').textContent = MENUS[t].title;
    renderVisual();
    renderInspector();
  }
}

function curMenu() { return MENUS[activeTab]; }

function renderVisual() {
  const m = curMenu();
  const wrap = document.getElementById('visPreview');
  wrap.innerHTML = '';
  const used = new Set();
  m.rows.forEach((row, r) => {
    const rowEl = document.createElement('div');
    rowEl.className = 'tg-row';
    const ctrl = document.createElement('div');
    ctrl.className = 'tg-row-ctrl';
    ctrl.innerHTML = `<button title="ردیف بالا" onclick="moveRow(${r},-1)">▲</button><button title="ردیف پایین" onclick="moveRow(${r},1)">▼</button>`;
    rowEl.appendChild(ctrl);

    const btns = document.createElement('div');
    btns.className = 'tg-btns';
    row.forEach((btn, c) => {
      used.add(btn.text);
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'tg-btn' + (btn.style ? ' st-' + btn.style : '') + (sel && sel.r === r && sel.c === c ? ' selected' : '');
      b.textContent = m.labels[btn.text] || m.catalog[btn.text] || btn.text;
      b.onclick = () => { sel = { r, c }; renderVisual(); renderInspector(); };
      btns.appendChild(b);
    });
    rowEl.appendChild(btns);
    wrap.appendChild(rowEl);
  });

  const pool = document.getElementById('visPool');
  pool.innerHTML = '';
  Object.keys(m.catalog).forEach(k => {
    if (!used.has(k)) {
      const chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'pool-chip';
      chip.textContent = '+ ' + (m.labels[k] || m.catalog[k]);
      chip.onclick = () => {
        m.rows.push([{ text: k }]);
        sel = { r: m.rows.length - 1, c: 0 };
        renderVisual(); renderInspector();
      };
      pool.appendChild(chip);
    }
  });
  if (!pool.children.length) {
    pool.innerHTML = '<span style="font-size:.76rem;color:var(--dim)">همه دکمه‌ها در این منو فعال هستند.</span>';
  }
}

function escHtml(s) {
  return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function renderInspector() {
  const box = document.getElementById('visInspector');
  const m = curMenu();
  if (!sel || !m.rows[sel.r] || !m.rows[sel.r][sel.c]) {
    box.innerHTML = '<div style="color:var(--dim);font-size:.84rem;padding:20px 0;text-align:center">روی یکی از دکمه‌ها کلیک کنید تا تنظیماتش باز شود.</div>';
    return;
  }
  const btn = m.rows[sel.r][sel.c];
  const curLabel = m.labels[btn.text] || m.catalog[btn.text] || btn.text;
  const curStyle = btn.style || '';

  box.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px">
      <div class="field">
        <label>شناسه دکمه: <code style="color:var(--ac)">${escHtml(btn.text)}</code></label>
        <input type="text" class="input" id="inspLabel" value="${escHtml(curLabel)}" placeholder="متن دکمه...">
      </div>
      <div class="field">
        <label>رنگ دکمه در تلگرام</label>
        <div class="color-pills">
          ${COLOR_OPTS.map(o => `
            <button type="button" class="cpill ${curStyle === o.val ? 'active' : ''}" onclick="setBtnColor('${o.val}')">
              <span class="sw" style="background:${o.sw}"></span><span>${o.label}</span>
            </button>
          `).join('')}
        </div>
      </div>
      <div class="field">
        <label>چیدمان این دکمه</label>
        <div style="display:flex;flex-wrap:wrap;gap:6px">
          <button type="button" class="btn btn-ghost btn-sm" onclick="moveBtnHorizontal()">➡️ جابجایی</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="splitToNewRow()">⤵️ انتقال به ردیف جدا</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="mergeWithPrevRow()">⤴️ ادغام با ردیف بالا</button>
          <button type="button" class="btn btn-no btn-sm" onclick="removeSelectedBtn()">🗑 حذف از منو</button>
        </div>
      </div>
    </div>
  `;
  document.getElementById('inspLabel').addEventListener('input', (e) => {
    m.labels[btn.text] = e.target.value;
    renderVisual();
  });
}

function setBtnColor(val) {
  if (!sel) return;
  const b = curMenu().rows[sel.r][sel.c];
  if (val) b.style = val; else delete b.style;
  renderVisual(); renderInspector();
}
function moveRow(r, dir) {
  const rows = curMenu().rows;
  const nr = r + dir;
  if (nr < 0 || nr >= rows.length) return;
  [rows[r], rows[nr]] = [rows[nr], rows[r]];
  if (sel && sel.r === r) sel.r = nr; else if (sel && sel.r === nr) sel.r = r;
  renderVisual(); renderInspector();
}
function moveBtnHorizontal() {
  if (!sel) return;
  const row = curMenu().rows[sel.r];
  if (row.length < 2) return;
  const nc = (sel.c + 1) % row.length;
  [row[sel.c], row[nc]] = [row[nc], row[sel.c]];
  sel.c = nc;
  renderVisual(); renderInspector();
}
function splitToNewRow() {
  if (!sel) return;
  const rows = curMenu().rows;
  if (rows[sel.r].length <= 1) return;
  const [item] = rows[sel.r].splice(sel.c, 1);
  rows.splice(sel.r + 1, 0, [item]);
  sel = { r: sel.r + 1, c: 0 };
  renderVisual(); renderInspector();
}
function mergeWithPrevRow() {
  if (!sel || sel.r === 0) return;
  const rows = curMenu().rows;
  if (rows[sel.r - 1].length >= 3) { toast('حداکثر ۳ دکمه در هر ردیف مجاز است', 'warn'); return; }
  const [item] = rows[sel.r].splice(sel.c, 1);
  if (rows[sel.r].length === 0) rows.splice(sel.r, 1);
  rows[sel.r - 1].push(item);
  sel = { r: sel.r - 1, c: rows[sel.r - 1].length - 1 };
  renderVisual(); renderInspector();
}
function removeSelectedBtn() {
  if (!sel) return;
  const rows = curMenu().rows;
  rows[sel.r].splice(sel.c, 1);
  if (rows[sel.r].length === 0) rows.splice(sel.r, 1);
  sel = null;
  renderVisual(); renderInspector();
}

async function apiPost(body) {
  const res = await fetch('keyboard.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(body),
  });
  return res.json();
}
async function saveCurrentLayout() {
  const m = curMenu();
  const out = await apiPost({ action: 'save_layout', section: activeTab, rows: m.rows, labels: m.labels });
  toast(out.ok ? '✅ چیدمان و رنگ منو ذخیره شد!' : ('❌ ' + (out.error || 'خطا')), out.ok ? 'ok' : 'no');
}
async function resetCurrentLayout() {
  const out = await apiPost({ action: 'reset_layout', section: activeTab });
  if (out.ok) location.reload();
}

function renderPayment() {
  const body = document.getElementById('paymentBody');
  body.innerHTML = '';
  Object.keys(paymentItems).forEach(k => {
    const it = paymentItems[k];
    const row = document.createElement('div');
    row.style.cssText = 'display:grid;grid-template-columns:1fr 220px 160px;gap:12px;align-items:center;padding:12px 0;border-bottom:1px solid var(--hl)';
    const safeStyle = ['primary','success','danger',''].includes(it.style || '') ? (it.style || '') : '';
    row.innerHTML = `
      <div class="field"><label><code>${escHtml(k)}</code></label>
        <input type="text" class="input pay-label-input" value="${escHtml(it.label || '')}">
      </div>
      <div class="color-pills">${COLOR_OPTS.map(o => `<button type="button" class="cpill ${safeStyle===o.val?'active':''}" data-style="${escHtml(o.val)}"><span class="sw" style="background:${escHtml(o.sw)}"></span></button>`).join('')}</div>
      <div><div class="tg-btn pay-preview ${safeStyle?'st-'+safeStyle:''}" style="pointer-events:none;font-size:.76rem;padding:8px">${escHtml(it.label || '')}</div></div>
    `;
    const inp = row.querySelector('.pay-label-input');
    const prev = row.querySelector('.pay-preview');
    inp.addEventListener('input', () => {
      paymentItems[k].label = inp.value;
      prev.textContent = inp.value;
    });
    row.querySelectorAll('.cpill').forEach(btnEl => {
      btnEl.addEventListener('click', () => {
        paymentItems[k].style = btnEl.dataset.style || '';
        renderPayment();
      });
    });
    body.appendChild(row);
  });
}
async function savePayment() {
  const out = await apiPost({ action: 'save_payment', items: paymentItems });
  toast(out.ok ? '✅ دکمه‌های درگاه ذخیره شد!' : '❌ خطا', out.ok ? 'ok' : 'no');
}
async function resetPayment() {
  const out = await apiPost({ action: 'reset_payment' });
  if (out.ok) location.reload();
}

renderVisual();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
