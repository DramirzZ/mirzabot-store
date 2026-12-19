(function () {
  'use strict';

  // Double-submit guard on POST forms
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || String(form.method).toLowerCase() !== 'post') return;
    var btn = form.querySelector('button[type="submit"]');
    if (!btn || btn.dataset.submitted === '1') {
      if (btn && btn.dataset.submitted === '1') e.preventDefault();
      return;
    }
    btn.dataset.submitted = '1';
    btn.classList.add('is-loading');
    setTimeout(function () {
      btn.dataset.submitted = '0';
      btn.classList.remove('is-loading');
    }, 3500);
  });

  // 1-click Obsidian & Crimson <-> Alabaster Light theme toggle
  window.toggleQuickTheme = function () {
    var root = document.documentElement;
    var cur = root.getAttribute('data-theme') || 'crimson';
    var isLight = (cur === 'light' || cur === 'linen' || cur === 'mint' || cur === 'lavender');
    var next = isLight ? 'crimson' : 'light';
    root.setAttribute('data-theme', next);
    root.style.backgroundColor = next === 'light' ? '#F7F8FA' : '#090A0D';
    root.style.colorScheme = next === 'light' ? 'light' : 'dark';
    var mtc = document.getElementById('mtc');
    if (mtc) mtc.content = next === 'light' ? '#F7F8FA' : '#090A0D';
    try { localStorage.setItem('panel-theme', next); } catch (e) {}
  };
})();
