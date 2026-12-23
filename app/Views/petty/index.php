<?php
/** @var array $book @var string $from @var string $to @var string $kind @var string $q @var string $status @var bool $includeVoid @var bool $lock @var string $balance @var string $open @var ?string $openDate @var bool $isAdmin @var bool $canCreate @var bool $canViewTx */
$kinds = \App\Services\PettyCashService::KINDS;
$pill = ['expense' => 'pill-red', 'topup' => 'pill-blue', 'other_in' => 'pill-green'];
?>
<section class="grid g-4 mb-2" id="pcStats">
  <div class="card"><div class="stat"><div class="k">Saldo kas kecil saat ini</div><div class="v num <?= bccomp($balance, '0', 2) < 0 ? 'neg' : '' ?>"><?= e(money($balance)) ?></div><div class="d">Saldo awal <?= e(money($open)) ?><?= $openDate ? ' (' . e(fmt_date($openDate)) . ')' : ' — belum diatur' ?></div></div></div>
  <div class="card"><div class="stat"><div class="k">Saldo awal periode</div><div class="v num"><?= e(money($book['opening'])) ?></div><div class="d"><?= e(fmt_date($from)) ?></div></div></div>
  <div class="card"><div class="stat"><div class="k">Masuk periode</div><div class="v num pos"><?= e(money($book['in'])) ?></div><div class="d">dari bank + penerimaan lain</div></div></div>
  <div class="card"><div class="stat"><div class="k">Keluar periode</div><div class="v num neg"><?= e(money($book['out'])) ?></div><div class="d">saldo akhir periode <?= e(money($book['closing'])) ?></div></div></div>
</section>

<section class="card">
  <form class="filters" method="get" action="<?= e(url('/petty-cash')) ?>">
    <div class="field grow"><label for="q">Cari</label><input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Kode, uraian, penerima, kategori…" maxlength="100"></div>
    <div class="field"><label for="kind">Jenis</label>
      <select class="input" id="kind" name="kind" data-no-combo>
        <option value="">Semua</option>
        <?php foreach ($kinds as $k => $l): ?><option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="status">Status data</label>
      <select class="input" id="status" name="status" data-no-combo>
        <option value="">Semua</option>
        <option value="komplit" <?= $status === 'komplit' ? 'selected' : '' ?>>Data komplit</option>
        <option value="belum" <?= $status === 'belum' ? 'selected' : '' ?>>Data belum komplit</option>
      </select></div>
    <div class="field"><label for="from">Dari</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <div class="field"><label for="to">Sampai</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"<?= $lock ? ' readonly title="Dikunci oleh Tutup bulan"' : '' ?>></div>
    <?php if ($isAdmin): ?><div class="field" style="flex:0 0 auto;justify-content:flex-end"><label class="check"><input type="checkbox" name="void" value="1" <?= $includeVoid ? 'checked' : '' ?>>Tampilkan yang dibatalkan</label></div><?php endif; ?>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/petty-cash')) ?>">Reset</a>
    </div>
  </form>
  <?php if ($lock): ?><p class="help mb-0 mt-1">Tutup bulan aktif: periode dikunci ke bulan berjalan (<?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?>).</p><?php endif; ?>
</section>

<section class="card card-flush mt-2" id="pcBook">
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Tanggal</th><th>Kode bukti</th><th>Jenis</th><th>Uraian</th><th>Penerima / sumber</th><th>Kategori / proyek</th><th class="r">Masuk</th><th class="r">Keluar</th><th class="r">Saldo</th></tr></thead>
    <tbody>
      <tr class="group"><td colspan="8">Saldo awal periode</td><td class="r num"><?= e(money($book['opening'])) ?></td></tr>
      <?php foreach ($book['rows'] as $r): $void = $r['voided_at'] !== null; $in = $r['is_in']; $bank = $r['from_bank'];
        $code = $r['voucher_code'] ?: '#' . (int) ($bank ? $r['transaction_id'] : $r['id']);
        $href = $bank ? ($canViewTx ? url('/transactions/' . (int) $r['transaction_id']) : null) : url('/petty-cash/' . (int) $r['id']); ?>
      <tr class="<?= $void ? 'voided' : '' ?>">
        <td class="nowrap"><?= e(fmt_date($r['entry_date'])) ?></td>
        <td class="nowrap"><?php if ($href): ?><a href="<?= e($href) ?>"<?= $bank ? ' title="Buka di Transaksi"' : '' ?>><?= e($code) ?></a><?php else: ?><?= e($code) ?><?php endif; ?></td>
        <td><span class="pill nowrap <?= e($pill[$r['kind']] ?? 'pill-gray') ?>"><?= e($kinds[$r['kind']] ?? $r['kind']) ?></span><?= $void ? ' <span class="pill pill-gray">Dibatalkan</span>' : '' ?><?php if (!empty($r['incomplete'])): ?> <span class="pill pill-red" title="Data catatan ini belum lengkap">Belum komplit</span><?php endif; ?></td>
        <td><?= e($r['description']) ?><?php if ($r['note'] && (int) $r['line_no'] === 1): ?><div class="sub"><?= e($r['note']) ?></div><?php endif; ?></td>
        <td><?php if ($bank): ?><?= e($r['counterparty'] ?: $r['source_name']) ?><?php if ($r['counterparty']): ?><div class="sub"><?= e($r['source_name']) ?></div><?php endif; ?><?php else: ?><?= e($r['counterparty'] ?? '') ?><?php endif; ?></td>
        <td><?= e($r['category_name'] ?? '') ?><?php if (!empty($r['project_name'])): ?><div class="sub"><?= e($r['project_name']) ?></div><?php endif; ?></td>
        <td class="r num pos"><?= $in ? e(money($r['amount'], false)) : '' ?></td>
        <td class="r num neg"><?= !$in ? e(money($r['amount'], false)) : '' ?></td>
        <td class="r num"><?= $void ? '' : e(money($r['bal'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$book['rows']): ?><tr><td colspan="9" class="muted">Belum ada catatan kas kecil pada periode ini.</td></tr><?php endif; ?>
      <tr class="tot"><td colspan="6"><b>Total periode</b></td><td class="r num"><b><?= e(money($book['in'], false)) ?></b></td><td class="r num"><b><?= e(money($book['out'], false)) ?></b></td><td class="r num"><b><?= e(money($book['closing'])) ?></b></td></tr>
    </tbody></table></div>
</section>

<p class="help mt-1">Dana dari bank masuk otomatis: cukup catat di Transaksi dengan kategori “Kas Kecil” (atau Pihak “Kas Kecil”).<?php if ($canCreate): ?> Tambah: <a href="<?= e(url('/petty-cash/new?kind=expense')) ?>">pengeluaran</a> · <a href="<?= e(url('/petty-cash/new?kind=other_in')) ?>">penerimaan lain</a>.<?php endif; ?></p>

<?php if ($isAdmin): ?>
<section class="card mt-2">
  <div class="card-head"><h2>Saldo awal kas kecil</h2></div>
  <form method="post" action="<?= e(url('/petty-cash/opening')) ?>" class="filters">
    <?= csrf_field() ?>
    <div class="field"><label for="ob">Saldo awal (Rp)</label><input class="input num" id="ob" name="opening_balance" inputmode="decimal" value="<?= e(money($open, false)) ?>" autocomplete="off"></div>
    <div class="field"><label for="od">Per tanggal</label><input class="input" type="date" id="od" name="opening_date" value="<?= e($openDate ?? date('Y-m-d')) ?>" required></div>
    <div class="field" style="flex:0 0 auto"><button class="btn" type="submit">Simpan saldo awal</button></div>
  </form>
  <p class="help mt-1 mb-0">Hanya Super Admin. Saldo kas kecil = saldo awal + masuk − keluar (yang dibatalkan tidak dihitung). Transaksi bank sebelum tanggal saldo awal tidak ikut dihitung.</p>
</section>
<?php endif; ?>
