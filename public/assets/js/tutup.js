/* "Tutup bulan" Piutang Proyek (seperti Piutang Usaha Cashflow MRB): pilih dulu bulan di filter Bulan, lalu centang Tutup bulan.
   Bulan terpilih disimpan di cookie browser ini (nama di data-cookie), server mengunci daftar ke bulan itu sampai centang dihilangkan. */
(function () {
  'use strict';
  var H = window.HME;
  var box = document.getElementById('tutupBox'), tb = document.getElementById('tutupBulan');
  if (!box || !tb) return;
  var cookie = box.getAttribute('data-cookie');

  function setCookie(val) {
    var path = '/';
    try { path = new URL(H.url('/'), window.location.href).pathname; } catch (x) { /* pakai akar */ }
    document.cookie = cookie + '=' + val + '; path=' + path + '; max-age=' + (val ? 60 * 60 * 24 * 400 : 0) + '; SameSite=Lax';
  }
  function warn(msg) { H.toast(msg, 'error', 4500); tb.checked = false; }

  tb.addEventListener('change', function () {
    if (!tb.checked) { setCookie(''); window.location.reload(); return; }
    var sel = H.ym ? H.ym.selected() : { shown: [], total: 0 };
    if (!sel.shown.length) { warn('Pilih dulu bulan yang mau ditutup di filter Bulan.'); return; }
    if (sel.shown.length >= sel.total) { warn('Semua bulan sedang tampil. Pilih dulu bulan yang mau ditutup di filter Bulan, lalu centang Tutup bulan.'); return; }
    setCookie(sel.shown.join(','));
    window.location.reload();
  });
})();
