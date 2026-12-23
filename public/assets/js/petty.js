/* Kas Kecil: daftar menyegar sendiri saat Transaksi berubah; formulir (jenis catatan), uraian banyak baris + total otomatis, pratinjau kode bukti otomatis */
(function () {
  'use strict';
  var H = window.HME;

  /* --- daftar: kartu & buku dimuat ulang begitu ada perubahan data (mis. transaksi berkategori Kas Kecil baru disimpan); filter & saldo awal tidak disentuh --- */
  if (document.getElementById('pcBook') && H.live) {
    var busy = false, again = false;
    var reload = function () {
      if (busy) { again = true; return; }
      busy = true;
      fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.ok ? r.text() : null; })
        .then(function (html) {
          if (html === null) return;
          var doc = new DOMParser().parseFromString(html, 'text/html'), changed = false;
          ['pcStats', 'pcBook'].forEach(function (id) {
            var cur = document.getElementById(id), next = doc.getElementById(id);
            if (cur && next && cur.innerHTML !== next.innerHTML) { cur.innerHTML = next.innerHTML; changed = true; }
          });
          if (changed) H.toast('Data Kas Kecil diperbarui.', 'info', 2500);
        })
        .catch(function () { /* koneksi terputus: coba lagi pada perubahan berikutnya */ })
        .then(function () { busy = false; if (again) { again = false; reload(); } });
    };
    H.live.on(['transactions', 'master'], reload);
  }

  var form = document.getElementById('pettyForm');
  if (!form) return;
  var kindEl = function () {
    var r = form.querySelector('input[name="kind"]:checked');
    if (r) return r.value;
    var h = document.getElementById('pcKind');
    return h ? h.value : 'expense';
  };
  var vc = document.getElementById('voucher_code'), dt = document.getElementById('entry_date'), timer = null;
  var refresh = function () {
    if (!vc || vc.getAttribute('data-vc-preview') !== '1') return;
    if (!dt || !dt.value) { vc.value = ''; return; }
    H.api('/petty-cash/voucher-next?kind=' + encodeURIComponent(kindEl()) + '&date=' + encodeURIComponent(dt.value)).then(function (j) { vc.value = (j && j.ok && j.code) ? j.code : ''; });
  };
  var later = function () { clearTimeout(timer); timer = setTimeout(refresh, 150); };
  Array.prototype.forEach.call(form.querySelectorAll('input[name="kind"]'), function (r) { r.addEventListener('change', later); });
  if (dt) { dt.addEventListener('change', later); dt.addEventListener('input', later); }
  refresh();

  /* --- uraian banyak baris (uraian + kategori + proyek + jumlah), total otomatis. Server memvalidasi ulang. --- */
  var num = function (v) { v = String(v || '').replace(/Rp|\s/g, ''); if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(v)) v = v.replace(/\./g, '').replace(',', '.'); else v = v.replace(',', '.'); var f = parseFloat(v); return isNaN(f) ? null : f; };
  var box = document.getElementById('pcLineRows'), tpl = document.getElementById('pcLineTpl'), addBtn = document.getElementById('pcLineAdd'), totalEl = document.getElementById('pcTotal');
  if (box && tpl) {
    var max = parseInt(document.getElementById('pcLines').getAttribute('data-max'), 10) || 30;
    var recalc = function () {
      var t = 0;
      Array.prototype.forEach.call(box.querySelectorAll('.line-amt'), function (i) { var n = num(i.value); if (n !== null) t += n; });
      t = Math.round(t * 100) / 100;
      if (totalEl) { totalEl.value = t.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); totalEl.classList.toggle('neg', t < 0); }
      if (addBtn) addBtn.disabled = box.querySelectorAll('.line-row').length >= max;
    };
    box.addEventListener('input', function (e) { if (e.target.classList.contains('line-amt')) recalc(); });
    box.addEventListener('focusout', function (e) {
      var amt = e.target;
      if (!amt.classList || !amt.classList.contains('line-amt')) return;
      var s = amt.value.trim().replace(/Rp|\s/g, '');
      if (/^-?\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(s)) return;   // sudah format Indonesia
      if (/^-?\d+(\.\d{1,2})?$/.test(s)) {
        var neg = s[0] === '-'; if (neg) s = s.slice(1);
        var p = s.split('.'), i = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        amt.value = (neg ? '-' : '') + i + (p[1] ? ',' + p[1] : '');
      }
      recalc();
    });
    box.addEventListener('click', function (e) {
      var del = e.target.closest ? e.target.closest('[data-line-del]') : null;
      if (!del) return;
      var row = del.closest('.line-row');
      if (box.querySelectorAll('.line-row').length > 1) { row.parentNode.removeChild(row); }
      else {
        Array.prototype.forEach.call(row.querySelectorAll('input'), function (i) { i.value = ''; });
        Array.prototype.forEach.call(row.querySelectorAll('select'), function (s) { s.value = ''; s.dispatchEvent(new Event('change', { bubbles: true })); });
      }
      recalc();
    });
    if (addBtn) addBtn.addEventListener('click', function () {
      if (box.querySelectorAll('.line-row').length >= max) return;
      box.appendChild(tpl.content.cloneNode(true));
      if (window.HMECombo) window.HMECombo.scan(box.lastElementChild);   // dropdown kategori/proyek baris baru = kotak pencarian juga
      recalc();
      box.lastElementChild.querySelector('.line-desc').focus();
    });
    recalc();

    /* --- ketik nama di dropdown Kategori / Proyek → "+ Tambah “…” sebagai baru": simpan ke master lalu langsung dipilih di baris tsb. --- */
    var cfg = { category: { url: '/api/categories', cls: '.line-cat' }, project: { url: '/api/projects', cls: '.line-proj' } };
    var addOpt = function (root, sel, id, name, groupLabel) {
      Array.prototype.forEach.call(root.querySelectorAll(sel), function (s) {
        if (Array.prototype.some.call(s.options, function (o) { return o.value === String(id); })) return;
        var host = s;
        if (groupLabel) {
          host = null;
          Array.prototype.forEach.call(s.querySelectorAll('optgroup'), function (g) { if (g.label === groupLabel) host = g; });
          if (!host) { host = document.createElement('optgroup'); host.label = groupLabel; s.appendChild(host); }
        }
        host.appendChild(new Option(name, String(id)));
      });
    };
    box.addEventListener('combo:create', function (e) {
      var s = e.target, row = s.closest ? s.closest('.line-row') : null;
      var what = s.classList && s.classList.contains('line-cat') ? 'category' : s.classList && s.classList.contains('line-proj') ? 'project' : '';
      var name = String((e.detail && e.detail.name) || '').replace(/\s+/g, ' ').trim();
      if (!what || !row || !name) return;
      var c = cfg[what], form = new URLSearchParams({ name: name });
      // jenis kategori mengikuti catatan: penerimaan lain → Pendapatan, pengeluaran → Biaya (dapat diubah di Master Data → Kategori)
      if (what === 'category') form.set('dir', kindEl() === 'other_in' ? 'in' : 'out');
      H.api(c.url, { method: 'POST', form: form }).then(function (j) {
        if (!j || !j.ok) { if (H.toast) H.toast((j && j.error) || 'Gagal menambahkan.', 'error', 4000); return; }
        var group = what === 'category' ? j.kind_label : null;
        addOpt(box, c.cls, j.id, j.name, group); addOpt(tpl.content, c.cls, j.id, j.name, group);
        var target = row.querySelector(c.cls);
        if (target) { target.value = String(j.id); target.dispatchEvent(new Event('change', { bubbles: true })); }
        if (H.toast) H.toast(j.created ? '“' + j.name + '” ditambahkan ke master.' : '“' + j.name + '” sudah ada — dipilih.', 'success', 2500);
      }).catch(function () { if (H.toast) H.toast('Koneksi terputus — gagal menambahkan.', 'error', 4000); });
    });
  }
})();
