/**
 * MirzaBot Store — 13-Interaction Micro-Motion Engine (Zero-Dependency Vanilla JS)
 * 01 Button press | 02 Tab indicator | 03 Number counter | 04 Expanding cards
 * 05 Magnetic buttons | 06 Mouse spotlight | 07 Icon morphing | 08 Expanding buttons
 * 09 Slide direction | 10 Animated sorting (FLIP) | 11 Drag & drop
 * 12 Interruptible animations (WAAPI) | 13 Animated undo
 */
(function () {
  'use strict';

  const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const isRtl = document.documentElement.dir === 'rtl';
  const lang = (document.documentElement.dataset.lang || document.documentElement.lang || 'fa').toLowerCase();

  const undoLabels = {
    fa: { undo: 'بازگردانی', changed: 'تغییر اعمال شد', reordered: 'ترتیب تغییر کرد', restored: 'بازگردانی شد' },
    en: { undo: 'Undo', changed: 'Change applied', reordered: 'Order updated', restored: 'Restored' },
    ar: { undo: 'تراجع', changed: 'تم التطبيق', reordered: 'تم تغيير الترتيب', restored: 'تم الاستعادة' },
    ru: { undo: 'Отменить', changed: 'Изменение применено', reordered: 'Порядок изменён', restored: 'Восстановлено' },
    zh: { undo: '撤销', changed: '已应用更改', reordered: '排序已更新', restored: '已恢复' },
  };
  const tx = undoLabels[lang] || undoLabels.fa;

  /* ── 12. Interruptible Animation Helper (WAAPI cancels prior mid-flight animation cleanly) ── */
  const activeAnims = new WeakMap();
  function interruptibleAnimate(el, keyframes, options) {
    if (reduced || !el || typeof el.animate !== 'function') return null;
    const prev = activeAnims.get(el);
    if (prev) {
      try { prev.cancel(); } catch (_) {}
    }
    const anim = el.animate(keyframes, options);
    activeAnims.set(el, anim);
    anim.onfinish = () => { if (activeAnims.get(el) === anim) activeAnims.delete(el); };
    return anim;
  }

  /* ── 01. Button Press (Interruptible spring scale on pointerdown/up) ── */
  document.addEventListener('pointerdown', (e) => {
    const btn = e.target.closest('.btn, .icon-btn, .bnav-item, .motion-undo-btn');
    if (!btn || reduced) return;
    btn.classList.add('is-pressed');
    interruptibleAnimate(btn, [
      { transform: 'scale(1)' },
      { transform: 'scale(0.95) translateY(1px)' }
    ], { duration: 110, easing: 'cubic-bezier(0.22, 1, 0.36, 1)', fill: 'none' });
  });
  ['pointerup', 'pointercancel', 'pointerleave'].forEach((ev) => {
    document.addEventListener(ev, (e) => {
      const btn = e.target && e.target.closest ? e.target.closest('.is-pressed') : null;
      if (btn) btn.classList.remove('is-pressed');
    }, true);
  });

  /* ── 02. Tab Indicator + 09. Slide Direction ── */
  function initTabs() {
    document.querySelectorAll('.bc-tabs, .tabs, .seg-tabs').forEach((bar) => {
      const items = Array.from(bar.querySelectorAll('a, button'));
      if (items.length < 2) return;
      const pill = document.createElement('span');
      pill.className = 'motion-tab-pill';
      bar.prepend(pill);

      const movePill = (target, instant) => {
        if (!target) return;
        const barRect = bar.getBoundingClientRect();
        const r = target.getBoundingClientRect();
        const x = r.left - barRect.left + bar.scrollLeft;
        const y = r.top - barRect.top + bar.scrollTop;
        if (instant) pill.style.transition = 'none';
        pill.style.width = r.width + 'px';
        pill.style.height = r.height + 'px';
        pill.style.transform = `translate3d(${x}px, ${y}px, 0)`;
        if (instant) {
          pill.getBoundingClientRect();
          pill.style.transition = '';
        }
      };

      const active = bar.querySelector('.active') || items[0];
      movePill(active, true);
      window.addEventListener('resize', () => movePill(bar.querySelector('.active') || items[0], true));

      items.forEach((item, idx) => {
        item.addEventListener('mouseenter', () => movePill(item, false));
        item.addEventListener('click', () => {
          const prevIdx = parseInt(sessionStorage.getItem('mirza_tab_idx') || '0', 10);
          const dir = idx >= prevIdx ? 'next' : 'prev';
          sessionStorage.setItem('mirza_tab_idx', String(idx));
          sessionStorage.setItem('mirza_tab_dir', dir);
          movePill(item, false);
        });
      });
      bar.addEventListener('mouseleave', () => movePill(bar.querySelector('.active') || items[0], false));
    });

    // Apply direction-aware entrance slide on page content after tab switch
    const dir = sessionStorage.getItem('mirza_tab_dir');
    if (dir && !reduced) {
      sessionStorage.removeItem('mirza_tab_dir');
      const target = document.querySelector('.ui-stack, .main-content > .card, .main-content > form');
      if (target) {
        const cls = (dir === 'next') !== isRtl ? 'motion-slide-next' : 'motion-slide-prev';
        target.classList.add(cls);
      }
    }
  }

  /* ── 03. Number Counter (Cubic-out rAF count-up with Persian/Latin comma preservation) ── */
  function initCounters() {
    if (reduced) return;
    const persianDigits = '۰۱۲۳۴۵۶۷۸۹';
    const toAscii = (s) => s.replace(/[۰-۹]/g, (d) => String(persianDigits.indexOf(d)));
    const toPersian = (s) => s.replace(/[0-9]/g, (d) => persianDigits[Number(d)]);

    const els = document.querySelectorAll('.kpi-val, .stat-val, .metric-val, [data-count]');
    if (!els.length) return;

    const animateEl = (el) => {
      if (el.dataset.counted) return;
      const raw = (el.textContent || '').trim();
      const hasPersian = /[۰-۹]/.test(raw);
      const ascii = toAscii(raw);
      const m = ascii.match(/^([^\d\-]*)([\d,]+(?:\.\d+)?)(.*)$/);
      if (!m) return;
      const prefix = m[1], numStr = m[2], suffix = m[3];
      const target = parseFloat(numStr.replace(/,/g, ''));
      if (!isFinite(target) || target === 0) return;
      const decimals = numStr.includes('.') ? numStr.split('.')[1].length : 0;
      const hasComma = numStr.includes(',');
      el.dataset.counted = '1';

      const dur = Math.min(950, 420 + Math.log10(Math.abs(target) + 1) * 140);
      const start = performance.now();
      const tick = (now) => {
        const p = Math.min(1, (now - start) / dur);
        const eased = 1 - Math.pow(1 - p, 3);
        const cur = target * eased;
        let formatted = decimals > 0 ? cur.toFixed(decimals) : Math.round(cur).toString();
        if (hasComma) formatted = Number(formatted).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
        if (hasPersian) formatted = toPersian(formatted);
        el.textContent = prefix + formatted + suffix;
        if (p < 1) requestAnimationFrame(tick);
        else el.textContent = raw;
      };
      requestAnimationFrame(tick);
    };

    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver((entries) => {
        entries.forEach((en) => {
          if (en.isIntersecting) { animateEl(en.target); io.unobserve(en.target); }
        });
      }, { threshold: 0.2 });
      els.forEach((el) => io.observe(el));
    } else {
      els.forEach(animateEl);
    }
  }

  /* ── 04. Expanding Cards (Collapsible .card with smooth CSS grid-row spring) ── */
  function initExpandingCards() {
    document.querySelectorAll('.card').forEach((card) => {
      const head = card.querySelector(':scope > .card-head');
      const body = card.querySelector(':scope > .card-body');
      if (!head || !body || card.dataset.noCollapse) return;
      if (head.querySelector('.card-chevron')) return;

      const wrap = document.createElement('div');
      wrap.className = 'card-expand-wrap';
      const inner = document.createElement('div');
      inner.className = 'card-expand-inner';
      body.parentNode.insertBefore(wrap, body);
      inner.appendChild(body);
      wrap.appendChild(inner);

      const chev = document.createElement('span');
      chev.className = 'card-chevron';
      chev.setAttribute('aria-hidden', 'true');
      chev.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>';
      head.appendChild(chev);
      card.classList.add('is-expandable');

      head.addEventListener('click', (e) => {
        if (e.target.closest('a, button, input, select, label')) return;
        card.classList.toggle('is-collapsed');
      });
    });
  }

  /* ── 05. Magnetic Buttons (Subtle cursor pull ±6px with spring return) ── */
  function initMagneticButtons() {
    if (reduced || window.matchMedia('(pointer: coarse)').matches) return;
    document.querySelectorAll('.btn-primary, .btn-magnetic').forEach((btn) => {
      btn.classList.add('btn-magnetic');
      btn.addEventListener('mousemove', (e) => {
        const r = btn.getBoundingClientRect();
        const dx = ((e.clientX - r.left) / r.width - 0.5) * 12;
        const dy = ((e.clientY - r.top) / r.height - 0.5) * 10;
        btn.classList.add('is-magnet-active');
        btn.style.transform = `translate3d(${dx.toFixed(1)}px, ${dy.toFixed(1)}px, 0)`;
      });
      btn.addEventListener('mouseleave', () => {
        btn.classList.remove('is-magnet-active');
        btn.style.transform = '';
      });
    });
  }

  /* ── 06. Mouse Spotlight (Tracks cursor in CSS --mx / --my vars) ── */
  function initSpotlight() {
    if (reduced || window.matchMedia('(pointer: coarse)').matches) return;
    document.addEventListener('mousemove', (e) => {
      const el = e.target.closest('.card, .kpi-card, .stat-card, .sw-row');
      if (!el) return;
      const r = el.getBoundingClientRect();
      el.style.setProperty('--mx', (e.clientX - r.left) + 'px');
      el.style.setProperty('--my', (e.clientY - r.top) + 'px');
    }, { passive: true });
  }

  /* ── 07. Icon Morphing (Smooth SVG morph on copy buttons & toggles) ── */
  window.mirzaMorphIcon = function (el, nextSvgHtml) {
    if (!el) return;
    el.classList.add('motion-morph', 'is-morphing');
    setTimeout(() => {
      el.innerHTML = nextSvgHtml;
      el.classList.remove('is-morphing');
    }, 120);
  };
  function initIconMorphing() {
    document.querySelectorAll('[data-copy], .copy-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        const svg = btn.querySelector('svg');
        if (!svg || btn.dataset.morphLock) return;
        btn.dataset.morphLock = '1';
        const orig = svg.outerHTML;
        const wrap = svg.parentNode;
        const span = document.createElement('span');
        span.className = 'motion-morph';
        span.innerHTML = orig;
        wrap.replaceChild(span, svg);
        window.mirzaMorphIcon(span, '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>');
        setTimeout(() => {
          window.mirzaMorphIcon(span, orig);
          delete btn.dataset.morphLock;
        }, 1400);
      });
    });
  }

  /* ── 08. Expanding Buttons (Auto-enhance icon+text utility buttons marked .btn-expand) ── */
  function initExpandingButtons() {
    document.querySelectorAll('.btn-expand').forEach((btn) => {
      if (btn.querySelector('.btn-expand-label')) return;
      const span = btn.querySelector('span');
      if (span) span.classList.add('btn-expand-label');
    });
  }

  /* ── 10. Animated Sorting (FLIP table row reorder on header click) ── */
  function flipChildren(container, mutateFn) {
    const items = Array.from(container.children);
    const first = new Map(items.map((el) => [el, el.getBoundingClientRect()]));
    mutateFn();
    if (reduced) return;
    items.forEach((el) => {
      const f = first.get(el);
      const l = el.getBoundingClientRect();
      const dx = f.left - l.left;
      const dy = f.top - l.top;
      if (dx || dy) {
        interruptibleAnimate(el, [
          { transform: `translate3d(${dx}px, ${dy}px, 0)` },
          { transform: 'translate3d(0, 0, 0)' }
        ], { duration: 320, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' });
      }
    });
  }

  function initAnimatedSorting() {
    document.querySelectorAll('table').forEach((table) => {
      const tbody = table.querySelector('tbody');
      const headers = table.querySelectorAll('thead th');
      if (!tbody || tbody.rows.length < 2 || !headers.length) return;

      headers.forEach((th, colIdx) => {
        if (!th.textContent.trim() || th.dataset.nosort) return;
        th.classList.add('is-sortable');
        th.addEventListener('click', () => {
          const prevOrder = Array.from(tbody.rows);
          const nextDir = th.dataset.sortDir === 'asc' ? 'desc' : 'asc';
          headers.forEach((h) => delete h.dataset.sortDir);
          th.dataset.sortDir = nextDir;

          const parseVal = (row) => {
            const raw = (row.cells[colIdx]?.textContent || '').trim()
              .replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
            const num = parseFloat(raw.replace(/[^0-9.-]/g, ''));
            return isFinite(num) && /^[\s\d,.$%+-]+/.test(raw) ? num : raw.toLowerCase();
          };

          flipChildren(tbody, () => {
            const sorted = Array.from(tbody.rows).sort((a, b) => {
              const va = parseVal(a), vb = parseVal(b);
              const cmp = (typeof va === 'number' && typeof vb === 'number')
                ? va - vb
                : String(va).localeCompare(String(vb), lang);
              return nextDir === 'asc' ? cmp : -cmp;
            });
            sorted.forEach((r) => tbody.appendChild(r));
          });

          showUndoToast(tx.reordered, () => {
            delete th.dataset.sortDir;
            flipChildren(tbody, () => prevOrder.forEach((r) => tbody.appendChild(r)));
          });
        });
      });
    });
  }

  /* ── 11. Drag and Drop (Smooth FLIP row/item reordering + Undo support) ── */
  function initDragAndDrop() {
    document.querySelectorAll('table tbody, .drag-list').forEach((list) => {
      if (list.children.length < 2 || list.dataset.noDrag) return;
      let dragged = null;
      let beforeOrder = null;

      Array.from(list.children).forEach((item) => {
        if (item.tagName === 'TR' && item.cells.length <= 1) return;
        item.setAttribute('draggable', 'true');
        item.addEventListener('dragstart', (e) => {
          if (e.target.closest('input, textarea, select, button, a')) {
            e.preventDefault();
            return;
          }
          dragged = item;
          beforeOrder = Array.from(list.children);
          item.classList.add('is-dragging');
          e.dataTransfer.effectAllowed = 'move';
        });
        item.addEventListener('dragend', () => {
          item.classList.remove('is-dragging');
          list.querySelectorAll('.is-drag-over').forEach((n) => n.classList.remove('is-drag-over'));
          if (beforeOrder) {
            const afterOrder = Array.from(list.children);
            const moved = beforeOrder.some((el, i) => el !== afterOrder[i]);
            if (moved) {
              const snap = beforeOrder.slice();
              showUndoToast(tx.reordered, () => {
                flipChildren(list, () => snap.forEach((r) => list.appendChild(r)));
              });
            }
          }
          dragged = null;
          beforeOrder = null;
        });
        item.addEventListener('dragover', (e) => {
          if (!dragged || dragged === item || dragged.parentNode !== list) return;
          e.preventDefault();
          const rect = item.getBoundingClientRect();
          const after = e.clientY > rect.top + rect.height / 2;
          flipChildren(list, () => {
            if (after) list.insertBefore(dragged, item.nextSibling);
            else list.insertBefore(dragged, item);
          });
        });
      });
    });
  }

  /* ── 13. Animated Undo Toast (Floating bar + draining progress + instant reverse) ── */
  let toastEl = null;
  let toastTimer = null;
  let toastBarAnim = null;

  function showUndoToast(message, undoCallback, durationMs = 4500) {
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'motion-undo-toast';
      toastEl.innerHTML = '<span class="motion-undo-msg"></span><button type="button" class="motion-undo-btn"></button><span class="motion-undo-bar"></span>';
      document.body.appendChild(toastEl);
    }
    const msgEl = toastEl.querySelector('.motion-undo-msg');
    const btnEl = toastEl.querySelector('.motion-undo-btn');
    const barEl = toastEl.querySelector('.motion-undo-bar');

    msgEl.textContent = message || tx.changed;
    btnEl.textContent = tx.undo;
    btnEl.onclick = () => {
      clearTimeout(toastTimer);
      if (toastBarAnim) { try { toastBarAnim.cancel(); } catch (_) {} }
      if (typeof undoCallback === 'function') undoCallback();
      toastEl.classList.remove('is-open');
    };

    toastEl.classList.add('is-open');
    clearTimeout(toastTimer);
    if (toastBarAnim) { try { toastBarAnim.cancel(); } catch (_) {} }
    if (!reduced && typeof barEl.animate === 'function') {
      toastBarAnim = barEl.animate(
        [{ transform: 'scaleX(1)' }, { transform: 'scaleX(0)' }],
        { duration: durationMs, easing: 'linear', fill: 'forwards' }
      );
    }
    toastTimer = setTimeout(() => {
      toastEl.classList.remove('is-open');
    }, durationMs);
  }
  window.mirzaUndoToast = showUndoToast;

  // Hook switch toggles (.sw-row input[type=checkbox]) into Animated Undo
  function initSwitchUndo() {
    document.querySelectorAll('.sw-row input[type="checkbox"]').forEach((cb) => {
      cb.addEventListener('change', () => {
        const nextVal = cb.checked;
        const label = cb.closest('.sw-row')?.querySelector('.sw-title')?.textContent?.trim() || tx.changed;
        showUndoToast(label, () => {
          cb.checked = !nextVal;
          interruptibleAnimate(cb.closest('.sw-row'), [
            { transform: 'scale(0.98)' },
            { transform: 'scale(1)' }
          ], { duration: 240, easing: 'cubic-bezier(0.34, 1.56, 0.64, 1)' });
        });
      });
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    initTabs();
    initCounters();
    initExpandingCards();
    initMagneticButtons();
    initSpotlight();
    initIconMorphing();
    initExpandingButtons();
    initAnimatedSorting();
    initDragAndDrop();
    initSwitchUndo();
  });
})();
