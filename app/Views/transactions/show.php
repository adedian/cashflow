<?php
/** @var array $t @var array $lines @var array $itemRows @var array $hist @var bool $isAdmin @var bool $canDelete @var array $related @var ?array $fcDecision @var string $cpHolder @var ?array $mirrorSrc @var ?array $mirrorOut */
$inn = bccomp((string) $t['debit'], '0', 2) !== 0;
$amount = $inn ? $t['debit'] : $t['credit'];
$void = $t['voided_at'] !== null;
?>
<?php if (!empty($fcDecision)): ?><?= \App\Core\View::partial('forecast/_decision', $fcDecision) ?><?php endif; ?>
<section class="grid g-main mt-2">
  <div class="card">
    <div class="card-head">
      <div class="cell-flex">
        <span class="tx-ico <?= $inn ? 'in' : 'out' ?>"><svg class="i"><use href="#i-<?= $inn ? 'in' : 'out' ?>"/></svg></span>
        <div>
          <div class="muted" style="font-size:12.5px"><?= $inn ? 'Mutasi Masuk' : 'Mutasi Keluar' ?></div>
          <div class="stat"><div class="v num <?= $inn ? 'pos' : 'neg' ?>"><?= e(money($amount)) ?></div></div>
        </div>
      </div>
      <?php if ($void): ?><span class="pill pill-gray">Dibatalkan</span><?php endif; ?>
    </div>
    <?php if (!empty($mirrorSrc)): ?>
      <div class="alert alert-info mb-2">Mutasi ini <b>tercatat otomatis</b> dari transaksi <a href="<?= e(url('/transactions/' . (int) $mirrorSrc['id'])) ?>"><?= e($mirrorSrc['voucher_code'] ?: '#' . $mirrorSrc['id']) ?></a> di <?= e($mirrorSrc['account_name']) ?> (bukan pendapatan / biaya). Tidak dapat diubah atau dibatalkan sendiri; ubah atau batalkan transaksi asalnya, mutasi ini ikut berubah.</div>
    <?php elseif (!empty($mirrorOut)): ?>
      <div class="alert alert-info mb-2">Pihak transaksi ini adalah rekening internal, sehingga mutasi lawannya <?= $mirrorOut['voided_at'] === null ? 'tercatat otomatis' : '(dibatalkan)' ?> di <b><?= e($mirrorOut['account_name']) ?></b>: <a href="<?= e(url('/transactions/' . (int) $mirrorOut['id'])) ?>"><?= e($mirrorOut['voucher_code'] ?: '#' . $mirrorOut['id']) ?></a>. Perubahan atau pembatalan transaksi ini ikut diterapkan di sana.</div>
    <?php endif; ?>
    <?php if ($void): ?>
      <div class="alert alert-warn mb-2">Dibatalkan <?= e(fmt_date($t['voided_at'], 'd/m/Y H:i')) ?> oleh <?= e($t['voided_name'] ?? '-') ?>. Alasan: <?= e($t['void_reason'] ?? '-') ?>. Transaksi ini tidak dihitung dalam saldo.</div>
    <?php endif; ?>
    <dl class="kv">
      <dt>Tanggal</dt><dd><?= e(fmt_date($t['tx_date'])) ?></dd>
      <dt>Kode bukti</dt><dd><?= e($t['voucher_code'] ?: '-') ?></dd>
      <dt>Rekening</dt><dd><?= e($t['account_name']) ?></dd>
      <dt>Pihak</dt><dd><?= e($t['counterparty'] ?: '-') ?></dd>
      <?php if ($isAdmin): ?><dt>Detail rekening pihak</dt><dd><?= e(cp_label($t['counterparty_detail']) ?: '-') ?></dd><?php endif; ?>
      <?php if ($isAdmin && ($cpHolder ?? '') !== ''): ?><dt>Nama pemilik rekening</dt><dd><?= e($cpHolder) ?></dd><?php endif; ?>
      <?php if (!$itemRows): ?>
      <dt>Kategori</dt><dd><?= e($t['category_name'] ?: 'Belum dikategorikan') ?><?php if ($t['category_kind']): ?> <span class="pill pill-blue"><?= e($t['category_kind']) ?></span><?php endif; ?></dd>
      <dt>Proyek</dt><dd><?= e($t['project_name'] ?: '-') ?></dd>
      <?php endif; ?>
      <?php if ($itemRows): ?>
      <dt>Uraian</dt><dd>
        <?php $hasRef = (bool) array_filter($itemRows, static fn($l) => trim((string) ($l['ref_no'] ?? '')) !== ''); $hasNote = (bool) array_filter($itemRows, static fn($l) => trim((string) ($l['note'] ?? '')) !== ''); ?>
        <table class="tbl tx-lines"><thead><tr><th>#</th><th>Uraian</th><?php if ($hasRef): ?><th>No. Invoice / PO</th><?php endif; ?><th>Kategori</th><th>Proyek</th><th class="r">Jumlah</th><?php if ($hasNote): ?><th>Catatan</th><?php endif; ?></tr></thead><tbody>
          <?php foreach ($itemRows as $l): $neg = bccomp((string) $l['amount'], '0', 2) < 0; ?>
          <tr><td><?= (int) $l['line_no'] ?>.</td><td><?= e($l['description']) ?><?php if (($l['pph_pct'] ?? null) !== null): ?> <span class="pill pill-yellow" title="Baris potongan PPh otomatis: <?= e(\App\Services\TransactionService::pctText($l['pph_pct'])) ?>% × (jumlah uraian ÷ 0,11)">PPh otomatis</span><?php endif; ?></td><?php if ($hasRef): ?><td><?= e($l['ref_no'] ?? '') ?></td><?php endif; ?><td><?= e($l['category_name'] ?? 'Belum dikategorikan') ?></td><td><?= e($l['project_name'] ?? '-') ?></td><td class="r num <?= $neg ? 'neg' : '' ?>"><?= e(money($l['amount'])) ?></td><?php if ($hasNote): ?><td><?= e($l['note'] ?? '') ?></td><?php endif; ?></tr>
          <?php endforeach; ?>
          <tr class="tot"><td></td><td colspan="<?= 1 + ($hasRef ? 1 : 0) + 2 ?>"><b>Total</b></td><td class="r num"><b><?= e(money($amount)) ?></b></td><?php if ($hasNote): ?><td></td><?php endif; ?></tr>
        </tbody></table>
      </dd>
      <?php elseif (count($lines) > 1): ?>
      <dt>Uraian</dt><dd>
        <table class="tbl tx-lines"><tbody>
          <?php foreach ($lines as $i => $l): $neg = bccomp($l['amount'], '0', 2) < 0; ?>
          <tr><td><?= $i + 1 ?>.</td><td><?= e($l['description']) ?></td><td class="r num <?= $neg ? 'neg' : '' ?>"><?= e(money($l['amount'])) ?></td></tr>
          <?php endforeach; ?>
          <tr class="tot"><td></td><td><b>Total</b></td><td class="r num"><b><?= e(money($amount)) ?></b></td></tr>
        </tbody></table>
      </dd>
      <?php else: ?>
      <dt>Uraian</dt><dd><?= e($t['description'] ?: '-') ?></dd>
      <?php endif; ?>
      <dt>No. referensi (invoice/PO)</dt><dd><?= e($t['ref_no'] ?: '-') ?></dd>
      <?php if (trim((string) ($t['note'] ?? '')) !== '' || !$itemRows): ?><dt>Catatan</dt><dd style="white-space:pre-wrap"><?= e($t['note'] ?: '-') ?></dd><?php endif; ?>
      <dt>Status data</dt><dd><?= !empty($t['incomplete']) ? '<span class="pill pill-red">Belum komplit</span>' : '<span class="pill pill-green">Komplit</span>' ?></dd>
      <?php if ($isAdmin && !empty($t['flag'])): ?><dt>Perlu ditinjau</dt><dd><span class="pill pill-yellow"><?= e($t['flag']) ?></span></dd><?php endif; ?>
      <?php if ($isAdmin && !empty($t['source_sheet'])): ?><dt>Sumber Excel</dt><dd><?= e($t['source_sheet']) ?> baris <?= (int) $t['source_row'] ?></dd><?php endif; ?>
      <?php if ($related['links'] || $related['legacy']): ?><dt>Terhubung ke</dt><dd>
        <?php foreach ($related['links'] as $rl): $path = ['debt' => '/debts/', 'invoice' => '/invoices/', 'forecast' => '/forecast/'][$rl['type']]; $nm = ['debt' => 'Hutang', 'invoice' => 'Piutang', 'forecast' => 'Proyeksi'][$rl['type']]; ?>
          <div><a class="pill pill-blue" href="<?= e(url($path . (int) $rl['sid'])) ?>"><?= e($rl['tag'] ?? $nm) ?></a> <?= e(trim(($rl['party'] ?? '') . ' · ' . ($rl['title'] ?? ''), ' ·')) ?> — <?= $rl['type'] === 'debt' ? 'pembayaran' : ($rl['type'] === 'invoice' ? 'penerimaan' : 'realisasi') ?> <b><?= e(money($rl['link_amount'])) ?></b><?= $void ? ' <span class="pill pill-gray">tidak dihitung (transaksi dibatalkan)</span>' : '' ?></div>
        <?php endforeach; ?>
        <?php foreach ($related['legacy'] as $ri): ?><div><a class="pill pill-green" href="<?= e(url('/invoices/' . (int) $ri['id'])) ?>">Piutang <?= $ri['kind'] === 'lampu' ? 'Lampu' : 'Proyek' ?></a> <?= e($ri['customer']) ?><?= $ri['invoice_no'] ? ' · ' . e($ri['invoice_no']) : '' ?> — bukti penerimaan historis (dibayar <?= e(money($ri['paid'])) ?>)</div><?php endforeach; ?>
      </dd><?php endif; ?>
      <dt>Dibuat</dt><dd><?= e(fmt_date($t['created_at'], 'd/m/Y H:i')) ?> <?= $t['created_name'] ? 'oleh ' . e($t['created_name']) : '' ?></dd>
      <dt>Terakhir diubah</dt><dd><?= e(fmt_date($t['updated_at'], 'd/m/Y H:i')) ?> <?= $t['updated_name'] ? 'oleh ' . e($t['updated_name']) : '' ?></dd>
    </dl>

    <?php if (!empty($canDelete) && empty($mirrorSrc)): ?>
    <div class="mt-3" style="display:flex;gap:10px;flex-wrap:wrap">
      <?php if (!$void): ?>
        <form method="post" action="<?= e(url('/transactions/' . (int) $t['id'] . '/void')) ?>" data-confirm="Batalkan transaksi ini? Transaksi tidak lagi dihitung dalam saldo, tetapi riwayatnya tetap tersimpan dan dapat dipulihkan." data-confirm-title="Batalkan transaksi" data-confirm-ok="Ya, batalkan" data-reason="required">
          <?= csrf_field() ?><input type="hidden" name="reason" value="">
          <button class="btn btn-danger" type="submit" data-no-lock><svg class="i i-sm"><use href="#i-trash"/></svg>Batalkan (void)</button>
        </form>
      <?php else: ?>
        <form method="post" action="<?= e(url('/transactions/' . (int) $t['id'] . '/restore')) ?>" data-confirm="Pulihkan transaksi ini? Nilainya akan dihitung kembali dalam saldo." data-confirm-title="Pulihkan transaksi" data-confirm-ok="Ya, pulihkan">
          <?= csrf_field() ?><button class="btn" type="submit" data-no-lock><svg class="i i-sm"><use href="#i-refresh"/></svg>Pulihkan</button>
        </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($isAdmin): ?>
  <div class="card">
    <div class="card-head"><h3>Riwayat perubahan</h3></div>
    <?php if (!$hist): ?><p class="muted">Belum ada riwayat tercatat untuk transaksi ini (data hasil impor).</p><?php else: ?>
      <div class="tx-list">
      <?php foreach ($hist as $h): ?>
        <div class="tx-item" style="grid-template-columns:1fr">
          <div><div class="t" style="white-space:normal"><?= e($h['summary']) ?></div><div class="s"><?= e(fmt_date($h['created_at'], 'd/m/Y H:i')) ?> · <?= e($h['username'] ?? '-') ?> · <?= e($h['action']) ?></div></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>
