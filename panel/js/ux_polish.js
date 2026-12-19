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
})();
