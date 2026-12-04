<?php
/** @var array $rows @var string $from @var string $to @var bool $lock @var string $src @var string $q @var array $coa @var string $debit @var string $credit @var int $unmapped @var bool $isAdmin */
$srcLabel = \App\Services\JournalService::SRC_LABEL;
$pill = ['transaksi' => 'pill-blue', 'kaskecil' => 'pill-yellow', 'saldo' => 'pill-gray', 'manual' => 'pill-green'];
?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/journal')) ?>">
    <div class="field grow"><label for="q">Cari</label><input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Kode bukti, keterangan, akun…" maxlength="100"></div>
    <div class="field"><label for="src">Sumber</label>
      <select class="input" id="src" name="src" data-no-combo>
        <option value="">Semua</option>
        <?php foreach ($srcLabel as $k => $l): ?><option value="<?= e($k) ?>" <?= $src === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="from">Dari</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="to">Sampai</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/journal')) ?>">Reset</a>
    </div>
  </form>
  <?php if ($lock): ?><p class="help mb-0 mt-1">Tutup bulan aktif: periode dikunci ke bulan berjalan (<?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?>).</p><?php endif; ?>
</section>

<?php if ($unmapped > 0): ?>
<div class="alert alert-warn mt-2"><?= (int) $unmapped ?> baris jurnal jatuh ke akun sementara <b>9-9999 Belum Dipetakan</b> (rekening / kategori belum dipetakan ke akun).
  <?php if ($isAdmin): ?><a href="<?= e(url('/journal/accounts')) ?>">Lengkapi di Daftar Akun</a>.<?php else: ?>Hubungi Super Admin untuk melengkapi pemetaan.<?php endif; ?></div>
<?php endif; ?>

<section class="card card-flush mt-2">
  <div class="table-wrap"><table class="tbl jr-tbl">
    <thead><tr><th>Tanggal</th><th>Bukti</th><th>Keterangan / akun</th><th class="r">Debit</th><th class="r">Kredit</th></tr></thead>
    <?php foreach ($rows as $e): ?>
    <tbody class="jr-entry">
      <tr class="group">
        <td class="nowrap"><?= e(fmt_date($e['date'])) ?></td>
        <td class="nowrap"><?php if ($e['ref']): ?><a href="<?= e(url($e['ref'])) ?>"><?= e($e['code'] ?: '#' . $e['id']) ?></a><?php else: ?><?= e($e['code'] ?: '') ?><?php endif; ?></td>
        <td colspan="3"><span class="pill <?= e($pill[$e['src']] ?? 'pill-gray') ?>"><?= e($srcLabel[$e['src']] ?? $e['src']) ?></span> <?= e($e['desc']) ?></td>
      </tr>
      <?php foreach ($e['lines'] as $l): $c = $coa[$l['coa']] ?? null; $isCr = bccomp($l['c'], '0', 2) > 0; ?>
      <tr class="jr-line">
        <td></td><td></td>
        <td<?= $isCr ? ' style="padding-left:34px"' : '' ?>><span class="muted"><?= e($c['code'] ?? '?') ?></span> <?= e($c['name'] ?? '(akun dihapus)') ?><?= $l['unmapped'] ? ' <span class="pill pill-yellow">belum dipetakan</span>' : '' ?><?php if ($l['memo'] && $l['memo'] !== $e['desc']): ?><div class="sub"><?= e($l['memo']) ?></div><?php endif; ?></td>
        <td class="r num"><?= bccomp($l['d'], '0', 2) > 0 ? e(money($l['d'], false)) : '' ?></td>
        <td class="r num"><?= $isCr ? e(money($l['c'], false)) : '' ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tbody><tr><td colspan="5" class="muted">Belum ada jurnal pada periode ini.</td></tr></tbody><?php endif; ?>
    <tfoot><tr class="tot"><td colspan="3"><b>Total (<?= count($rows) ?> jurnal)</b></td><td class="r num"><b><?= e(money($debit, false)) ?></b></td><td class="r num"><b><?= e(money($credit, false)) ?></b></td></tr></tfoot>
  </table></div>
</section>
<p class="help mt-1">Jurnal <b>Transaksi</b> dan <b>Kas Kecil</b> dibentuk otomatis dari data yang ada (ubah/batal di sumbernya, jurnal ikut berubah); <b>Manual</b> adalah jurnal penyesuaian. Akun &amp; pemetaannya dikelola Super Admin di tab Daftar Akun.</p>
