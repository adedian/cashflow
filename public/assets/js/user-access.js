/* Ubah pengguna: matriks hak akses per pengguna (meniru Edit User di sistem stok).
   Bawaan peran dari #perm-data; baris yang berbeda dari bawaan ditandai kuning; mengganti peran mereset penyesuaian. */
(function () {
  'use strict';
  var dataEl = document.getElementById('perm-data');
  if (!dataEl) return;
  var D = JSON.parse(dataEl.textContent || '{}');
  var roleSel = document.getElementById('roleSelect');
  var toggle = document.getElementById('customizePerms');
  var panel = document.getElementById('permPanel');
  var warn = document.getElementById('permSAWarn');
  var body = document.getElementById('permBody');
  var overrides = {};
  Object.keys(D.overrides || {}).forEach(function (k) { overrides[k] = D.overrides[k]; });

  function base(role, key) { return !!(D.matrix[role] && D.matrix[role][key]); }

  function refresh(reset) {
    var role = roleSel.value;
    var isSA = role === 'super_admin';
    if (reset) overrides = {};
    toggle.disabled = isSA;
    warn.style.display = isSA ? '' : 'none';
    var on = toggle.checked && !isSA;
    panel.style.display = on ? '' : 'none';
    body.querySelectorAll('input[type=checkbox]').forEach(function (cb) {
      var key = cb.getAttribute('data-key');
      var b = base(role, key), ov = overrides[key];
      var eff = ov ? ov === 'allow' : b;
      cb.checked = eff;
      cb.disabled = !on;
      cb.closest('tr').classList.toggle('perm-diff', on && eff !== b);
    });
  }

  roleSel.addEventListener('change', function () { refresh(true); });
  toggle.addEventListener('change', function () { refresh(false); });
  body.addEventListener('change', function (e) {
    if (!e.target.matches('input[type=checkbox]')) return;
    var key = e.target.getAttribute('data-key');
    var b = base(roleSel.value, key);
    if (e.target.checked === b) delete overrides[key]; else overrides[key] = e.target.checked ? 'allow' : 'deny';
    e.target.closest('tr').classList.toggle('perm-diff', e.target.checked !== b);
  });
  refresh(false);
})();
