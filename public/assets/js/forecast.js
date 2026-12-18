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
        syncAutoPeriod();
        if (notify) { H.toast('Proyeksi diperbarui.', 'info', 2500); }
      })
      .catch(function () { /* coba lagi pada perubahan berikutnya */ });
  }

  // filter: perubahan langsung memperbarui daftar (tanpa muat ulang halaman); tanpa JS tetap bisa lewat tombol Terapkan
  // Periode "dari" otomatis (tanggal item terawal yang masih ada, seperti Cashflow MRB) selama pengguna belum mengubah tanggalnya sendiri
  var autoPeriod = !!form && form.getAttribute('data-auto-period') === '1';
  function syncAutoPeriod() {
    var m = autoPeriod && document.getElementById('fcAutoPeriod');
    if (!m || !form) { return; }
    if (form.elements.from) { form.elements.from.value = m.getAttribute('data-from') || ''; }
    if (form.elements.to) { form.elements.to.value = m.getAttribute('data-to') || ''; }
  }
  function queryOf() {
    var p = new URLSearchParams();
    Array.prototype.forEach.call(form.elements, function (el) {
      if (autoPeriod && (el.name === 'from' || el.name === 'to')) { return; }   // masih otomatis: server menghitung ulang periodenya
      // from/to kosong tetap dikirim = semua tanggal (bukan periode otomatis)
      if (el.name && (el.value !== '' || el.name === 'from' || el.name === 'to') && el.type !== 'submit' && el.type !== 'checkbox') { p.append(el.name, el.value); }
    });
    return p.toString();
  }
  function apply() {
    var q = queryOf();
    if (window.history && history.replaceState) { history.replaceState(null, '', H.url('/forecast') + (q ? '?' + q : '')); }
    get(q, false);
  }
  if (form && res) {
    syncAutoPeriod();   // peramban kadang memulihkan isian lama saat muat ulang / kembali: samakan dengan item teratas
    window.addEventListener('pageshow', syncAutoPeriod);
    form.addEventListener('submit', function (ev) { ev.preventDefault(); apply(); });
    ['from', 'to', 'kategori', 'jenis', 'status'].forEach(function (n) {
      if (form.elements[n]) { form.elements[n].addEventListener('change', function () { if (n === 'from' || n === 'to') { autoPeriod = false; } apply(); }); }
    });
    if (form.elements.q) { form.elements.q.addEventListener('input', H.debounce(apply, 300)); }

    /* "Tutup bulan" (hanya Super Admin), seperti Cashflow MRB: isi dulu Periode dari & Sampai, lalu centang -> rentang itu disimpan di server
       dan dikunci untuk semua akun lain (Viewer, Accounting) di daftar & cetak Proyeksi. Super Admin sendiri tidak dibatasi. */
    var tb = document.getElementById('tutupBulan');
    if (tb) {
      tb.addEventListener('change', function () {
        var fd = new FormData(); fd.append('on', tb.checked ? '1' : '0');
        if (tb.checked) {
          var a = form.elements.from ? form.elements.from.value : '', b = form.elements.to ? form.elements.to.value : '';
          if (!a || !b) {
            tb.checked = false;
            H.toast('Isi dulu tanggal Periode dari dan Sampai di filter, lalu centang Tutup bulan.', 'error', 4500);
            return;
          }
          fd.append('from', a); fd.append('to', b);
        }
        tb.disabled = true;
        H.api('/forecast/tutup-bulan', { method: 'POST', form: fd }).then(function (j) {
          tb.disabled = false;
          if (!j || !j.ok) { tb.checked = !tb.checked; H.toast((j && j.error) || 'Gagal mengubah Tutup bulan.', 'error'); return; }
          H.toast(tb.checked ? 'Tutup bulan Proyeksi aktif untuk akun selain Super Admin.' : 'Tutup bulan Proyeksi dinonaktifkan.', 'success', 3500);
        });
      });
    }
  }

  // centang "Tidak dihitung" per baris (Super Admin): baris tetap tampil tetapi nominalnya tidak masuk saldo/total proyeksi
  document.addEventListener('change', function (e) {
    var cb = e.target;
    if (!cb || !cb.matches || !cb.matches('input.fc-off-cb')) { return; }
    var fd = new FormData(); fd.append('off', cb.checked ? '1' : '0');
    cb.disabled = true;
    H.api('/forecast/calc/' + cb.getAttribute('data-calc') + '/' + cb.getAttribute('data-id'), { method: 'POST', form: fd }).then(function (j) {
      if (!j || !j.ok) { cb.disabled = false; cb.checked = !cb.checked; H.toast((j && j.error) || 'Gagal menyimpan.', 'error'); return; }
      get((res && res.getAttribute('data-query')) || '', false).then(function () { H.toast(cb.checked ? 'Baris tidak ikut dihitung.' : 'Baris ikut dihitung lagi.', 'success', 2500); });
    });
  });

  if (res && H.live) {
    // proyeksi bergantung pada saldo bank (transaksi) dan item proyeksi
    H.live.on(['forecast', 'transactions', 'invoices'], function () {
      get(res.getAttribute('data-query') || '', true);
    });
  }
})();
