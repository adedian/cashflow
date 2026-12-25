<?php
/** @var array $coa @var int $sel @var array $blocks @var array $pending @var string $from @var string $to @var bool $lock */
$types = \App\Services\JournalService::TYPES;
$srcLabel = \App\Services\JournalService::SRC_LABEL;
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/journal/ledger')) ?>">
    <div class="field grow"><label for="coa">Akun</label>
      <select class="input" id="coa" name="coa" data-combo data-combo-placeholder="Semua akun — ketik untuk mencari…">
        <option value="semua" <?= $sel === 0 ? 'selected' : '' ?>>Semua akun</option>
        <?php foreach ($coa as $id => $c): ?><option value="<?= (int) $id ?>" <?= $sel === (int) $id ? 'selected' : '' ?>><?= e($c['code'] . ' — ' . $c['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="from">Dari</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="to">Sampai</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field" style="flex:0 0 auto"><button class="btn" type="submit" data-no-lock>Tampilkan</button></div>
  </form>
  <?php if ($lock): ?><p class="help mb-0 mt-1">Tutup bulan aktif: periode dikunci ke bulan berjalan.</p><?php endif; ?>
</section>

<?php require __DIR__ . '/_pending.php'; ?>
<?php if (!$blocks): ?><section class="card mt-2"><p class="muted mb-0">Tidak ada saldo maupun mutasi pada periode ini.</p></section><?php endif; ?>
<?php if ($blocks): ?><div class="jr-scroll mt-2"><?php endif; ?>
<?php foreach ($blocks as $led): $c = $led['coa']; ?>
<section class="card card-flush jr-list mt-2">
  <div class="card-head"><div><h2><?= e($c['code'] . ' — ' . $c['name']) ?></h2><span class="muted" style="font-size:12.5px"><?= e($types[$c['type']] ?? $c['type']) ?> · saldo normal <?= \App\Services\JournalService::normalDebit($c) ? 'debit' : 'kredit' ?></span></div></div>
  <div class="table-wrap"><table class="tbl">
    <?php if ($sel === 0): /* lebar kolom sama di semua akun */ ?><colgroup><col style="width:8%"><col style="width:9%"><col style="width:8%"><col style="width:39%"><col style="width:12%"><col style="width:12%"><col style="width:12%"></colgroup><?php endif; ?>
    <thead><tr><th>Tanggal</th><th>Bukti</th><th>Sumber</th><th>Keterangan</th><th class="r">Debit</th><th class="r">Kredit</th><th class="r">Saldo</th></tr></thead>
    <tbody>
      <tr class="group"><td colspan="6">Saldo awal (sebelum <?= e(fmt_date($from)) ?>)</td><td class="r num"><?= e(money($led['opening'])) ?></td></tr>
      <?php foreach ($led['rows'] as $r): ?>
      <tr>
        <td class="nowrap"><?= e(fmt_date($r['date'])) ?></td>
        <td class="nowrap"><?php if ($r['ref']): ?><a href="<?= e(url($r['ref'])) ?>"><?= e($r['code'] ?: '—') ?></a><?php else: ?><?= e($r['code'] ?: '') ?><?php endif; ?></td>
        <td><?= e($srcLabel[$r['src']] ?? $r['src']) ?></td>
        <td><?= e($r['desc']) ?></td>
        <td class="r num"><?= bccomp($r['d'], '0', 2) > 0 ? e(money($r['d'], false)) : '' ?></td>
        <td class="r num"><?= bccomp($r['c'], '0', 2) > 0 ? e(money($r['c'], false)) : '' ?></td>
        <td class="r num"><?= e(money($r['bal'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$led['rows']): ?><tr><td colspan="7" class="muted">Tidak ada mutasi pada periode ini.</td></tr><?php endif; ?>
      <tr class="tot<?= $sel !== 0 ? ' jr-sum' : '' ?>"><td colspan="4"><b>Total mutasi / saldo akhir</b></td><td class="r num"><b><?= e(money($led['debit'], false)) ?></b></td><td class="r num"><b><?= e(money($led['credit'], false)) ?></b></td><td class="r num"><b><?= e(money($led['closing'])) ?></b></td></tr>
    </tbody></table></div>
</section>
<?php endforeach; ?>
<?php if ($blocks): ?></div><?php endif; ?>
