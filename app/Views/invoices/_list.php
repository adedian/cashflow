<?php /** @var array $rows @var array $tot @var string $kind @var bool $isAdmin @var string $today @var int $page @var int $pages @var int $total @var array $links @var string $q @var string $status @var ?array $ub */
$lampu = $kind === 'lampu';
$docs = $kind === 'proyek';   // kolom Proforma Invoice, Faktur Pajak, dan tombol Ubah
$docCell = static fn(?string $no, ?string $date): string => '<div>' . ($no !== null && $no !== '' ? '<b>' . e($no) . '</b>' : '<span class="muted">-</span>') . ($date ? '<div class="sub">' . e(fmt_date($date)) . '</div>' : '') . '</div>';
$pageLink = static fn(int $p) => url('/invoices') . '?' . qs_merge(['kind' => $kind, 'q' => $q, 'status' => $status, 'page' => $p > 1 ? $p : null]);
$ub = $ub ?? null;
$stPill = static function (array $r) use ($today): string {
    if ((int) $r['paid_known'] === 0) {
        return '<span class="pill pill-yellow" title="Pembayaran di Excel tidak terbaca (#REF!). Buka detail lalu isi pembayaran yang benar.">Perlu konfirmasi</span>';
    }
    $rem = \App\Services\ForecastService::dropTiny(bcsub((string) $r['amount'], (string) $r['paid'], 2));
    $paid = bccomp((string) $r['paid'], '0', 2) > 0;
    [$cls, $lbl] = bccomp($rem, '0', 2) <= 0 ? ['pill-green', 'Lunas'] : ($paid ? ['pill-yellow', 'Sebagian'] : ['pill-red', 'Belum dibayar']);
    $o = '<div class="st-wrap"><span class="pill ' . $cls . '">' . $lbl . '</span>';
    if ($lbl !== 'Lunas' && !empty($r['due_date']) && $r['due_date'] < $today) {
        $o .= '<span class="pill pill-red">Lewat tempo</span>';
    }
    return $o . '</div>';
};
?>
<div class="grid g-4 mb-2">
  <?php if ($ub !== null): ?>
  <div class="card stat" id="ubCard"><div class="k">Invoice Belum Terbit</div><div class="v num"><?= e(money($ub['total'])) ?></div><div class="d"><?= number_format($ub['n'], 0, ',', '.') ?> invoice belum diterbitkan · <a href="<?= e(url('/invoices?kind=proyek&issue=belum_terbit')) ?>">lihat daftar</a></div></div>
  <?php endif; ?>
  <div class="card stat"><div class="k"><?= $lampu ? 'Total piutang' : 'Total tagihan' ?></div><div class="v num" data-ym-stat="a" data-ym-money><?= e(money($tot['a'])) ?></div><div class="d"><span data-ym-stat="n"><?= number_format($total, 0, ',', '.') ?></span> data pada filter ini</div></div>
  <div class="card stat"><div class="k">Sudah dibayar</div><div class="v num pos" data-ym-stat="p" data-ym-money><?= e(money($tot['p'])) ?></div></div>
  <div class="card stat"><div class="k">Sisa (pasti belum dibayar)</div><div class="v num neg" data-ym-stat="o" data-ym-money><?= e(money($tot['o'])) ?></div><div class="d"><span data-ym-stat="late_n"><?= (int) $tot['late_n'] ?></span> lewat jatuh tempo (<span data-ym-stat="late_a" data-ym-money><?= e(money($tot['late_a'])) ?></span>)</div></div>
  <?php if ((int) $tot['un'] > 0): ?>
  <div class="card stat" data-ym-hide-zero="un"><div class="k">Perlu konfirmasi</div><div class="v num" data-ym-stat="ua" data-ym-money><?= e(money($tot['ua'])) ?></div><div class="d"><?= (int) $tot['un'] ?> baris: pembayaran tak terbaca di Excel — tidak dihitung lunas maupun belum</div></div>
  <?php endif; ?>
</div>
<?php
// satu baris piutang (dipakai tampilan per bulan maupun tabel biasa)
$row = static function (array $r) use ($lampu, $docs, $docCell, $stPill, $links, $proofs, $canPay, $isAdmin): void {
          $known = (int) $r['paid_known'] === 1;
          $rem = \App\Services\ForecastService::dropTiny(bcsub((string) $r['amount'], (string) $r['paid'], 2));
          $href = url('/invoices/' . (int) $r['id']);
          $lk = $r['forecast_item_id'] ? ($links[(int) $r['forecast_item_id']] ?? null) : null;
      ?>
        <tr data-href="<?= e($href) ?>">
          <td data-label="Tanggal" class="nowrap c-date"><?= e(fmt_date($r['invoice_date'])) ?></td>
          <td data-label="<?= $lampu ? 'No. SJ' : 'No. invoice' ?>" class="c-sj"><a href="<?= e($href) ?>" style="color:inherit"><?= e($r['invoice_no'] ?? '') ?: '<span class="muted">-</span>' ?></a></td>
          <?php if ($docs): ?>
          <td data-label="Proforma invoice" class="c-doc"><?= $docCell($r['proforma_no'], $r['proforma_date']) ?></td>
          <td data-label="Faktur pajak" class="c-tax"><?= $docCell($r['tax_no'], $r['tax_date']) ?></td>
          <?php endif; ?>
          <td data-label="Customer" class="desc"><b><?= e($r['customer']) ?></b><div class="sub"><?= e($r['project_name'] ?? '') ?><?= $r['description'] ? ' · ' . e($r['description']) : '' ?><?= $r['salesperson'] ? ' · sales ' . e($r['salesperson']) : '' ?><?= $lampu && $r['note'] ? ' · ' . e($r['note']) : '' ?><span class="d-sj"><?= $r['invoice_no'] ? ' · ' . e($r['invoice_no']) : '' ?><?= $r['due_date'] ? ' · tempo ' . e(fmt_date($r['due_date'])) : '' ?></span></div></td>
          <?php if ($lampu): $its = \App\Controllers\InvoiceController::itemsOf($r); ?>
          <td data-label="Uraian" class="c-items"><?php if (!$its): ?><span class="muted">-</span><?php else: foreach (array_slice($its, 0, 3) as $it): ?><div class="it"><?= e($it['name']) ?> <span class="muted nowrap">· <?= e(money($it['qty'], false)) ?> × <?= e(money($it['price'], false)) ?><?php $dl = \App\Controllers\InvoiceController::discountLabel($it); if ($dl !== '') { echo ' − ' . e($dl); } ?></span></div><?php endforeach; ?><?= count($its) > 3 ? '<div class="muted">+' . (count($its) - 3) . ' barang lain</div>' : '' ?><?php endif; ?></td>
          <?php endif; ?>
          <td data-label="<?= $lampu ? 'Total piutang' : 'Tagihan' ?>" class="r num"><?= e(money($r['amount'], false)) ?></td>
          <td data-label="Jatuh tempo" class="nowrap c-due"><?= $r['due_date'] ? e(fmt_date($r['due_date'])) : ($r['due_note'] ? e($r['due_note']) : '<span class="muted">-</span>') ?><?= $r['due_days'] !== null ? '<div class="sub">' . (int) $r['due_days'] . ' hari</div>' : '' ?></td>
          <td data-label="Dibayar" class="r num c-paid"><?= $known ? e(money($r['paid'], false)) : '<span class="muted">?</span>' ?><?= $lampu && $r['paid_date'] ? '<div class="sub">' . e(fmt_date($r['paid_date'])) . '</div>' : '' ?></td>
          <td data-label="Sisa" class="r num <?= $known && bccomp($rem, '0', 2) > 0 ? 'neg' : '' ?>"><?= $known ? e(money(bccomp($rem, '0', 2) > 0 ? $rem : '0', false)) : '<span class="muted">?</span>' ?></td>
          <td data-label="Status" class="nowrap"><?= $stPill($r) ?></td>
          <td data-label="Terhubung" class="c-link">
            <?php if ($lk): ?><a class="pill pill-blue" href="<?= e(url('/forecast/' . (int) $r['forecast_item_id'])) ?>" title="Item Proyeksi #<?= (int) $r['forecast_item_id'] ?>">Proyeksi</a><?php endif; ?>
            <?php if ($r['pay_tx_id']): ?><a class="pill pill-green" href="<?= e(url('/transactions/' . (int) $r['pay_tx_id'])) ?>" title="Transaksi Mutasi Masuk #<?= (int) $r['pay_tx_id'] ?>"><?= e($r['pay_ref'] ?: 'Transaksi') ?></a>
            <?php elseif ($r['pay_ref']): ?><span class="pill pill-gray" title="Kode bukti di Excel; belum cocok dengan transaksi di sistem"><?= e($r['pay_ref']) ?></span><?php endif; ?>
            <?= bank_pills($proofs[(int) $r['id']] ?? null, $href . ($lampu ? '#invPays' : '#invBank'), 'Mutasi Masuk') ?>
            <?php if (!empty($canPay) && $known && bccomp($rem, '0', 2) > 0): ?><a class="btn btn-sm no-print" href="<?= e(url('/transactions/new?ref=invoice:' . (int) $r['id'])) ?>" title="Catat penerimaan lewat menu Transaksi (Mutasi Masuk)">Terima</a><?php endif; ?>
          </td>
          <?php if ($docs && $isAdmin): ?>
          <td class="nowrap c-act no-print"><button type="button" class="btn btn-ghost btn-sm" data-doc-edit data-id="<?= (int) $r['id'] ?>" data-title="<?= e($r['invoice_no'] ?: ($r['proforma_no'] ?: $r['customer'])) ?>" data-pno="<?= e((string) $r['proforma_no']) ?>" data-pdate="<?= e((string) $r['proforma_date']) ?>" data-tno="<?= e((string) $r['tax_no']) ?>" data-tdate="<?= e((string) $r['tax_date']) ?>">Ubah</button></td>
          <?php endif; ?>
        </tr>
<?php };
?>
<?php if ($kind === 'proyek'):
    // Piutang Proyek: per bulan tanggal invoice, dengan pemilih Bulan (seperti Piutang Usaha Cashflow MRB)
    $groups = group_by_month($rows, 'invoice_date'); ?>
  <?php if (!$rows): ?>
    <div class="card card-flush"><div class="empty"><svg class="i"><use href="#i-file"/></svg><p>Belum ada data yang cocok.</p></div></div>
  <?php else: ?>
    <?= \App\Core\View::partial('partials/ym_filter', ['groups' => $groups]) ?>
  <?php endif; ?>
  <div class="m-scroll"><?php /* area gulir: judul bulan + judul kolom menempel di atasnya (layar lebar), hanya baris yang bergulir */ ?>
  <?php if ($rows): foreach ($groups as $ym => $grp):
      $sA = $sP = $sO = $lateA = $unA = '0.00'; $lateN = $unN = 0;
      foreach ($grp as $x) {
          $sA = bcadd($sA, (string) $x['amount'], 2);
          if ((int) $x['paid_known'] !== 1) { $unN++; $unA = bcadd($unA, (string) $x['amount'], 2); continue; }
          $sP = bcadd($sP, (string) $x['paid'], 2);
          $rem = \App\Services\ForecastService::dropTiny(bcsub((string) $x['amount'], (string) $x['paid'], 2));
          if (bccomp($rem, '0', 2) > 0) {
              $sO = bcadd($sO, $rem, 2);
              if (!empty($x['due_date']) && $x['due_date'] < $today) { $lateN++; $lateA = bcadd($lateA, $rem, 2); }
          }
      }
  ?>
    <section class="card card-flush m-sec" id="m-<?= e($ym ?: 'none') ?>" data-st-n="<?= count($grp) ?>" data-st-a="<?= e($sA) ?>" data-st-p="<?= e($sP) ?>" data-st-o="<?= e($sO) ?>" data-st-late_n="<?= (int) $lateN ?>" data-st-late_a="<?= e($lateA) ?>" data-st-un="<?= (int) $unN ?>" data-st-ua="<?= e($unA) ?>">
      <div class="card-head"><h2><?= e(month_label((string) $ym)) ?></h2><span class="muted m-meta">tanggal invoice · <?= count($grp) ?> invoice</span></div>
      <div class="table-wrap">
        <table class="tbl stack inv inv-docs m-tbl">
          <thead><tr>
        <th class="c-date">Tanggal</th><th class="c-sj"><?= $lampu ? 'No. surat jalan' : 'No. invoice' ?></th><?php if ($docs): ?><th class="c-doc">Proforma invoice</th><th class="c-tax">Faktur pajak</th><?php endif; ?><th class="c-cust"><?= $lampu || $kind === 'lain' ? 'Customer' : 'Customer / proyek' ?></th>
        <?php if ($lampu): ?><th class="c-items">Uraian barang</th><?php endif; ?>
        <th class="r c-money"><?= $lampu ? 'Total piutang' : 'Tagihan' ?></th>
        <th class="c-due">Jatuh tempo</th>
        <th class="r c-money c-paid">Dibayar</th><th class="r c-money">Sisa</th><th class="c-st">Status</th><th class="c-link">Terhubung</th><?php if ($docs && $isAdmin): ?><th class="c-act no-print"></th><?php endif; ?>
      </tr></thead>
          <tbody>
          <?php foreach ($grp as $r) { $row($r); } ?>
          </tbody>
          <tfoot class="m-sum"><tr>
            <th scope="row" colspan="5">Total <?= e(month_label((string) $ym)) ?> · <?= count($grp) ?> invoice<?php if ($lateN): ?><div class="sub neg">lewat jatuh tempo <?= (int) $lateN ?> · <?= e(money($lateA)) ?></div><?php endif; ?></th>
            <td data-label="Tagihan" class="r num"><?= e(money($sA, false)) ?></td>
            <td class="blank c-due"></td>
            <td data-label="Dibayar" class="r num c-paid"><?= e(money($sP, false)) ?></td>
            <td data-label="Sisa" class="r num <?= bccomp($sO, '0', 2) > 0 ? 'neg' : '' ?>"><?= e(money($sO, false)) ?></td>
            <td class="blank"></td><td class="blank c-link"></td><?php if ($isAdmin): ?><td class="blank c-act no-print"></td><?php endif; ?>
          </tr></tfoot>
        </table>
      </div>
    </section>
  <?php endforeach; endif; ?>
  <p class="help">Sisa = tagihan − dibayar (dihitung server). <?php if ($lampu): ?>Data berasal dari sheet “Piutang Lampu”: bila kolom pembayarannya berisi galat <code>#REF!</code> di Excel, baris ditandai <b>Perlu konfirmasi</b> dan tidak dihitung lunas maupun belum dibayar sampai Super Admin mengisinya. Kode bukti (mis. BM 11/02) dicocokkan ke transaksi Mutasi Masuk bila tanggal & nominalnya sama.<?php else: ?>Data awal berasal dari rekap invoice di Excel; kolom “kurang” Excel tidak dipakai karena dapat memuat selisih pembulatan.<?php endif; ?> Klik baris untuk melihat detail dan keterhubungan dengan Proyeksi/Transaksi.</p>
  </div>
<?php else: ?>
<div class="card card-flush">
<?php if (!$rows): ?>
  <div class="empty"><svg class="i"><use href="#i-file"/></svg><p>Belum ada data yang cocok.</p></div>
<?php else: ?>
  <div class="table-wrap">
    <table class="tbl stack inv <?= $lampu ? 'inv-lampu' : '' ?>">
      <thead><tr>
        <th class="c-date">Tanggal</th><th class="c-sj"><?= $lampu ? 'No. surat jalan' : 'No. invoice' ?></th><?php if ($docs): ?><th class="c-doc">Proforma invoice</th><th class="c-tax">Faktur pajak</th><?php endif; ?><th class="c-cust"><?= $lampu || $kind === 'lain' ? 'Customer' : 'Customer / proyek' ?></th>
        <?php if ($lampu): ?><th class="c-items">Uraian barang</th><?php endif; ?>
        <th class="r c-money"><?= $lampu ? 'Total piutang' : 'Tagihan' ?></th>
        <th class="c-due">Jatuh tempo</th>
        <th class="r c-money c-paid">Dibayar</th><th class="r c-money">Sisa</th><th class="c-st">Status</th><th class="c-link">Terhubung</th><?php if ($docs && $isAdmin): ?><th class="c-act no-print"></th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r) { $row($r); } ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pager no-print">
    <span class="muted">Halaman <?= (int) $page ?> dari <?= (int) $pages ?></span>
    <div class="pages">
      <?php if ($page > 1): ?><a href="<?= e($pageLink($page - 1)) ?>">‹</a><?php endif; ?>
      <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++): ?>
        <?php if ($p === $page): ?><span class="pg cur"><?= $p ?></span><?php else: ?><a href="<?= e($pageLink($p)) ?>"><?= $p ?></a><?php endif; ?>
      <?php endfor; ?>
      <?php if ($page < $pages): ?><a href="<?= e($pageLink($page + 1)) ?>">›</a><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<p class="help">Sisa = tagihan − dibayar (dihitung server). <?php if ($lampu): ?>Data berasal dari sheet “Piutang Lampu”: bila kolom pembayarannya berisi galat <code>#REF!</code> di Excel, baris ditandai <b>Perlu konfirmasi</b> dan tidak dihitung lunas maupun belum dibayar sampai Super Admin mengisinya. Kode bukti (mis. BM 11/02) dicocokkan ke transaksi Mutasi Masuk bila tanggal & nominalnya sama.<?php else: ?>Data awal berasal dari rekap invoice di Excel; kolom “kurang” Excel tidak dipakai karena dapat memuat selisih pembulatan.<?php endif; ?> Klik baris untuk melihat detail dan keterhubungan dengan Proyeksi/Transaksi.</p>
<?php endif; ?>
