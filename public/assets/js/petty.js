/* Kas Kecil: formulir (tampil/sembunyikan isian menurut jenis) + pratinjau kode bukti otomatis */
(function () {
  'use strict';
  var H = window.HME;
  var form = document.getElementById('pettyForm');
  if (!form) return;
  var kindEl = function () {
    var r = form.querySelector('input[name="kind"]:checked');
    if (r) return r.value;
    var h = document.getElementById('pcKind');
    return h ? h.value : 'expense';
  };
  var applyKind = function () {
    var k = kindEl();
    Array.prototype.forEach.call(form.querySelectorAll('[data-kind-only]'), function (el) {
      var on = el.getAttribute('data-kind-only').split(' ').indexOf(k) !== -1;
      el.hidden = !on;
      Array.prototype.forEach.call(el.querySelectorAll('input,select,textarea'), function (i) { if (!i.hasAttribute('data-keep-disabled')) i.disabled = !on || i.hasAttribute('data-locked'); });
    });
  };
  /* kolom terkunci (isi ulang yang diubah): tetap tidak dikirim kecuali memang tidak disabled oleh server */
  Array.prototype.forEach.call(form.querySelectorAll('[disabled]'), function (i) { i.setAttribute('data-locked', '1'); });

  var vc = document.getElementById('voucher_code'), dt = document.getElementById('entry_date'), timer = null;
  var refresh = function () {
    if (!vc || vc.getAttribute('data-vc-preview') !== '1') return;
    if (!dt || !dt.value) { vc.value = ''; return; }
    H.api('/petty-cash/voucher-next?kind=' + encodeURIComponent(kindEl()) + '&date=' + encodeURIComponent(dt.value)).then(function (j) { vc.value = (j && j.ok && j.code) ? j.code : ''; });
  };
  var later = function () { clearTimeout(timer); timer = setTimeout(refresh, 150); };
  Array.prototype.forEach.call(form.querySelectorAll('input[name="kind"]'), function (r) { r.addEventListener('change', function () { applyKind(); later(); }); });
  if (dt) { dt.addEventListener('change', later); dt.addEventListener('input', later); }
  applyKind();
  refresh();
})();
