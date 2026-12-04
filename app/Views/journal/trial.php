<?php
/** @var array $t @var string $from @var string $to @var bool $lock */
$types = \App\Services\JournalService::TYPES;
$m = static fn($v) => bccomp((string) $v, '0', 2) === 0 ? '' : money($v, false);
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/journal/trial')) ?>">
    <div class="field"><label for="from">Dari</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="to">Sampai</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field" style="flex:0 0 auto"><button class="btn" type="submit" data-no-lock>Tampilkan</button></div>
  </form>
  <?php if ($lock): ?><p class="help mb-0 mt-1">Tutup bulan aktif: periode dikunci ke bulan berjalan.</p><?php endif; ?>
</section>

<?php if ($t['unmapped']): ?><div class="alert alert-warn mt-2">Ada jurnal yang jatuh ke akun sementara <b>9-9999 Belum Dipetakan</b>. Lengkapi pemetaan rekening &amp; kategori di tab Daftar Akun (Super Admin).</div><?php endif; ?>
<div class="alert <?= $t['balanced'] ? 'alert-ok' : 'alert-danger' ?> mt-2"><?= $t['balanced'] ? 'Neraca saldo seimbang: total debit = total kredit.' : 'Neraca saldo TIDAK seimbang — periksa jurnal manual / pemetaan akun.' ?></div>

<section class="card card-flush mt-2">
  <div class="table-wrap"><table class="tbl">
    <thead>
      <tr><th rowspan="2">Akun</th><th rowspan="2">Jenis</th><th class="r" colspan="2">Saldo awal</th><th class="r" colspan="2">Mutasi periode</th><th class="r" colspan="2">Saldo akhir</th></tr>
      <tr><th class="r">Debit</th><th class="r">Kredit</th><th class="r">Debit</th><th class="r">Kredit</th><th class="r">Debit</th><th class="r">Kredit</th></tr>
    </thead>
    <tbody>
      <?php foreach ($t['rows'] as $r): ?>
      <tr>
        <td><a href="<?= e(url('/journal/ledger?coa=' . (int) $r['id'] . '&from=' . $from . '&to=' . $to)) ?>"><span class="muted"><?= e($r['code']) ?></span> <?= e($r['name']) ?></a></td>
        <td><?= e($types[$r['type']] ?? $r['type']) ?></td>
        <td class="r num"><?= e($m($r['od'])) ?></td><td class="r num"><?= e($m($r['oc'])) ?></td>
        <td class="r num"><?= e($m($r['d'])) ?></td><td class="r num"><?= e($m($r['c'])) ?></td>
        <td class="r num"><?= e($m($r['ed'])) ?></td><td class="r num"><?= e($m($r['ec'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$t['rows']): ?><tr><td colspan="8" class="muted">Belum ada data jurnal.</td></tr><?php endif; ?>
      <tr class="tot"><td colspan="2"><b>Total</b></td>
        <?php foreach (['od', 'oc', 'd', 'c', 'ed', 'ec'] as $k): ?><td class="r num"><b><?= e(money($t['sum'][$k], false)) ?></b></td><?php endforeach; ?></tr>
    </tbody></table></div>
</section>
