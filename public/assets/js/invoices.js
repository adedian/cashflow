(function () {
  'use strict';
  var H = window.HME;
  var res = document.getElementById('invResults');
  var f = document.getElementById('invFilter');
  if (f && f.elements.status) f.elements.status.addEventListener('change', function () { f.submit(); });
  document.addEventListener('click', function (ev) {
    var tr = ev.target.closest && ev.target.closest('tr[data-href]');
    if (!tr || ev.target.closest('a,button,form,input,select')) return;
    window.location.href = tr.getAttribute('data-href');
  });
  // Tombol "Ubah" per baris Piutang Proyek: No./tanggal Proforma Invoice & Faktur Pajak
  var dm = document.getElementById('docModal');
  if (dm) {
    var df = document.getElementById('docForm');
    document.addEventListener('click', function (ev) {
      var b = ev.target.closest && ev.target.closest('[data-doc-edit]');
      if (!b) return;
      ev.preventDefault();
      df.action = dm.getAttribute('data-action-base') + '/' + b.getAttribute('data-id') + '/docs';
      var qs = new URLSearchParams(res ? res.getAttribute('data-query') || '' : '');
      ['q', 'status', 'page'].forEach(function (k) { df.elements[k].value = qs.get(k) || ''; });
      document.getElementById('docTitle').textContent = 'Ubah · ' + b.getAttribute('data-title');
      df.elements.proforma_no.value = b.getAttribute('data-pno');
      df.elements.proforma_date.value = b.getAttribute('data-pdate');
      df.elements.tax_no.value = b.getAttribute('data-tno');
      df.elements.tax_date.value = b.getAttribute('data-tdate');
      H.openModal('docModal');
    });
    df.addEventListener('submit', function () { if (H.ym) H.ym.keep(); });
  }
  // Form Tambah Invoice: pilihan jenis "Invoice" / "Invoice Belum Terbit" -> jatuh tempo & pembayaran hanya untuk invoice terbit
  var radios = document.querySelectorAll('[data-issue-radio]');
  if (radios.length) {
    var help = document.getElementById('issueHelp');
    var txt = {
      terbit: 'Invoice resmi: tanggal jatuh tempo wajib; masuk daftar piutang dan Proyeksi.',
      belum_terbit: 'Belum diterbitkan: tanggal jatuh tempo tidak wajib, status otomatis “Belum Terbit”, tidak membuat pengingat atau item Proyeksi, dan tidak dihitung sebagai piutang. Terbitkan nanti dari daftar “Invoice Belum Terbit”.'
    };
    var apply = function () {
      var ub = false;
      radios.forEach(function (r) { if (r.checked && r.value === 'belum_terbit') ub = true; });
      ['dueField', 'paidField', 'knownField'].forEach(function (id) {
        var box = document.getElementById(id);
        if (!box) return;
        box.hidden = ub;
        box.querySelectorAll('input').forEach(function (i) { i.disabled = ub; });
      });
      var pr = document.getElementById('projReq'), ps = document.getElementById('project_name'), al = document.getElementById('amountLbl');
      if (pr) pr.hidden = !ub;
      if (ps) ps.required = ub;
      if (al) al.textContent = ub ? 'Nominal Invoice Belum Terbit (Rp)' : 'Nominal tagihan (Rp)';
      var dl = document.getElementById('invDateLbl');
      if (dl) dl.textContent = ub ? 'Estimasi tanggal jatuh tempo' : 'Tanggal invoice';
      if (help) help.textContent = ub ? txt.belum_terbit : txt.terbit;
    };
    radios.forEach(function (r) { r.addEventListener('change', apply); });
    apply();
  }
  // Form Terbitkan Invoice: saldo tersedia mengikuti project yang dipilih; nominal diisi sisa project bila masih kosong
  var ip = document.getElementById('issue_project');
  if (ip) {
    var sv = document.getElementById('saldoView');
    var fmt = function (n) { return 'Rp ' + Number(n).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    ip.addEventListener('change', function () {
      var o = ip.options[ip.selectedIndex];
      if (sv && o) sv.textContent = fmt(o.getAttribute('data-remaining') || '0');
    });
  }
  if (res && H.live) {
    H.live.on(['invoices'], function () {
      var q = res.getAttribute('data-query') || '';
      fetch(H.url('/invoices') + '?' + q + (q ? '&' : '') + 'partial=1', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.ok ? r.text() : null; })
        .then(function (html) { if (html !== null) { res.innerHTML = html; if (H.ym) H.ym.apply(); H.toast('Daftar invoice diperbarui.', 'info', 2500); } })
        .catch(function () { /* coba lagi pada perubahan berikutnya */ });
    });
  }
})();
