(function () {
  'use strict';
  var H = window.HME;
  var res = document.getElementById('fcResults');
  var form = document.getElementById('fcFilter');
  var seq = 0;
  // status progres Invoice Belum Terbit (Not started / In progress): ganti pilihan langsung disimpan
  document.addEventListener('change', function (e) {
    var sel = e.target;
    if (!sel || !sel.matches || !sel.matches('select[data-work-status]')) { return; }
    sel.className = 'fc-work fc-work-' + sel.value;
    if (sel.form) { sel.form.submit(); sel.disabled = true; }   // dinonaktifkan setelah submit (select disabled tidak ikut terkirim)
  });

  function get(q, notify) {
    var n = ++seq;
    return fetch(H.url('/forecast') + '?' + q + (q ? '&' : '') + 'partial=1', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.text() : null; })
      .then(function (html) {
        if (html === null || n !== seq) { return; }   // abaikan respons usang (filter berubah lagi)
        res.innerHTML = html;
        res.setAttribute('data-query', q);
        if (notify) { H.toast('Proyeksi diperbarui.', 'info', 2500); }
      })
      .catch(function () { /* coba lagi pada perubahan berikutnya */ });
  }

  // filter: perubahan langsung memperbarui daftar (tanpa muat ulang halaman); tanpa JS tetap bisa lewat tombol Terapkan
  function queryOf() {
    var p = new URLSearchParams();
    Array.prototype.forEach.call(form.elements, function (el) {
      if (el.name && el.value !== '' && el.type !== 'submit') { p.append(el.name, el.value); }
    });
    return p.toString();
  }
  function apply() {
    var q = queryOf();
    if (window.history && history.replaceState) { history.replaceState(null, '', H.url('/forecast') + (q ? '?' + q : '')); }
    get(q, false);
  }
  if (form && res) {
    form.addEventListener('submit', function (ev) { ev.preventDefault(); apply(); });
    ['from', 'to', 'kategori', 'jenis', 'status'].forEach(function (n) {
      if (form.elements[n]) { form.elements[n].addEventListener('change', apply); }
    });
    if (form.elements.q) { form.elements.q.addEventListener('input', H.debounce(apply, 300)); }
  }

  if (res && H.live) {
    // proyeksi bergantung pada saldo bank (transaksi) dan item proyeksi
    H.live.on(['forecast', 'transactions', 'invoices'], function () {
      get(res.getAttribute('data-query') || '', true);
    });
  }
})();
