window.toggleCustomVolFields = function (prefix, checked) {
    var fixedWrap = document.getElementById(prefix + '_fixed_vol_wrap');
    var fixedInp = document.getElementById(prefix + '_volume');
    var minWrap = document.getElementById(prefix + '_min_vol_wrap');
    var maxWrap = document.getElementById(prefix + '_max_vol_wrap');
    var minInp = document.getElementById(prefix + '_min_volume');
    var maxInp = document.getElementById(prefix + '_max_volume');
    var priceHint = document.getElementById(prefix + '_price_hint');
    if (fixedWrap) fixedWrap.style.display = checked ? 'none' : '';
    if (fixedInp) fixedInp.disabled = !!checked;
    if (minWrap) minWrap.style.display = checked ? '' : 'none';
    if (maxWrap) maxWrap.style.display = checked ? '' : 'none';
    if (minInp) { minInp.disabled = !checked; minInp.required = !!checked; }
    if (maxInp) { maxInp.disabled = !checked; maxInp.required = !!checked; }
    if (priceHint) priceHint.style.display = checked ? '' : 'none';
};

window.openEditModal = function (p) {
    document.getElementById('edit_id').value = p.id || '';
    document.getElementById('edit_name').value = p.name_product || '';
    document.getElementById('edit_price').value = p.price_product || '';
    document.getElementById('edit_volume').value = p.Volume_constraint || '';
    document.getElementById('edit_time').value = p.Service_time || '';
    document.getElementById('edit_cat').value = p.category || '';
    document.getElementById('edit_agent').value = p.agent || '';
    document.getElementById('edit_note').value = p.note || '';
    document.getElementById('edit_limit_ip').value = p.limit_ip || 0;
    document.getElementById('edit_position').value = p.position || '';

    var isCustom = Number(p.is_custom_volume || 0) === 1;
    var cb = document.getElementById('edit_is_custom');
    var minV = document.getElementById('edit_min_volume');
    var maxV = document.getElementById('edit_max_volume');
    if (cb) cb.checked = isCustom;
    if (minV) minV.value = Number(p.min_volume || 0) > 0 ? parseFloat(p.min_volume) : '';
    if (maxV) maxV.value = Number(p.max_volume || 0) > 0 ? parseFloat(p.max_volume) : '';
    toggleCustomVolFields('edit', isCustom);

    var sel = document.getElementById('edit_panel');
    if (sel) {
        for (var i = 0; i < sel.options.length; i++) {
            sel.options[i].selected = sel.options[i].value === (p.Location || '');
        }
    }

    openModal('editModal');
};

(function () {
    var isFa = document.documentElement.lang === 'fa';
    var all = document.getElementById('selAll'), form = document.getElementById('bulkForm');
    if (!form) return;
    var manualOpen = false;
    var toggleBtn = document.getElementById('bulkToggleBtn');
    var selectVisBtn = document.getElementById('bulkSelectVisible');
    var opSel = document.getElementById('bulkOp'), hint = document.getElementById('bulkHint');
    var preview = document.getElementById('bulkPreview');
    var roundSel = document.getElementById('bulkRound');
    var srcPanelSel = document.getElementById('bulkSrcPanel');
    var dstPanelSel = document.getElementById('bulkDstPanel');

    function rows() { return [].slice.call(document.querySelectorAll('.selRow')); }
    function visible(tr) { return tr.style.display !== 'none' && !tr.classList.contains('pf-hide'); }
    function fmtNum(n) { return Math.max(0, Math.round(n)).toLocaleString('en-US'); }
    function applyRound(val, step) {
        var p = Math.max(0, Math.round(val));
        if (step > 0 && p > 0) p = Math.round(p / step) * step;
        return Math.max(0, p);
    }

    function updatePreview() {
        if (!preview) return;
        var op = opSel.value;
        var ch = rows().filter(function (r) { return r.checked; });
        var step = roundSel ? parseInt(roundSel.value || '0', 10) : 0;
        var activeValEl = null;
        [].slice.call(form.querySelectorAll('.bulk-val')).forEach(function (w) {
            var ops = (w.getAttribute('data-op') || '').split(/\s+/);
            if (ops.indexOf(op) !== -1) {
                var inp = w.querySelector('input[name="value"], select[name="value"]');
                if (inp && !inp.disabled) activeValEl = inp;
            }
        });

        if (op === 'migrate_panel') {
            var sp = srcPanelSel ? srcPanelSel.value : '';
            var dp = dstPanelSel ? dstPanelSel.value : '';
            if (!sp) { preview.style.display = 'none'; return; }
            var cnt = 0;
            [].slice.call(document.querySelectorAll('#prodTbl tbody tr')).forEach(function (tr) {
                if (tr.getAttribute('data-loc') === sp) cnt++;
            });
            preview.textContent = isFa
                ? ('پیش‌نمایش انتقال: ' + cnt + ' پلن از «' + sp + '» به «' + (dp || '—') + '» منتقل خواهد شد.')
                : ('Migration preview: ' + cnt + ' plans will move from "' + sp + '" to "' + (dp || '—') + '".');
            preview.style.display = '';
            return;
        }

        if (!ch.length || !activeValEl || activeValEl.value === '') {
            preview.style.display = 'none';
            return;
        }

        if (op === 'price_percent' || op === 'price_delta' || op === 'price_set') {
            var raw = parseFloat(activeValEl.value);
            if (isNaN(raw)) { preview.style.display = 'none'; return; }
            var samples = ch.slice(0, 3).map(function (r) {
                var tr = r.closest('tr');
                var oldP = parseFloat(tr.getAttribute('data-price') || '0');
                var nm = (tr.getAttribute('data-name') || '').slice(0, 26);
                var newP = oldP;
                if (op === 'price_percent') newP = applyRound(oldP * (1 + raw / 100), step);
                else if (op === 'price_delta') newP = applyRound(oldP + raw, step);
                else if (op === 'price_set') newP = Math.max(0, Math.round(raw));
                return nm + ': ' + fmtNum(oldP) + ' ' + (isFa ? '←' : '→') + ' ' + fmtNum(newP) + ' ' + (isFa ? 'تومان' : 'Toman');
            });
            preview.textContent = (isFa ? 'پیش‌نمایش قیمت (' + ch.length + ' پلن): ' : 'Price preview (' + ch.length + ' plans): ') + samples.join('  |  ');
            preview.style.display = '';
            return;
        }
        preview.style.display = 'none';
    }

    function sync() {
        rows().forEach(function (r) { if (r.checked && !visible(r.closest('tr'))) r.checked = false; });
        var ch = rows().filter(function (r) { return r.checked; });
        document.getElementById('selCount').textContent = ch.length;
        form.style.display = (ch.length || manualOpen) ? '' : 'none';
        [].slice.call(form.querySelectorAll('input[name="ids[]"]')).forEach(function (n) { n.remove(); });
        ch.forEach(function (r) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'ids[]'; h.value = r.value; form.appendChild(h); });
        updatePreview();
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            manualOpen = !manualOpen;
            if (manualOpen) form.style.display = '';
            else sync();
        });
    }
    if (selectVisBtn) {
        selectVisBtn.addEventListener('click', function () {
            var visRows = rows().filter(function (r) { return visible(r.closest('tr')); });
            var allChecked = visRows.length > 0 && visRows.every(function (r) { return r.checked; });
            visRows.forEach(function (r) { r.checked = !allChecked; });
            if (all) all.checked = !allChecked;
            sync();
        });
    }

    document.addEventListener('change', function (e) {
        if (e.target === all) { rows().forEach(function (r) { if (visible(r.closest('tr'))) r.checked = all.checked; }); sync(); }
        else if (e.target.classList && e.target.classList.contains('selRow')) sync();
        else if (form.contains(e.target)) updatePreview();
    });
    document.addEventListener('input', function (e) {
        if (form.contains(e.target)) updatePreview();
        else sync();
    });
    document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('.search-clear')) setTimeout(sync, 0); });

    function showField() {
        var op = opSel.value;
        [].slice.call(form.querySelectorAll('.bulk-val')).forEach(function (w) {
            var ops = (w.getAttribute('data-op') || '').split(/\s+/);
            var on = ops.indexOf(op) !== -1;
            w.style.display = on ? '' : 'none';
            [].slice.call(w.querySelectorAll('input,select')).forEach(function (c) {
                c.disabled = !on;
            });
        });
        hint.textContent = hint.getAttribute('data-' + op) || '';
        hint.style.color = op === 'delete' ? 'var(--danger, #d33)' : '';
        updatePreview();
    }
    opSel.addEventListener('change', showField);
    showField();

    document.getElementById('bulkClear').addEventListener('click', function () {
        rows().forEach(function (r) { r.checked = false; });
        if (all) all.checked = false;
        manualOpen = false;
        sync();
    });

    form.addEventListener('submit', function (e) {
        sync();
        var op = opSel.value;
        if (op === 'migrate_panel') {
            var sp = srcPanelSel ? srcPanelSel.value : '';
            var dp = dstPanelSel ? dstPanelSel.value : '';
            if (!sp || !dp) { alert(isFa ? 'لطفاً پنل مبدأ و پنل مقصد را انتخاب کنید.' : 'Please select both source and destination panels.'); e.preventDefault(); return; }
            if (sp === dp) { alert(isFa ? 'پنل مبدأ و پنل مقصد یکسان هستند.' : 'Source and destination panels are identical.'); e.preventDefault(); return; }
            if (!confirm(isFa ? ('تمام پلن‌های پنل «' + sp + '» به پنل «' + dp + '» منتقل شوند؟') : ('Move all plans from "' + sp + '" to "' + dp + '"?'))) e.preventDefault();
            return;
        }
        if (!form.querySelector('input[name="ids[]"]')) {
            alert(isFa ? 'ابتدا حداقل یک پلن را انتخاب کنید (یا دکمه «انتخاب همه» را بزنید).' : 'Select at least one plan first (or click "Select All").');
            e.preventDefault();
            return;
        }
        var n = document.getElementById('selCount').textContent;
        var msg = form.getAttribute(op === 'delete' ? 'data-confirm-delete' : 'data-confirm-apply').replace('{n}', n);
        if (!confirm(msg)) e.preventDefault();
    });
})();

(function () {
    var bar = document.getElementById('prodFilters');
    if (!bar) return;
    var selects = [].slice.call(bar.querySelectorAll('select[data-pf]'));
    var count = document.getElementById('pfCount');
    function apply() {
        var want = {};
        selects.forEach(function (s) { want[s.getAttribute('data-pf')] = s.value; });
        var shown = 0, total = 0;
        [].slice.call(document.querySelectorAll('#prodTbl tbody tr')).forEach(function (tr) {
            if (tr.querySelector('.empty')) return;
            total++;
            var ok = true;
            selects.forEach(function (s) {
                var k = s.getAttribute('data-pf');
                if (s.value !== '' && tr.getAttribute('data-' + k) !== s.value) ok = false;
            });
            tr.classList.toggle('pf-hide', !ok);
            if (!ok) {
                var cb = tr.querySelector('.selRow');
                if (cb && cb.checked) { cb.checked = false; cb.dispatchEvent(new Event('change', { bubbles: true })); }
            } else {
                shown++;
            }
        });
        if (count) count.textContent = count.getAttribute('data-label') + ' ' + shown + ' / ' + total;
    }
    selects.forEach(function (s) { s.addEventListener('change', apply); });
    document.getElementById('pfReset').addEventListener('click', function () {
        selects.forEach(function (s) { s.value = ''; });
        apply();
    });
    apply();
})();
