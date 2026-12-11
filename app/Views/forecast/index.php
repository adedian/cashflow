<?php /** @var array $months @var array $chain @var string $startBalance @var ?string $asOf @var bool $isAdmin @var array $f @var array $catOpts */
$fq = qs_merge(array_filter($f, static fn($v) => $v !== ''), ['riwayat' => !empty($history) ? '1' : null]);
?>
<section class="card fc-filter-card no-print">
  <form class="filters fc-filters" method="get" action="<?= e(url('/forecast')) ?>" id="fcFilter" role="search" aria-label="Filter Proyeksi">
    <?php if (!empty($history)): ?><input type="hidden" name="riwayat" value="1"><?php endif; ?>
    <div class="field grow"><label for="fq">Cari</label><input class="input" type="search" id="fq" name="q" autocomplete="off" value="<?= e($f['q']) ?>" placeholder="Uraian, rekening, nama, nominal…" maxlength="100"></div>
    <div class="field"><label for="ffrom">Periode dari</label><input class="input" type="date" id="ffrom" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="field"><label for="fto">Sampai</label><input class="input" type="date" id="fto" name="to" value="<?= e($f['to']) ?>"></div>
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
    <div class="field fc-filter-btns">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/forecast')) ?>" id="fcReset">Reset</a>
    </div>
  </form>
</section>
<div id="fcResults" data-query="<?= e($fq) ?>">
  <?= \App\Core\View::partial('forecast/_list', get_defined_vars()) ?>
</div>
