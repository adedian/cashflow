/* Jurnal memorial: contoh transaksi, tambah/hapus baris, total & selisih debit-kredit otomatis (server memvalidasi ulang) */
(function () {
  'use strict';
  var box = document.getElementById('jlRows');
  if (!box) return;
  var tpl = document.getElementById('jlTpl'), add = document.getElementById('jlAdd');
  var num = function (v) { v = String(v || '').replace(/Rp|\s/g, ''); if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(v)) v = v.replace(/\./g, '').replace(',', '.'); else v = v.replace(',', '.'); var f = parseFloat(v); return isNaN(f) ? 0 : f; };
  var fmt = function (n) { return n.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var recalc = function () {
    var d = 0, c = 0;
    Array.prototype.forEach.call(box.querySelectorAll('.jl-row'), function (r) { d += num(r.querySelector('.jl-d').value); c += num(r.querySelector('.jl-c').value); });
    document.getElementById('jlTd').textContent = fmt(d);
    document.getElementById('jlTc').textContent = fmt(c);
    var diff = Math.round((d - c) * 100) / 100, el = document.getElementById('jlDiff');
    el.textContent = diff === 0 ? (d > 0 ? 'seimbang' : '') : 'selisih ' + fmt(Math.abs(diff)) + (diff > 0 ? ' (kurang kredit)' : ' (kurang debit)');
    el.className = diff === 0 ? 'pos' : 'neg';
  };
  box.addEventListener('input', function (e) {
    var t = e.target, row = t.closest && t.closest('.jl-row');
    if (!row) return;
    /* satu baris hanya debit atau kredit: mengisi salah satu mengosongkan yang lain */
    if (t.classList.contains('jl-d') && t.value.trim() !== '') row.querySelector('.jl-c').value = '';
    if (t.classList.contains('jl-c') && t.value.trim() !== '') row.querySelector('.jl-d').value = '';
    recalc();
  });
  box.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-jl-del]');
    if (!b) return;
    var rows = box.querySelectorAll('.jl-row');
    if (rows.length > 2) { b.closest('.jl-row').remove(); } else { Array.prototype.forEach.call(b.closest('.jl-row').querySelectorAll('input'), function (i) { i.value = ''; }); }
    recalc();
  });
  if (add && tpl) add.addEventListener('click', function () {
    box.appendChild(tpl.content.cloneNode(true));
    if (window.HMECombo) { window.HMECombo.scan(box.lastElementChild); }
    recalc();
  });
  /* contoh transaksi: isi keterangan (bila kosong / masih dari contoh) dan akun baris 1 (debit) & 2 (kredit) */
  var sample = document.getElementById('jrTemplate'), lastDesc = '';
  if (sample) sample.addEventListener('change', function () {
    var o = sample.options[sample.selectedIndex];
    if (!o.value) return;
    document.getElementById('jrHint').textContent = o.getAttribute('data-hint');
    var desc = document.getElementById('description');
    if (desc.value.trim() === '' || desc.value === lastDesc) { desc.value = lastDesc = o.getAttribute('data-desc'); }
    var rows = box.querySelectorAll('.jl-row');
    [o.getAttribute('data-d'), o.getAttribute('data-c')].forEach(function (id, i) {
      var s = rows[i] && rows[i].querySelector('.jl-coa');
      if (s) { s.value = id; s.dispatchEvent(new Event('change', { bubbles: true })); }
    });
  });
  recalc();
})();
