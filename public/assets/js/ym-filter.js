/* Pemilih bulan ala kalender untuk daftar yang dikelompokkan per bulan (Piutang Proyek; sama seperti Cashflow MRB).
   Kepala popup = tahun (‹ 2026 ›): klik tahunnya memilih / mengosongkan semua bulan tahun itu; isi = Jan–Des dengan tanda centang.
   Hanya bulan tercentang yang tampil (<section class="m-sec" id="m-YYYY-MM">; "Tanpa tanggal" = m-none). Awalnya semua bulan tampil.
   Keadaan disimpan di sini (bukan di DOM) supaya bertahan saat daftar dimuat ulang otomatis — halaman memanggil HME.ym.apply() setelah mengganti isi daftar. */
(function () {
  'use strict';
  var hiddenYm = {};     // kunci ("2026-11" | "none") -> true bila disembunyikan
  var curYear = null;    // tahun yang sedang ditampilkan di popup
  var isOpen = false;
  var NAMES = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

  function bar() { return document.getElementById('ymBar'); }
  function years(b) { return (b.getAttribute('data-years') || '').split(',').filter(Boolean); }
  function enabledKeys(b) {
    return Array.prototype.map.call(b.querySelectorAll('.ym-m[data-ym]:not(:disabled)'), function (x) { return x.getAttribute('data-ym'); });
  }
  function label(key) { return key === 'none' ? ((bar() && bar().getAttribute('data-none')) || 'Tanpa tanggal') : NAMES[parseInt(key.slice(5), 10) - 1] + ' ' + key.slice(0, 4); }

  function apply() {
    var b = bar();
    if (!b) return;
    Array.prototype.forEach.call(document.querySelectorAll('.m-sec'), function (sec) { sec.hidden = !!hiddenYm[sec.id.replace(/^m-/, '')]; });
    updateStats();
    Array.prototype.forEach.call(b.querySelectorAll('.ym-m[data-ym]'), function (x) { x.setAttribute('aria-pressed', hiddenYm[x.getAttribute('data-ym')] ? 'false' : 'true'); });
    var ys = years(b);
    if (curYear === null || ys.indexOf(curYear) === -1) curYear = ys[ys.length - 1] || null;
    Array.prototype.forEach.call(b.querySelectorAll('.ym-months'), function (p) { p.hidden = p.getAttribute('data-year') !== curYear; });
    var yb = b.querySelector('[data-ym-year]'), idx = ys.indexOf(curYear);
    if (yb) yb.textContent = curYear || '';
    var prev = b.querySelector('[data-ym-nav="-1"]'), next = b.querySelector('[data-ym-nav="1"]');
    if (prev) prev.disabled = idx <= 0;
    if (next) next.disabled = idx === -1 || idx >= ys.length - 1;
    // ringkasan pada tombol
    var keys = enabledKeys(b), shown = keys.filter(function (k) { return !hiddenYm[k]; });
    var sum = b.querySelector('.ym-summary');
    if (sum) sum.textContent = shown.length === keys.length ? 'Semua bulan' : shown.length === 0 ? 'Tidak ada bulan' : shown.length === 1 ? label(shown[0]) : shown.length + ' bulan dipilih';
    var btn = b.querySelector('.ym-btn');
    if (btn) { btn.classList.toggle('part', shown.length !== keys.length); btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false'); }
    var pop = b.querySelector('.ym-pop');
    if (pop) pop.hidden = !isOpen;
  }
  /* Kartu ringkasan di atas daftar (elemen [data-ym-stat="kunci"]) = jumlah subtotal blok bulan yang tampil (section.m-sec[data-st-kunci]).
     Angka dihitung dalam sen (bilangan bulat) lalu ditulis ulang seperti money() di PHP. Elemen [data-ym-money] = format Rupiah, lainnya bilangan. */
  function cents(s) { return Math.round(parseFloat(s || '0') * 100) || 0; }
  function fmtMoney(c) {
    var neg = c < 0; c = Math.abs(c);
    var whole = Math.floor(c / 100), dec = c % 100;
    var out = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + (dec < 10 ? '0' : '') + dec;
    return (neg && c !== 0 ? '-' : '') + 'Rp ' + out;
  }
  function updateStats() {
    var els = document.querySelectorAll('[data-ym-stat]');
    if (!els.length) return;
    var secs = Array.prototype.filter.call(document.querySelectorAll('.m-sec[data-st-n]'), function (s) { return !s.hidden; });
    var sums = {};
    function sumOf(k) {
      if (!(k in sums)) sums[k] = secs.reduce(function (t, s) { return t + cents(s.getAttribute('data-st-' + k)); }, 0);
      return sums[k];
    }
    Array.prototype.forEach.call(els, function (el) {
      var k = el.getAttribute('data-ym-stat');
      if (el.getAttribute('data-ym-agg') === 'max') {   // nilai tertinggi (mis. Pinjaman terlama), bukan jumlah; blok tanpa nilai diabaikan
        var vals = secs.map(function (s) { return s.getAttribute('data-st-' + k); }).filter(function (v) { return v !== null && v !== ''; }).map(Number);
        el.textContent = vals.length ? String(Math.max.apply(null, vals)) + (el.getAttribute('data-ym-suffix') || '') : (el.getAttribute('data-ym-empty') || '-');
        return;
      }
      el.textContent = el.hasAttribute('data-ym-money') ? fmtMoney(sumOf(k)) : Math.round(sumOf(k) / 100).toLocaleString('id-ID');
      var nk = el.getAttribute('data-ym-neg-if');   // warna merah hanya bila statistik lain > 0 (mis. Terlambat)
      if (nk) el.classList.toggle('neg', sumOf(nk) > 0);
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-ym-hide-zero]'), function (c) {
      var k = c.getAttribute('data-ym-hide-zero');
      c.hidden = !secs.some(function (s) { return cents(s.getAttribute('data-st-' + k)) > 0; });
    });
  }
  function setOpen(v) { isOpen = v; apply(); }

  document.addEventListener('click', function (ev) {
    var t = ev.target, b = bar();
    if (!b || !t.closest) return;
    var el;
    if (t.closest('.ym-btn')) { setOpen(!isOpen); return; }
    if ((el = t.closest('[data-ym-nav]'))) {
      var ys = years(b), i = ys.indexOf(curYear) + parseInt(el.getAttribute('data-ym-nav'), 10);
      if (i >= 0 && i < ys.length) { curYear = ys[i]; apply(); }
      return;
    }
    if (t.closest('[data-ym-year]')) {   // klik tahun: semua bulan tahun ini tampil; bila sudah semua, kosongkan
      var ks = Array.prototype.map.call(b.querySelectorAll('.ym-months[data-year="' + curYear + '"] .ym-m:not(:disabled)'), function (x) { return x.getAttribute('data-ym'); });
      var allOn = ks.every(function (k) { return !hiddenYm[k]; });
      ks.forEach(function (k) { if (allOn) hiddenYm[k] = true; else delete hiddenYm[k]; });
      apply();
      return;
    }
    if ((el = t.closest('.ym-m'))) {
      if (el.disabled) return;
      var k = el.getAttribute('data-ym');
      if (hiddenYm[k]) delete hiddenYm[k]; else hiddenYm[k] = true;
      apply();
      return;
    }
    if (t.closest('[data-ym-allbtn]')) { hiddenYm = {}; apply(); return; }
    if (t.closest('[data-ym-now]')) {
      var d = new Date(), key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
      var keys = enabledKeys(b);
      if (keys.indexOf(key) === -1) return;   // bulan ini tidak punya data
      hiddenYm = {};
      keys.forEach(function (x) { if (x !== key) hiddenYm[x] = true; });
      curYear = key.slice(0, 4);
      apply();
      return;
    }
    if (isOpen && !t.closest('.ym-pop')) setOpen(false);
  });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && isOpen) setOpen(false); });
  /* Simpan lewat tombol "Ubah" memuat ulang halaman: pilihan bulan & posisi gulir diingat sekali, lalu dipulihkan. */
  var KEEP = 'hmeYmKeep';
  function scroller() { return document.querySelector('.m-scroll'); }
  function keep() {
    var s = scroller();
    try { sessionStorage.setItem(KEEP, JSON.stringify({ path: location.pathname, hidden: Object.keys(hiddenYm), top: s ? s.scrollTop : 0, y: window.scrollY })); } catch (e) { /* abaikan */ }
  }
  var saved = null;
  try { saved = JSON.parse(sessionStorage.getItem(KEEP) || 'null'); sessionStorage.removeItem(KEEP); } catch (e) { saved = null; }
  if (saved && saved.path === location.pathname) (saved.hidden || []).forEach(function (k) { hiddenYm[k] = true; });
  apply();
  if (saved && saved.path === location.pathname) {
    var sc = scroller();
    if (sc) sc.scrollTop = saved.top || 0;
    window.scrollTo(0, saved.y || 0);
  }
  /* Bulan yang sedang tampil di daftar: {shown: ["2026-01", ...], total: jumlah bulan bertanggal pada daftar}. Dipakai "Tutup bulan". */
  function selected() {
    var all = Array.prototype.filter.call(document.querySelectorAll('.m-sec'), function (s) { return /^m-\d{4}-\d{2}$/.test(s.id); });
    return { shown: all.filter(function (s) { return !s.hidden; }).map(function (s) { return s.id.slice(2); }), total: all.length };
  }
  window.HME.ym = { apply: apply, keep: keep, selected: selected };
})();
