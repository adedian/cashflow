/* Jurnal manual: tambah/hapus baris, total & selisih debit-kredit otomatis (server memvalidasi ulang) */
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
  recalc();
})();
