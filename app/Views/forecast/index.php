<?php /** @var array $months @var array $chain @var string $startBalance @var ?string $asOf @var bool $isAdmin @var array $f @var array $catOpts */
$autoPeriod = !empty($autoPeriod);   // periode bawaan otomatis (tanggal item terawal yang masih ada): tidak dikunci ke query, dihitung ulang tiap refresh
$fq = qs_merge($autoPeriod ? array_diff_key(\App\Controllers\ForecastController::queryOf($f), ['from' => 1, 'to' => 1]) : \App\Controllers\ForecastController::queryOf($f), ['riwayat' => !empty($history) ? '1' : null]);
$lock = !empty($f['tutupLock']);
?>
<section class="card fc-filter-card no-print">
  <form class="filters fc-filters" method="get" action="<?= e(url('/forecast')) ?>" id="fcFilter" data-auto-period="<?= $autoPeriod ? '1' : '0' ?>" role="search" aria-label="Filter Proyeksi">
    <?php if (!empty($history)): ?><input type="hidden" name="riwayat" value="1"><?php endif; ?>
    <div class="field grow"><label for="fq">Cari</label><input class="input" type="search" id="fq" name="q" autocomplete="off" value="<?= e($f['q']) ?>" placeholder="Uraian, rekening, nama, nominal…" maxlength="100"></div>
    <div class="field"><label for="ffrom">Periode dari</label><input class="input" type="date" id="ffrom" name="from" autocomplete="off" value="<?= e($f['from']) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="fto">Sampai</label><input class="input" type="date" id="fto" name="to" autocomplete="off" value="<?= e($f['to']) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="fkat">Kategori</label>
      <select class="input" id="fkat" name="kategori" data-no-combo><option value="">Semua</option>
        <?php foreach ($catOpts as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $f['kategori'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="fjenis">Jenis</label>
      <select class="input" id="fjenis" name="jenis" data-no-combo>
        <option value="">Semua</option>
        <option value="in" <?= $f['jenis'] === 'in' ? 'selected' : '' ?>>Penerimaan</option>
        <option value="out" <?= $f['jenis'] === 'out' ? 'selected' : '' ?>>Pengeluaran</option>
      </select></div>
    <div class="field"><label for="fstatus">Status</label>
      <select class="input" id="fstatus" name="status" data-no-combo><option value="">Semua</option>
        <?php foreach (\App\Controllers\ForecastController::FILTER_STATUS as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
      </select></div>
    <?php if ($isAdmin): ?>
    <div class="field" style="flex:0 0 auto;justify-content:flex-end">
      <?php $tutupInfo = !empty($f['tutup']) && $f['tutup_from'] !== '' ? 'Aktif: ' . date('d/m/Y', strtotime($f['tutup_from'])) . ' s.d. ' . date('d/m/Y', strtotime($f['tutup_to'])) . '. ' : ''; ?>
      <label class="check" id="tutupBox" title="<?= e($tutupInfo) ?>Tentukan dulu Periode dari s.d. Sampai, lalu centang Tutup bulan: Proyeksi terkunci pada rentang itu untuk SEMUA akun (Viewer &amp; Accounting) kecuali Super Admin. Tetap aktif walau aplikasi ditutup, sampai centang dihilangkan."><input type="checkbox" id="tutupBulan" <?= !empty($f['tutup']) ? 'checked' : '' ?>><b>Tutup bulan</b></label>
    </div>
    <?php endif; ?>
    <div class="field fc-filter-btns">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/forecast')) ?>" id="fcReset">Reset</a>
    </div>
  </form>
</section>
<div id="fcResults" data-query="<?= e($fq) ?>">
  <?= \App\Core\View::partial('forecast/_list', get_defined_vars()) ?>
</div>
