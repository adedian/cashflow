<?php
/** @var array $res @var array $f @var array $base @var int $page @var int $pages @var int $perPage @var bool $showBalance @var bool $canExport @var bool $isAdmin @var string $sort */
$rows = $res['rows'];
$link = static fn(array $over) => url('/transactions') . '?' . qs_merge($base, $over);
$sortLink = static function (string $asc, string $desc) use ($sort, $link): string {
    $next = $sort === $desc ? $asc : $desc;
    return $link(['sort' => $next === 'date_desc' ? null : $next, 'page' => null]);
};
$net = bcsub($res['sum_debit'], $res['sum_credit'], 2);
// baris total di bawah tabel hanya muncul bila daftar sedang disaring (totalnya dari SEMUA hasil saringan, bukan hanya halaman ini)
$filtered = (bool) array_filter(array_intersect_key($f, array_flip(['q', 'account', 'status', 'dir', 'party', 'category', 'kind', 'project', 'from', 'to', 'flagged'])));
// sudah dicetak berapa kali tiap bukti di halaman ini (untuk pilihan yang muncul saat Nomor Bukti diklik)
$bkPrinted = can_export() ? \App\Services\BuktiPrintService::counts(array_column($rows, 'id')) : [];
?>
<div class="card-head tx-pin-head" style="padding:20px 22px 0">
  <div>
    <h2>Hasil</h2>
    <span class="muted" style="font-size:12.5px"><?= number_format($res['total'], 0, ',', '.') ?> baris uraian · debit <b class="pos"><?= e(money($res['sum_debit'])) ?></b> · kredit <b class="neg"><?= e(money($res['sum_credit'])) ?></b> · selisih <b class="num"><?= e(money($net)) ?></b></span>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center" class="no-print">
    <?php if (can_export()): ?>
    <span class="tx-selbar">
      <span class="sel-count" id="txSelCount" aria-live="polite"></span>
      <button type="button" class="sel-clear" id="txSelClear" hidden>Hapus pilihan</button>
      <button type="button" class="btn btn-ghost btn-sm" id="txPrintSel" data-export="bukti" data-export-title="Bukti Bank (BK/BM)" data-export-query="" disabled title="Centang transaksi pada tabel, lalu cetak bukti BK/BM-nya"><svg class="i i-sm"><use href="#i-print"/></svg>Cetak Detail</button>
    </span>
    <?php endif; ?>
    <?= export_button('transaksi', $base) ?>
  </div>
</div>

<?php if (!$rows): ?>
  <div class="empty"><svg class="i"><use href="#i-list"/></svg><p>Tidak ada transaksi yang cocok dengan filter.</p></div>
<?php else: ?>
<div class="table-wrap mt-1">
  <?php /* --fz-sel: lebar kolom centang (0 bila tak ada) — dipakai CSS "freeze" kolom kiri (Tgl, Nomor Bukti, Rekening Lawan) */ ?>
  <table class="tbl stack tx<?= $filtered ? ' has-total' : '' ?>" style="--fz-sel:<?= can_export() ? 36 : 0 ?>px">
    <thead>
      <tr>
        <?php if (can_export()): ?><th class="c-sel no-print"><input type="checkbox" id="txSelAll" aria-label="Pilih semua transaksi di halaman ini"></th><?php endif; ?>
        <th class="c-tgl"><a href="<?= e($sortLink('date_asc', 'date_desc')) ?>" style="color:inherit">Tgl <?= $sort === 'date_asc' ? '▲' : ($sort === 'date_desc' ? '▼' : '') ?></a></th>
        <th class="c-code">Nomor Bukti</th>
        <th class="c-party">Rekening Lawan</th>
        <th class="desc">Keterangan</th>
        <th class="proj">Project</th>
        <th class="cat">Kategori Biaya</th>
        <th class="c-inv">No. Invoice</th>
        <th class="c-note">Catatan</th>
        <th class="r c-deb"><a href="<?= e($sortLink('amount_asc', 'amount_desc')) ?>" style="color:inherit">Debit</a></th>
        <th class="r c-kre">Kredit</th>
        <?php if ($showBalance): ?><th class="r c-sal">Saldo Akhir</th><?php endif; ?>
        <th class="c-act"></th>
      </tr>
    </thead>
    <tbody>
    <?php $prevId = null; foreach ($rows as $t):
        $firstOfTx = $prevId !== (int) $t['id'];   // satu transaksi bisa tampil beberapa baris (satu per uraian); kotak centang hanya di baris pertama
        $prevId = (int) $t['id'];
        $void = $t['voided_at'] !== null;
        $inn = bccomp((string) $t['debit'], '0', 2) !== 0;
        $out = bccomp((string) $t['credit'], '0', 2) !== 0;
    ?>
      <tr class="<?= $void ? 'voided' : '' ?>">
        <?php if (can_export()): ?><td class="c-sel no-print" data-label="Pilih"><?php if ($firstOfTx): ?><input type="checkbox" class="tx-sel" value="<?= (int) $t['id'] ?>"<?= $void ? ' disabled title="Transaksi dibatalkan tidak dicetak"' : '' ?> aria-label="Pilih transaksi <?= e($t['voucher_code'] ?: '#' . (int) $t['id']) ?>"><?php endif; ?></td><?php endif; ?>
        <td data-label="Tgl" class="nowrap c-tgl"><?= e(fmt_date($t['tx_date'])) ?><div class="sub" title="<?= e($t['account_name']) ?>"><?= e($t['account_code']) ?></div></td>
        <?php /* warna Nomor Bukti menurut awalan (tampilan saja, sama dengan Cashflow MRB): BM / BML = hijau, BK / BKL = merah; kode tanpa awalan atau awalan lain tetap warna bawaan */
        $vp = strtoupper((string) strtok(trim((string) ($t['voucher_code'] ?? '')), ' '));
        $vc = in_array($vp, ['BM', 'BML'], true) ? ' vc-in' : (in_array($vp, ['BK', 'BKL'], true) ? ' vc-out' : ''); ?>
        <td data-label="Nomor Bukti" class="nowrap c-code"><?php if (can_export() && !$void && !empty($t['voucher_code'])): /* klik Nomor Bukti = muncul pilihan cetak + sudah dicetak berapa kali (transactions.js) */ ?><a href="#" class="code-print<?= $vc ?>" data-bukti-menu aria-haspopup="menu" aria-expanded="false" data-id="<?= (int) $t['id'] ?>" data-no="<?= e($t['voucher_code']) ?>" data-cust="<?= e(\App\Services\PettyCashService::partyName($t)) ?>" data-jenis="<?= $inn ? 'Masuk' : 'Keluar' ?>" data-n="<?= (int) ($bkPrinted[(int) $t['id']] ?? 0) ?>" title="Cetak bukti <?= e($t['voucher_code']) ?>"><?= e($t['voucher_code']) ?></a><?php else: ?><span class="<?= trim($vc) ?>"><?= e($t['voucher_code'] ?? '') ?></span><?php endif; ?></td>
        <td data-label="Rekening Lawan" class="c-party">
          <?= e(\App\Services\PettyCashService::partyName($t)) ?>
          <?php if ($isAdmin && !empty($t['counterparty_detail'])): ?><div class="sub"><?= e(cp_label($t['counterparty_detail'])) ?></div>
          <?php elseif ($isAdmin && !empty($t['src_detail'])): ?><div class="sub"><?= e($t['src_detail']) ?></div><?php endif; ?>
        </td>
        <td data-label="Keterangan" class="desc">
          <a href="<?= e(url('/transactions/' . (int) $t['id'])) ?>" style="color:inherit;font-weight:600"><?= e($t['description'] ?: '(tanpa keterangan)') ?></a>
          <?php if (!empty($t['incomplete'])): ?><span class="pill pill-red" title="Data transaksi ini belum lengkap" style="margin-left:6px">Belum komplit</span><?php endif; ?>
          <?php if ($isAdmin && !empty($t['flag'])): ?><span class="pill pill-yellow" title="<?= e($t['flag']) ?>" style="margin-left:6px">Perlu ditinjau</span><?php endif; ?>
          <?php if ($void): ?><span class="pill pill-gray">Dibatalkan</span><?php endif; ?>
        </td>
        <td data-label="Project" class="proj"><?= e($t['project_name'] ?? '') ?></td>
        <td data-label="Kategori Biaya" class="cat"><?= e($t['category_name'] ?? 'Belum dikategorikan') ?></td>
        <td data-label="No. Invoice" class="c-inv"><?= e($t['ref_no'] ?? '') ?></td>
        <td data-label="Catatan" class="c-note"><?= e($t['note'] ?? '') ?></td>
        <td data-label="Debit" class="r num c-deb <?= $inn ? 'pos' : '' ?>"><?= $inn ? e(money($t['debit'], false)) : '' ?></td>
        <td data-label="Kredit" class="r num c-kre <?= $out ? 'neg' : '' ?>"><?= $out ? e(money($t['credit'], false)) : '' ?></td>
        <?php if ($showBalance): ?><td data-label="Saldo Akhir" class="r num c-sal"><?= $t['running'] !== null ? e(money($t['running'], false)) : '' ?></td><?php endif; ?>
        <td class="nowrap no-print c-act"><a class="btn btn-ghost btn-sm" href="<?= e(url('/transactions/' . (int) $t['id'])) ?>">Detail</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($filtered): /* pengisi: mendorong baris total ke dasar kotak tabel saat barisnya sedikit */ ?>
      <tr class="tx-fill" aria-hidden="true"><td colspan="<?= 11 + (can_export() ? 1 : 0) + ($showBalance ? 1 : 0) ?>"></td></tr>
    <?php endif; ?>
    </tbody>
    <?php if ($filtered): ?>
    <tfoot class="m-sum tx-sum">
      <tr>
        <th colspan="<?= 8 + (can_export() ? 1 : 0) ?>">Total hasil filter</th>
        <td data-label="Total Debit" class="r num c-deb pos"><?= e(money($res['sum_debit'], false)) ?></td>
        <td data-label="Total Kredit" class="r num c-kre neg"><?= e(money($res['sum_credit'], false)) ?></td>
        <?php if ($showBalance): ?><td class="blank c-sal"></td><?php endif; ?>
        <td class="blank no-print c-act"></td>
      </tr>
      <tr class="tx-selisih">
        <th colspan="<?= 8 + (can_export() ? 1 : 0) ?>">Selisih (Debit − Kredit)</th>
        <td data-label="Selisih" class="r num <?= bccomp($net, '0', 2) < 0 ? 'neg' : 'pos' ?>" colspan="2"><?= e(money($net, false)) ?></td>
        <?php if ($showBalance): ?><td class="blank c-sal"></td><?php endif; ?>
        <td class="blank no-print c-act"></td>
      </tr>
    </tfoot>
    <?php endif; ?>
  </table>
</div>
<div class="pager no-print">
  <?php $from = $res['total'] > 0 ? ($page - 1) * $perPage + 1 : 0; $to = min($res['total'], $page * $perPage); ?>
  <span class="muted">Menampilkan <?= number_format($from, 0, ',', '.') ?>–<?= number_format($to, 0, ',', '.') ?> dari <?= number_format((int) $res['total'], 0, ',', '.') ?> baris · Halaman <?= (int) $page ?> dari <?= (int) $pages ?></span>
  <div class="pages">
    <?php if ($page > 1): ?><a href="<?= e($link(['page' => 1])) ?>" title="Halaman pertama">«</a><a href="<?= e($link(['page' => $page - 1])) ?>" title="Sebelumnya">‹</a><?php endif; ?>
    <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++): ?>
      <?php if ($p === $page): ?><span class="pg cur"><?= $p ?></span><?php else: ?><a href="<?= e($link(['page' => $p])) ?>"><?= $p ?></a><?php endif; ?>
    <?php endfor; ?>
    <?php if ($page < $pages): ?><a href="<?= e($link(['page' => $page + 1])) ?>" title="Berikutnya">›</a><a href="<?= e($link(['page' => $pages])) ?>" title="Halaman terakhir">»</a><?php endif; ?>
  </div>
</div>
<?php endif; ?>
