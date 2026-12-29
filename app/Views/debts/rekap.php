<?php /** @var string $cat @var array $ledger */
$tot = $ledger['tot'];
$hasRound = bccomp($tot['round'], '0', 2) !== 0;
$card = static fn(string $sup) => url('/debts/kartu') . '?' . qs_merge(['category' => $cat, 'month' => $ledger['month'], 'supplier' => $sup]);
$who = ['usaha' => 'Supplier', 'direksi' => 'Direksi', 'lain' => 'Pihak'][$cat];
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/debts/rekap')) ?>" id="debtMonth">
    <input type="hidden" name="category" value="<?= e($cat) ?>">
    <div class="field"><label for="month">Bulan</label><input class="input" type="month" id="month" name="month" value="<?= e($ledger['month']) ?>" required></div>
    <div class="field" style="flex:0 0 auto"><button class="btn" type="submit" data-no-lock>Tampilkan</button></div>
  </form>
</section>
<div class="grid g-4 mb-2">
  <div class="card stat"><div class="k">Saldo awal</div><div class="v num"><?= e(money($tot['opening'])) ?></div><div class="d">per <?= e(fmt_date($ledger['from'])) ?></div></div>
  <div class="card stat"><div class="k">Hutang baru</div><div class="v num"><?= e(money($tot['add'])) ?></div></div>
  <div class="card stat"><div class="k">Pembayaran</div><div class="v num pos"><?= e(money($tot['pay'])) ?></div></div>
  <div class="card stat"><div class="k">Saldo akhir</div><div class="v num neg"><?= e(money($tot['closing'])) ?></div><div class="d">per <?= e(fmt_date($ledger['to'])) ?></div></div>
</div>
<div class="card card-flush">
<?php if (!$ledger['rows']): ?>
  <div class="empty"><svg class="i"><use href="#i-file"/></svg><p>Tidak ada hutang pada bulan ini.</p></div>
<?php else: ?>
  <div class="table-wrap">
    <table class="tbl stack">
      <thead><tr><th><?= $who ?></th><th class="r">Saldo awal</th><th class="r">Hutang baru</th><th class="r">Pembayaran</th><?php if ($hasRound): ?><th class="r">Pembulatan</th><?php endif; ?><th class="r">Saldo akhir</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($ledger['rows'] as $r): ?>
        <tr data-href="<?= e($card($r['supplier'])) ?>">
          <td data-label="<?= $who ?>" class="desc"><a href="<?= e($card($r['supplier'])) ?>" style="color:inherit;font-weight:600"><?= e($r['supplier']) ?></a></td>
          <td data-label="Saldo awal" class="r num"><?= e(money($r['opening'], false)) ?></td>
          <td data-label="Hutang baru" class="r num"><?= e(money($r['add'], false)) ?></td>
          <td data-label="Pembayaran" class="r num"><?= e(money($r['pay'], false)) ?></td>
          <?php if ($hasRound): ?><td data-label="Pembulatan" class="r num"><?= e(money($r['round'], false)) ?></td><?php endif; ?>
          <td data-label="Saldo akhir" class="r num <?= bccomp($r['closing'], '0', 2) > 0 ? 'neg' : '' ?>"><b><?= e(money($r['closing'], false)) ?></b></td>
          <td class="nowrap no-print"><a class="btn btn-ghost btn-sm" href="<?= e($card($r['supplier'])) ?>">Kartu</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th>Total</th><th class="r num"><?= e(money($tot['opening'], false)) ?></th><th class="r num"><?= e(money($tot['add'], false)) ?></th><th class="r num"><?= e(money($tot['pay'], false)) ?></th><?php if ($hasRound): ?><th class="r num"><?= e(money($tot['round'], false)) ?></th><?php endif; ?><th class="r num"><?= e(money($tot['closing'], false)) ?></th><th></th></tr></tfoot>
    </table>
  </div>
<?php endif; ?>
</div>
<p class="help">Saldo akhir = saldo awal + hutang baru − pembayaran. Hutang dihitung pada tanggal transaksinya (bila kosong: tanggal dicatat); pembayaran pada tanggal Mutasi Keluar-nya. Hutang yang dibatalkan dan transaksi yang di-void tidak dihitung.</p>
