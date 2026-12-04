<?php
/** @var array $e @var bool $canDelete @var bool $isAdmin */
$kinds = \App\Services\PettyCashService::KINDS;
$in = \App\Services\PettyCashService::isIn($e['kind']);
$void = $e['voided_at'] !== null;
?>
<section class="card">
  <div class="card-head">
    <div class="cell-flex">
      <span class="tx-ico <?= $in ? 'in' : 'out' ?>"><svg class="i"><use href="#i-<?= $in ? 'in' : 'out' ?>"/></svg></span>
      <div>
        <div class="muted" style="font-size:12.5px"><?= e($kinds[$e['kind']] ?? $e['kind']) ?></div>
        <div class="stat"><div class="v num <?= $in ? 'pos' : 'neg' ?>"><?= e(money($e['amount'])) ?></div></div>
      </div>
    </div>
    <?php if ($void): ?><span class="pill pill-gray">Dibatalkan</span><?php endif; ?>
  </div>
  <?php if ($void): ?><div class="alert alert-warn mb-2">Dibatalkan <?= e(fmt_date($e['voided_at'], 'd/m/Y H:i')) ?> oleh <?= e($e['voided_name'] ?? '-') ?>. Alasan: <?= e($e['void_reason'] ?? '-') ?>. Tidak dihitung dalam saldo kas kecil.</div><?php endif; ?>
  <dl class="kv">
    <dt>Tanggal</dt><dd><?= e(fmt_date($e['entry_date'])) ?></dd>
    <dt>Kode bukti</dt><dd><?= e($e['voucher_code'] ?: '-') ?></dd>
    <dt>Uraian</dt><dd><?= e($e['description']) ?></dd>
    <?php if ($e['kind'] === 'topup'): ?>
      <dt>Rekening bank sumber</dt><dd><?= e($e['source_name'] ?? '-') ?></dd>
      <dt>Transaksi bank</dt><dd><?php if ($e['transaction_id']): ?><a href="<?= e(url('/transactions/' . (int) $e['transaction_id'])) ?>"><?= e($e['tx_code'] ?: '#' . (int) $e['transaction_id']) ?></a><?= $e['tx_void'] !== null ? ' <span class="pill pill-gray">dibatalkan</span>' : '' ?><?php else: ?>-<?php endif; ?></dd>
    <?php else: ?>
      <dt>Penerima / pengambil</dt><dd><?= e($e['counterparty'] ?: '-') ?></dd>
      <dt>Kategori</dt><dd><?= e($e['category_name'] ?: 'Belum dikategorikan') ?></dd>
      <dt>Proyek</dt><dd><?= e($e['project_name'] ?: '-') ?></dd>
    <?php endif; ?>
    <dt>Catatan</dt><dd><?= e($e['note'] ?: '-') ?></dd>
    <dt>Dicatat</dt><dd><?= e($e['created_name'] ?? '-') ?> · <?= e(fmt_date($e['created_at'], 'd/m/Y H:i')) ?></dd>
  </dl>
  <?php if ($canDelete && !$void): ?>
  <form method="post" action="<?= e(url('/petty-cash/' . (int) $e['id'] . '/void')) ?>" class="filters mt-2" data-confirm="Batalkan catatan <?= e($e['voucher_code']) ?>? Riwayat tetap tersimpan.<?= $e['kind'] === 'topup' ? ' Transaksi bank isi ulang ikut dibatalkan.' : '' ?>" data-confirm-ok="Ya, batalkan">
    <?= csrf_field() ?>
    <div class="field grow"><label for="reason">Alasan pembatalan <span class="req">*</span></label><input class="input" id="reason" name="reason" maxlength="255" required></div>
    <div class="field" style="flex:0 0 auto"><button class="btn btn-danger" type="submit" data-no-lock>Batalkan</button></div>
  </form>
  <?php elseif ($canDelete && $void): ?>
  <form method="post" action="<?= e(url('/petty-cash/' . (int) $e['id'] . '/restore')) ?>" class="mt-2"><?= csrf_field() ?><button class="btn btn-ghost" type="submit">Pulihkan</button></form>
  <?php endif; ?>
</section>
