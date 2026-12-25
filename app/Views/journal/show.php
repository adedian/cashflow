<?php
/** @var array $e @var bool $canDelete */
$void = $e['voided_at'] !== null;
$td = '0.00'; $tc = '0.00';
foreach ($e['lines'] as $l) { $td = bcadd($td, (string) $l['debit'], 2); $tc = bcadd($tc, (string) $l['credit'], 2); }
?>
<section class="card">
  <div class="card-head"><div><h2><?= e($e['voucher_code'] ?: '#' . (int) $e['id']) ?> · <?= e(fmt_date($e['entry_date'])) ?></h2><span class="muted" style="font-size:12.5px">Jurnal memorial — dicatat oleh <?= e($e['created_name'] ?? '-') ?></span></div><?php if ($void): ?><span class="pill pill-gray">Dibatalkan</span><?php endif; ?></div>
  <?php if ($void): ?><div class="alert alert-warn mb-2">Dibatalkan <?= e(fmt_date($e['voided_at'], 'd/m/Y H:i')) ?> oleh <?= e($e['voided_name'] ?? '-') ?>. Alasan: <?= e($e['void_reason'] ?? '-') ?>. Tidak dihitung dalam Jurnal Umum, Buku Besar & Neraca Saldo.</div><?php endif; ?>
  <p><?= e($e['description']) ?></p>
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Akun</th><th>Memo</th><th class="r">Debit</th><th class="r">Kredit</th></tr></thead>
    <tbody>
      <?php foreach ($e['lines'] as $l): ?>
      <tr><td><span class="muted"><?= e($l['coa_code'] ?? '?') ?></span> <?= e($l['coa_name'] ?? '(akun dihapus)') ?></td><td><?= e($l['memo'] ?? '') ?></td>
        <td class="r num"><?= bccomp((string) $l['debit'], '0', 2) > 0 ? e(money($l['debit'], false)) : '' ?></td><td class="r num"><?= bccomp((string) $l['credit'], '0', 2) > 0 ? e(money($l['credit'], false)) : '' ?></td></tr>
      <?php endforeach; ?>
      <tr class="tot"><td colspan="2"><b>Total</b></td><td class="r num"><b><?= e(money($td, false)) ?></b></td><td class="r num"><b><?= e(money($tc, false)) ?></b></td></tr>
    </tbody></table></div>
  <?php if ($canDelete && !$void): ?>
  <form method="post" action="<?= e(url('/journal/' . (int) $e['id'] . '/void')) ?>" class="filters mt-2" data-confirm="Batalkan jurnal <?= e($e['voucher_code']) ?>? Riwayat tetap tersimpan." data-confirm-ok="Ya, batalkan">
    <?= csrf_field() ?>
    <div class="field grow"><label for="reason">Alasan pembatalan <span class="req">*</span></label><input class="input" id="reason" name="reason" maxlength="255" required></div>
    <div class="field" style="flex:0 0 auto"><button class="btn btn-danger" type="submit" data-no-lock>Batalkan</button></div>
  </form>
  <?php elseif ($canDelete && $void): ?>
  <form method="post" action="<?= e(url('/journal/' . (int) $e['id'] . '/restore')) ?>" class="mt-2"><?= csrf_field() ?><button class="btn btn-ghost" type="submit">Pulihkan</button></form>
  <?php endif; ?>
</section>
