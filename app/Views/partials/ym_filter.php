<?php /** Pemilih bulan ala kalender untuk daftar yang dikelompokkan per bulan (Piutang Proyek). Diatur public/assets/js/ym-filter.js.
 * Kepala = tahun (‹ 2026 ›; klik tahunnya memilih/mengosongkan semua bulan tahun itu), isi = Jan–Des dengan tanda centang; bulan tercentang yang tampil.
 * @var array $groups hasil group_by_month() @var ?string $noneLabel nama kelompok tanpa tanggal */ $noneLabel = $noneLabel ?? 'Tanpa tanggal'; ?>
<?php if (count($groups) > 1):
    $byYear = [];
    foreach ($groups as $ymk => $gg) { $byYear[$ymk === '' ? 'none' : substr((string) $ymk, 0, 4)][(string) $ymk] = count($gg); }
    $noneN = (int) ($byYear['none'][''] ?? 0);
    unset($byYear['none']);
    $years = array_keys($byYear);
    sort($years);   // naik: ‹ = tahun lebih lama, › = lebih baru
    $short = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
?>
  <div class="ym-bar no-print" id="ymBar" role="group" aria-label="Filter bulan" data-years="<?= e(implode(',', $years)) ?>" data-none="<?= e($noneLabel) ?>">
    <span class="muted">Bulan:</span>
    <div class="ym-field">
      <button type="button" class="ym-btn" aria-haspopup="true" aria-expanded="false"><span class="ym-summary">Semua bulan</span><svg class="i i-sm" aria-hidden="true"><use href="#i-chev-d"/></svg></button>
      <div class="ym-pop" hidden>
        <div class="ym-head">
          <button type="button" class="ym-nav" data-ym-nav="-1" aria-label="Tahun sebelumnya"><svg class="i i-sm" aria-hidden="true"><use href="#i-chev-l"/></svg></button>
          <button type="button" class="ym-yearbtn" data-ym-year title="Klik untuk memilih / mengosongkan semua bulan tahun ini"></button>
          <button type="button" class="ym-nav" data-ym-nav="1" aria-label="Tahun berikutnya"><svg class="i i-sm" aria-hidden="true"><use href="#i-chev-r"/></svg></button>
        </div>
        <?php foreach ($years as $yr): ?>
        <div class="ym-months" data-year="<?= e((string) $yr) ?>" hidden>
          <?php for ($mi = 1; $mi <= 12; $mi++): $key = $yr . '-' . str_pad((string) $mi, 2, '0', STR_PAD_LEFT); $n = $byYear[$yr][$key] ?? 0; ?>
          <button type="button" class="ym-m" data-ym="<?= e($key) ?>" aria-pressed="true" <?= $n ? '' : 'disabled' ?> title="<?= e(month_name($mi) . ' ' . $yr . ($n ? ' · ' . $n . ' data' : ' · tidak ada data')) ?>"><svg class="i i-sm ym-tick" aria-hidden="true"><use href="#i-check"/></svg><?= e($short[$mi]) ?></button>
          <?php endfor; ?>
        </div>
        <?php endforeach; ?>
        <?php if ($noneN): ?>
        <button type="button" class="ym-m ym-none" data-ym="none" aria-pressed="true"><svg class="i i-sm ym-tick" aria-hidden="true"><use href="#i-check"/></svg><?= e($noneLabel) ?> <small>(<?= $noneN ?>)</small></button>
        <?php endif; ?>
        <div class="ym-foot">
          <button type="button" class="ym-link" data-ym-allbtn>Tampilkan semua</button>
          <button type="button" class="ym-link" data-ym-now>Bulan ini</button>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>
