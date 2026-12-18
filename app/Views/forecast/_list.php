<?php /** @var array $months @var array $chain @var string $startBalance @var ?string $asOf @var bool $isAdmin @var array $links @var int $totalItems @var int $closedCount @var bool $history */
$cols = $isAdmin ? 8 : 6;   // Tanggal, Uraian, Rekening, Masuk, Keluar, Status (+ Tidak dihitung, Aksi untuk Super Admin)
$stLbl = ['lunas' => 'lunas', 'sebagian' => 'sebagian', 'belum' => 'belum dibayar', 'konfirmasi' => 'perlu konfirmasi', 'batal' => 'dibatalkan'];
$stTone = ['lunas' => 'pill-green', 'sebagian' => 'pill-yellow', 'belum' => 'pill-blue', 'konfirmasi' => 'pill-yellow', 'batal' => 'pill-gray'];
?>
<span hidden id="fcAutoPeriod" data-from="<?= e($f['from'] ?? '') ?>" data-to="<?= e($f['to'] ?? '') ?>"></span>
<div class="fc-toolbar">
  <div class="alert alert-info fc-note">
    <p>Item di bawah adalah rencana/estimasi — <b>tidak memengaruhi saldo atau laporan</b>. Item nonaktif tidak dihitung<?= $isAdmin ? ', begitu pula baris yang dicentang <b>Tidak dihitung</b>' : '' ?>; sisa di bawah <?= e(money(\App\Services\ForecastService::MIN_AMOUNT)) ?> otomatis dihilangkan.
    Setiap bulan dimulai dari saldo akhir bulan sebelumnya; bulan pertama dimulai dari saldo awal.</p>
    <p class="mb-0 mt-1"><svg class="i i-sm" aria-hidden="true"><use href="#i-swap"/></svg> <b><?= count($links) ?></b> dari <?= (int) $totalItems ?> item tertaut ke <a href="<?= e(url('/debts')) ?>">Hutang</a> / <a href="<?= e(url('/invoices')) ?>">Piutang</a>. Item tertaut statusnya mengikuti pembayaran di sana. Realisasi dicatat lewat menu <a href="<?= e(url('/transactions')) ?>">Transaksi</a> (tombol Realisasikan); hanya sisa yang belum terealisasi yang masuk hitungan saldo proyeksi.</p>
  </div>
  <aside class="card sa-card" aria-label="Saldo awal proyeksi">
    <div class="sa-k"><svg class="i i-sm" aria-hidden="true"><use href="#i-db"/></svg>Saldo Awal</div>
    <div class="sa-v num<?= bccomp($startBalance, '0', 2) < 0 ? ' neg' : '' ?>"><?= e(money($startBalance)) ?></div>
    <div class="sa-d"><?= $asOf ? 'Saldo rekening bank per ' . e(fmt_date($asOf)) : 'Belum ada transaksi' ?></div>
  </aside>
</div>
<?php
$f = $f ?? []; $filtered = !empty($filtered); $sumIn = $sumIn ?? '0.00'; $sumOut = $sumOut ?? '0.00';
$histQs = qs_merge(\App\Controllers\ForecastController::queryOf($f), ['riwayat' => $history ? null : '1']);
?>
<?php if (!empty($f['tutupLock'])): ?>
  <div class="fc-result" role="status"><span><svg class="i i-sm" aria-hidden="true"><use href="#i-lock"/></svg> <b>Tutup bulan aktif</b> — Proyeksi dikunci ke <?= e(fmt_date($f['tutup_from'])) ?> – <?= e(fmt_date($f['tutup_to'])) ?>.</span></div>
<?php endif; ?>
<?php if ($filtered): ?>
  <div class="fc-result" role="status" aria-live="polite">
    <span><b><?= (int) $shown ?></b> item cocok dengan filter</span>
    <span class="muted">Bagian “Piutang Belum Terbit Invoice” di bawah selalu tampil dan tidak ikut disaring.</span>
  </div>
<?php endif; ?>
<?php if ($closedCount > 0 || $history): ?>
  <div class="fc-history no-print">
    <span class="muted"><?= $history ? 'Menampilkan riwayat: ' . (int) $closedCount . ' item selesai (lunas / diterima / sisa diakhiri / sisa di bawah ' . money(\App\Services\ForecastService::MIN_AMOUNT) . ') ikut tampil.' : (int) $closedCount . ' item selesai (lunas / diterima / sisa diakhiri / sisa di bawah ' . money(\App\Services\ForecastService::MIN_AMOUNT) . ') disembunyikan dari daftar, begitu pula bulan yang seluruh itemnya selesai (riwayatnya tetap tersimpan).' ?></span>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('/forecast') . ($histQs !== '' ? '?' . $histQs : '')) ?>"><?= $history ? 'Sembunyikan riwayat' : 'Tampilkan riwayat' ?></a>
  </div>
<?php endif; ?>
<div class="fc-scroll"><?php /* area gulir (layar besar): hanya bulan-bulan yang bergulir; judul bulan + judul kolom menempel di atasnya */ ?>
<?php if (!$months): ?>
  <div class="card"><div class="empty"><svg class="i"><use href="#i-trend"/></svg><p><?= $filtered ? 'Tidak ada item proyeksi yang cocok dengan filter.' : ($closedCount > 0 ? 'Semua item proyeksi sudah selesai (lunas / diterima).' : 'Belum ada item proyeksi.') ?></p></div></div>
<?php endif; ?>
<?php $unissued = $unissued ?? []; $unissuedSum = $unissuedSum ?? ['n' => 0, 'total' => '0.00']; $ubOpen = $unissuedOpen ?? $startBalance;
$ubEnd = bcadd((string) $ubOpen, (string) $unissuedSum['total'], 2); ?>
<?php foreach ($months as $ym => $list): [$y, $mo] = explode('-', $ym); $c = $chain[$ym]; ?>
<section class="card card-flush fc-month">
  <div class="card-head">
    <h2><?= e(month_name((int) $mo) . ' ' . $y) ?></h2>
    <span class="muted fc-open">Saldo awal bulan <b class="num"><?= e(money($c['open'])) ?></b></span>
  </div>
  <div class="table-wrap">
    <table class="tbl stack fc fc-tbl">
      <thead><tr><th class="c-date">Tanggal</th><th>Uraian</th><th class="c-acc">Rekening</th><th class="r c-amt">Masuk</th><th class="r c-amt">Keluar</th><th class="c-st">Status</th><?php if ($isAdmin): ?><th class="c-off" title="Centang agar baris ini tidak ikut dihitung di Proyeksi">Tidak dihitung</th><th class="c-act"><span class="sr-only">Aksi</span></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($list as $it): $in = $it['direction'] === 'in'; $off = (int) ($it['calc_off'] ?? 0) === 1; ?>
        <tr class="<?= ($it['is_active'] && $it['status'] !== 'diakhiri' && !$off) ? '' : 'voided' ?><?= $off ? ' fc-off' : '' ?>">
          <td data-label="Tanggal" class="nowrap c-date"><?= $it['expected_date'] ? e(fmt_date($it['expected_date'])) : '<span class="muted">-</span>' ?></td>
          <td data-label="Uraian" class="desc"><a class="fc-link" href="<?= e(url('/forecast/' . (int) $it['id'])) ?>"><?= e($it['description']) ?></a>
            <?php if ($lk = ($links[(int) $it['id']] ?? null)): ?><div class="sub"><a class="pill <?= $stTone[$lk['status']] ?? 'pill-blue' ?>" href="<?= e(url($lk['href'])) ?>" title="<?= e($lk['label']) ?>"><?= $lk['type'] === 'debt' ? 'Hutang' : 'Piutang' ?> · <?= e($stLbl[$lk['status']] ?? '') ?></a><?php if ($lk['differs']): ?> <span class="pill pill-yellow" title="Sisa saat ini <?= e(money($lk['remaining'])) ?> berbeda dari nominal/tanggal Proyeksi">nominal/tanggal beda</span><?php endif; ?></div><?php endif; ?>
            <?php if (bccomp($it['realized'], '0', 2) > 0 || $it['status'] === 'diakhiri'): $tt = ['sebagian' => 'pill-yellow', 'diakhiri' => 'pill-green', 'terealisasi' => 'pill-green'][$it['status']] ?? 'pill-blue'; ?>
              <div class="sub">Estimasi <?= e(money($it['amount'])) ?> · <?= $in ? 'diterima' : 'dibayar' ?> <?= e(money($it['realized'])) ?> · sisa <?= e(money($it['left'])) ?><?= $it['status'] === 'diakhiri' ? ' (diakhiri ' . e(fmt_date($it['closed_at'])) . ')' : '' ?></div>
              <?php if (in_array($it['status'], ['sebagian', 'diakhiri'], true)): ?><div class="sub"><a class="pill <?= $tt ?>" href="<?= e(url('/forecast/' . (int) $it['id'])) ?>#fcDecision"><?= e(\App\Services\ForecastService::STATUS_LABEL[$it['status']]) ?></a></div><?php endif; ?>
            <?php endif; ?></td>
          <td data-label="Rekening" class="c-acc"><?= e($it['account_hint'] ?? '') ?></td>
          <td data-label="Masuk" class="r num pos c-amt"><?= $in ? e(money($it['eff'], false)) : '' ?></td>
          <td data-label="Keluar" class="r num neg c-amt"><?= !$in ? e(money($it['eff'], false)) : '' ?></td>
          <td data-label="Status" class="c-st"><?php
            if ($it['status'] === 'diakhiri') { echo '<span class="pill pill-green">Selesai — Sisa Diakhiri</span>'; }
            elseif ($it['status'] === 'sebagian') { echo '<span class="pill pill-yellow">Realisasi Sebagian</span>'; }
            elseif ($it['paid_at']) { echo '<span class="pill pill-green">' . ($in ? 'Diterima' : 'Dibayar') . '</span>'; }
            elseif (!$it['is_active']) { echo '<span class="pill pill-gray">Nonaktif</span>'; }
            else { echo '<span class="muted">Aktif</span>'; }
            if ($off) { echo ' <span class="pill pill-gray">Tidak dihitung</span>'; }
          ?></td>
          <?php if ($isAdmin): ?>
          <td data-label="Tidak dihitung" class="c-off"><input type="checkbox" class="fc-off-cb" data-calc="item" data-id="<?= (int) $it['id'] ?>" <?= $off ? 'checked' : '' ?> aria-label="Tidak ikut dihitung: <?= e(mb_substr((string) $it['description'], 0, 60)) ?>" title="Centang agar baris ini tidak ikut dihitung di Proyeksi"></td>
          <td class="nowrap c-act">
            <?php if ($it['is_active'] && !$lk && !$it['paid_at'] && $it['status'] !== 'diakhiri' && bccomp($it['eff'], '0.004', 3) > 0): ?><a class="btn btn-sm" href="<?= e(url('/transactions/new?ref=forecast:' . (int) $it['id'])) ?>" title="Realisasikan melalui menu Transaksi">Realisasikan</a><?php endif; ?>
            <a class="btn btn-ghost btn-sm btn-icon" href="<?= e(url('/forecast/' . (int) $it['id'] . '/edit')) ?>" aria-label="Ubah"><svg class="i i-sm"><use href="#i-edit"/></svg></a>
            <form method="post" action="<?= e(url('/forecast/' . (int) $it['id'] . '/delete')) ?>" style="display:inline" data-confirm="Hapus item proyeksi ini?">
              <?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-icon" type="submit" aria-label="Hapus" data-no-lock><svg class="i i-sm"><use href="#i-trash"/></svg></button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot class="fc-sum">
        <tr class="s-in"><th scope="row" colspan="3">Total Saldo Masuk</th><td class="r num pos c-amt"><?= e(money($c['in'], false)) ?></td><td class="blank"></td><td class="blank" colspan="<?= $cols - 5 ?>"></td></tr>
        <tr class="s-out"><th scope="row" colspan="3">Total Saldo Keluar</th><td class="blank"></td><td class="r num neg c-amt"><?= e(money($c['out'], false)) ?></td><td class="blank" colspan="<?= $cols - 5 ?>"></td></tr>
        <tr class="s-end"><th scope="row" colspan="3">Saldo proyeksi akhir <?= e(month_name((int) $mo)) ?></th><td class="r num c-amt<?= bccomp($c['closing'], '0', 2) < 0 ? ' neg' : '' ?>" colspan="2"><?= e(money($c['closing'])) ?></td><td class="blank" colspan="<?= $cols - 5 ?>"></td></tr>
        <?php if ($filtered && $ym === array_key_last($months)): ?>
        <tr class="s-grand"><th scope="row" colspan="3">Total hasil filter · semua bulan <span class="muted">(<?= count($months) ?> bulan, <?= (int) $shown ?> item)</span></th><td class="r num pos c-amt"><?= e(money($sumIn, false)) ?></td><td class="r num neg c-amt"><?= e(money($sumOut, false)) ?></td><td class="blank" colspan="<?= $cols - 5 ?>"></td></tr>
        <?php endif; ?>
      </tfoot>
    </table>
  </div>
</section>
<?php endforeach; ?>

<section class="card card-flush fc-month" id="fcUnissued">
  <div class="card-head">
    <h2>Piutang Belum Terbit Invoice</h2>
    <span class="muted fc-open"><?= number_format((int) $unissuedSum['n'], 0, ',', '.') ?> pencatatan · <?= number_format((int) ($unissuedSum['projects'] ?? 0), 0, ',', '.') ?> project · Saldo awal <b class="num"><?= e(money($ubOpen)) ?></b></span>
  </div>
  <?php if (!$unissued): ?>
  <div class="empty"><svg class="i"><use href="#i-file"/></svg><p>Tidak ada invoice yang belum terbit.</p></div>
  <?php else: ?>
  <?php
    $byProj = [];
    foreach ($unissued as $u) { $byProj[$u['project'] !== null && $u['project'] !== '' ? (string) $u['project'] : '(tanpa project)'][] = $u; }
  ?>
  <div class="table-wrap">
    <table class="tbl stack fc" id="fcUnissuedTbl">
      <thead><tr><th>Project</th><th>No. referensi</th><th>Pelanggan</th><th>Keterangan</th><th class="r">Nominal awal</th><th class="r">Diterbitkan</th><th class="r">Sisa (Masuk)</th><th>Status</th><?php if ($isAdmin): ?><th class="c-off" title="Centang agar baris ini tidak ikut dihitung di Proyeksi">Tidak dihitung</th><?php endif; ?></tr></thead>
      <?php foreach ($byProj as $pn => $list): ?>
      <tbody>
      <?php foreach ($list as $u): $uh = url('/invoices/' . (int) $u['id']); $part = bccomp((string) $u['issued'], '0', 2) > 0; $uoff = (int) ($u['proj_off'] ?? 0) === 1; ?>
        <tr class="<?= $uoff ? 'voided fc-off' : '' ?>">
          <td data-label="Project"><b><?= e($pn) ?></b></td>
          <td data-label="No. referensi"><a href="<?= e($uh) ?>"><?= $u['invoice_no'] ? e($u['invoice_no']) : '<span class="muted">#' . (int) $u['id'] . '</span>' ?></a></td>
          <td data-label="Pelanggan"><?= e($u['customer']) ?></td>
          <td data-label="Keterangan"><?= $u['description'] ? e($u['description']) : '<span class="muted">-</span>' ?></td>
          <td data-label="Nominal awal" class="r num"><?= e(money($u['amount'], false)) ?></td>
          <td data-label="Diterbitkan" class="r num"><?= $part ? e(money($u['issued'], false)) : '<span class="muted">0</span>' ?></td>
          <td data-label="Sisa (Masuk)" class="r num pos"><b><?= e(money($u['remaining'], false)) ?></b></td>
          <?php $ws = (string) ($u['work_status'] ?? 'not_started'); $wl = \App\Services\InvoiceIssueService::WORK_LABEL; ?>
          <td data-label="Status" class="nowrap c-work">
            <?php if ($isAdmin): ?>
            <form method="post" action="<?= e(url('/invoices/' . (int) $u['id'] . '/work-status')) ?>" class="fc-work-form"><?= csrf_field() ?>
              <select name="work_status" class="fc-work fc-work-<?= e($ws) ?>" data-work-status data-no-combo aria-label="Status <?= e($pn) ?>">
                <?php foreach ($wl as $wk => $wt): ?><option value="<?= e($wk) ?>"<?= $wk === $ws ? ' selected' : '' ?>><?= e($wt) ?></option><?php endforeach; ?>
              </select>
              <noscript><button class="btn btn-ghost btn-sm" type="submit">Simpan</button></noscript>
            </form>
            <?php else: ?><span class="pill <?= ['in_progress' => 'pill-blue', 'finish' => 'pill-green'][$ws] ?? 'pill-gray' ?>"><?= e($wl[$ws] ?? $wl['not_started']) ?></span><?php endif; ?>
          </td>
          <?php if ($isAdmin): ?><td data-label="Tidak dihitung" class="c-off"><input type="checkbox" class="fc-off-cb" data-calc="unissued" data-id="<?= (int) $u['id'] ?>" <?= $uoff ? 'checked' : '' ?> aria-label="Tidak ikut dihitung: <?= e($pn) ?>" title="Centang agar baris ini tidak ikut dihitung di Proyeksi"></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <?php endforeach; ?>
      <tfoot class="fc-sum">
        <tr class="s-in"><th scope="row" colspan="6">Total Saldo Masuk</th><td class="r num pos c-amt"><?= e(money($unissuedSum['total'], false)) ?></td><td class="blank"<?= $isAdmin ? ' colspan="2"' : '' ?>></td></tr>
        <tr class="s-out"><th scope="row" colspan="6">Total Saldo Keluar</th><td class="r num neg c-amt"><?= e(money('0', false)) ?></td><td class="blank"<?= $isAdmin ? ' colspan="2"' : '' ?>></td></tr>
        <tr class="s-end"><th scope="row" colspan="6">Saldo proyeksi akhir Piutang Belum Terbit Invoice</th><td class="r num c-amt<?= bccomp($ubEnd, '0', 2) < 0 ? ' neg' : '' ?>"><?= e(money($ubEnd)) ?></td><td class="blank"<?= $isAdmin ? ' colspan="2"' : '' ?>></td></tr>
      </tfoot>
    </table>
  </div>
  <?php endif; ?>
  <?php if (!$unissued): ?>
  <div class="table-wrap"><table class="tbl fc"><tfoot class="fc-sum"><tr class="s-end"><th scope="row">Saldo proyeksi akhir Piutang Belum Terbit Invoice</th><td class="r num c-amt<?= bccomp($ubEnd, '0', 2) < 0 ? ' neg' : '' ?>"><?= e(money($ubEnd)) ?></td></tr></tfoot></table></div>
  <?php endif; ?>
  <p class="help" style="padding:10px 16px 14px;margin:0">Data langsung dari menu Piutang → Invoice Belum Terbit (bukan item proyeksi, tidak ada duplikat; bagian ini selalu tampil walau filter di atas aktif): menampilkan <b>sisa</b> per project (nominal awal − yang sudah diterbitkan). Saldo awal bagian ini = saldo proyeksi akhir bulan terakhir di atas; sisa belum terbit ditambahkan sebagai pemasukan sehingga menghasilkan saldo proyeksi akhir di bagian ini. Belum menjadi piutang jatuh tempo, <b>tidak mengubah saldo per bulan</b> di atas maupun pengingat; setiap kali sebagian diterbitkan, sisa di sini berkurang dan invoice yang terbit masuk Proyeksi sesuai tanggal jatuh tempo. Pencatatan yang sudah habis diterbitkan tidak lagi tampil di sini (histori ada di menu Piutang).</p>
</section>
</div>
