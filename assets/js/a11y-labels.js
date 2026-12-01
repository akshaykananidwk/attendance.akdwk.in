/* Links visible <label>s to the form field that follows them (screen readers / tap-to-focus), without changing markup. */
(function () {
  var n = 0;
  function named(e) {
    var id = e.id;
    return e.getAttribute('aria-label') || e.getAttribute('aria-labelledby') || e.closest('label') ||
      (id && document.querySelector('label[for="' + (window.CSS && CSS.escape ? CSS.escape(id) : id) + '"]'));
  }
  function run() {
    document.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]), select, textarea').forEach(function (e) {
      if (named(e)) return;
      var lab = null, p = e.previousElementSibling;
      while (p && !lab) { if (p.tagName === 'LABEL' && !p.htmlFor) lab = p; else if (p.matches('input,select,textarea')) break; p = p.previousElementSibling; }
      if (!lab && e.parentElement) { var l = e.parentElement.querySelector(':scope > label:not([for])'); if (l && e.parentElement.querySelectorAll('input:not([type=hidden]),select,textarea').length === 1) lab = l; }
      if (lab) { if (!e.id) e.id = 'f-auto-' + (++n); lab.htmlFor = e.id; return; }
      var t = e.getAttribute('placeholder') || e.title || (e.name || '').replace(/[_\[\]]+/g, ' ').trim() ||
        (e.tagName === 'SELECT' && e.options.length ? (e.id === 'autoRefresh' ? 'Auto refresh' : e.options[0].text.trim()) : '') || (e.id || '').replace(/([a-z])([A-Z])/g, '$1 $2');
      if (t) e.setAttribute('aria-label', t);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
})();
