<?php /** @var string $cat @var array $ledger @var string $supplier */
$who = ['usaha' => 'Supplier', 'direksi' => 'Direksi', 'lain' => 'Pihak'][$cat];
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/debts/kartu')) ?>" id="debtMonth">
    <input type="hidden" name="category" value="<?= e($cat) ?>">
    <div class="field"><label for="month">Bulan</label><input class="input" type="month" id="month" name="month" value="<?= e($ledger['month']) ?>" required></div>
    <div class="field grow"><label for="supplier"><?= $who ?></label>
      <select class="input" id="supplier" name="supplier">
        <option value="">Semua <?= e(mb_strtolower($who)) ?></option>
        <?php foreach ($ledger['suppliers'] as $n): ?><option value="<?= e($n) ?>" <?= mb_strtolower($n) === mb_strtolower($supplier) ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field" style="flex:0 0 auto"><button class="btn" type="submit" data-no-lock>Tampilkan</button></div>
  </form>
</section>
<?php if (!$ledger['rows']): ?>
<div class="card card-flush"><div class="empty"><svg class="i"><use href="#i-card"/></svg><p>Tidak ada hutang pada bulan ini<?= $supplier !== '' ? ' untuk ' . e($supplier) : '' ?>.</p></div></div>
<?php endif; ?>
<?php foreach ($ledger['rows'] as $row): ?>
<section class="card card-flush mt-2">
  <div class="card-head"><h2><?= e($row['supplier']) ?></h2><span class="muted">Saldo akhir <b class="num"><?= e(money($row['closing'])) ?></b></span></div>
  <div class="table-wrap">
    <table class="tbl stack">
      <thead><tr><th>Tanggal</th><th>No. Ref / Kode Bukti</th><th>Keterangan</th><th class="r">Hutang</th><th class="r">Pembayaran</th><th class="r">Saldo</th></tr></thead>
      <tbody>
        <tr><td data-label="Tanggal" class="nowrap"><?= e(fmt_date($ledger['from'])) ?></td><td></td><td data-label="Keterangan"><b>Saldo awal</b></td><td></td><td></td><td data-label="Saldo" class="r num"><b><?= e(money($row['opening'], false)) ?></b></td></tr>
      <?php foreach ($row['entries'] as $x):
          $href = $x['type'] === 'pay' && $x['tx_id'] ? url('/transactions/' . $x['tx_id']) : url('/debts/' . $x['debt_id']); ?>
        <tr>
          <td data-label="Tanggal" class="nowrap"><?= e(fmt_date($x['date'])) ?></td>
          <td data-label="No. Ref / Bukti"><a href="<?= e($href) ?>"><?= e($x['ref'] !== '' ? $x['ref'] : ($x['type'] === 'pay' ? 'data lama' : 'Lihat')) ?></a></td>
          <td data-label="Keterangan" class="desc"><?= e($x['desc']) ?></td>
          <td data-label="Hutang" class="r num"><?= $x['type'] === 'debt' ? e(money($x['add'], false)) : '' ?></td>
          <td data-label="Pembayaran" class="r num pos"><?= $x['type'] === 'debt' ? '' : e(money($x['type'] === 'pay' ? $x['pay'] : $x['round'], false)) ?></td>
          <td data-label="Saldo" class="r num"><?= e(money($x['balance'], false)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th colspan="3">Saldo akhir per <?= e(fmt_date($ledger['to'])) ?></th><th class="r num"><?= e(money($row['add'], false)) ?></th><th class="r num"><?= e(money(bcadd($row['pay'], $row['round'], 2), false)) ?></th><th class="r num"><?= e(money($row['closing'], false)) ?></th></tr></tfoot>
    </table>
  </div>
</section>
<?php endforeach; ?>
