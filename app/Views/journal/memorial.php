<?php
/** @var array $rows @var string $from @var string $to @var bool $lock @var string $q @var string $status @var array $coa @var string $debit @var string $credit @var int $active */
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/journal/memorial')) ?>">
    <div class="field grow"><label for="q">Cari</label><input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Nomor bukti, keterangan, akun…" maxlength="100"></div>
    <div class="field"><label for="status">Status</label>
      <select class="input" id="status" name="status" data-no-combo>
        <option value="">Semua</option>
        <option value="aktif" <?= $status === 'aktif' ? 'selected' : '' ?>>Aktif</option>
        <option value="batal" <?= $status === 'batal' ? 'selected' : '' ?>>Dibatalkan</option>
      </select></div>
    <div class="field"><label for="from">Dari</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="to">Sampai</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/journal/memorial')) ?>">Reset</a>
    </div>
  </form>
  <?php if ($lock): ?><p class="help mb-0 mt-1">Tutup bulan aktif: periode dikunci ke bulan berjalan (<?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?>).</p><?php endif; ?>
</section>

<div class="jr-scroll mt-2">
<section class="card card-flush jr-list">
  <div class="table-wrap"><table class="tbl jr-tbl">
    <thead><tr><th>Tanggal</th><th>No. bukti</th><th>Keterangan / akun</th><th class="r">Debit</th><th class="r">Kredit</th></tr></thead>
    <?php foreach ($rows as $e): $void = $e['voided_at'] !== null; ?>
    <tbody class="jr-entry<?= $void ? ' muted' : '' ?>">
      <tr class="group">
        <td class="nowrap"><?= e(fmt_date($e['entry_date'])) ?></td>
        <td class="nowrap"><a href="<?= e(url('/journal/' . (int) $e['id'])) ?>"><?= e($e['voucher_code'] ?: '#' . (int) $e['id']) ?></a></td>
        <td colspan="3"><?php if ($void): ?><span class="pill pill-gray">Dibatalkan</span> <?php endif; ?><?= e($e['description']) ?></td>
      </tr>
      <?php foreach ($e['lines'] as $l): $c = $coa[(int) $l['coa_id']] ?? null; $isCr = bccomp((string) $l['credit'], '0', 2) > 0; ?>
      <tr class="jr-line">
        <td></td><td></td>
        <td<?= $isCr ? ' style="padding-left:34px"' : '' ?>><span class="muted"><?= e($c['code'] ?? '?') ?></span> <?= e($c['name'] ?? '(akun dihapus)') ?><?php if ($l['memo']): ?><div class="sub"><?= e($l['memo']) ?></div><?php endif; ?></td>
        <td class="r num"><?= bccomp((string) $l['debit'], '0', 2) > 0 ? e(money($l['debit'], false)) : '' ?></td>
        <td class="r num"><?= $isCr ? e(money($l['credit'], false)) : '' ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tbody><tr><td colspan="5" class="muted">Belum ada jurnal memorial pada periode ini.</td></tr></tbody><?php endif; ?>
    <tfoot><tr class="tot"><td colspan="3"><b>Total (<?= (int) $active ?> jurnal aktif)</b></td><td class="r num"><b><?= e(money($debit, false)) ?></b></td><td class="r num"><b><?= e(money($credit, false)) ?></b></td></tr></tfoot>
  </table></div>
</section>
<p class="help mt-1"><b>Jurnal memorial</b> mencatat transaksi yang tidak memindahkan kas atau bank: pertanggungjawaban bon, akrual, amortisasi, penyusutan, dan koreksi akun. Dasarnya bukti memorial (tombol <b>Cetak bukti</b> di halaman detail). Uang masuk dan keluar tetap dicatat di Transaksi atau Kas Kecil.</p>
</div>
