<?php
/** @var array{n:int,in:string,out:string} $sum @var array $groups @var array $rows @var int $total @var string $only @var int $page @var int $pages @var array $coa @var bool $isAdmin @var bool $lock */
$srcLabel = \App\Services\JournalService::SRC_LABEL;
$m = static fn($v) => bccomp((string) $v, '0', 2) === 0 ? '' : money($v, false);
$opts = static function () use ($coa): string {
    $o = '<option value="0">— pilih akun —</option>';
    foreach ($coa as $c) {
        if ($c['is_active']) {
            $o .= '<option value="' . (int) $c['id'] . '">' . e($c['code'] . ' — ' . $c['name']) . '</option>';
        }
    }
    return $o;
};
$link = static fn(array $q) => url('/journal/unmapped') . ($q ? '?' . http_build_query($q) : '');
?>
<?php if (!$sum['n']): ?>
<div class="alert alert-ok">Semua catatan sudah dapat dijurnal. Tidak ada yang menunggu pemetaan.</div>
<?php else: ?>
<div class="alert alert-warn"><b><?= (int) $sum['n'] ?> catatan belum dijurnal</b> (masuk <?= e(money($sum['in'])) ?>, keluar <?= e(money($sum['out'])) ?>). Begitu akunnya diisi, catatan otomatis masuk Buku Besar.<?= $lock ? ' Tutup bulan aktif: hanya periode berjalan yang tampil.' : '' ?></div>

<div class="jr-scroll mt-2">
<?php if ($isAdmin): ?><form method="post" action="<?= e(url('/journal/mapping')) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="unmapped"><?php endif; ?>
<section class="card card-flush jr-list mt-2">
  <div class="card-head"><h2>Yang belum punya akun</h2></div>
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Rekening / kategori</th><th class="r">Catatan</th><th class="r">Masuk</th><th class="r">Keluar</th><?php if ($isAdmin): ?><th>Petakan ke akun</th><?php endif; ?></tr></thead>
    <tbody>
      <?php foreach ($groups as $k => $g): ?>
      <tr>
        <td><a href="<?= e($link(['only' => $k])) ?>"><?= e($g['name']) ?></a><div class="sub"><?= $g['t'] === 'acc' ? 'Rekening' : 'Kategori' ?></div></td>
        <td class="r num"><?= (int) $g['n'] ?></td>
        <td class="r num"><?= e($m($g['in'])) ?></td>
        <td class="r num"><?= e($m($g['out'])) ?></td>
        <?php if ($isAdmin): ?><td><?php if ($g['id']): ?><select class="input" name="<?= $g['t'] === 'acc' ? 'acc_coa' : 'cat_coa' ?>[<?= (int) $g['id'] ?>]" data-combo aria-label="Akun untuk <?= e($g['name']) ?>"><?= $opts() ?></select><?php else: ?><span class="muted">Isi kategorinya di transaksi</span><?php endif; ?></td><?php endif; ?>
      </tr>
      <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php if ($isAdmin): ?><div class="mt-2"><button class="btn" type="submit" data-no-lock>Simpan pemetaan</button></div></form><?php endif; ?>

<section class="card card-flush jr-list mt-2">
  <div class="card-head"><h2>Catatan yang menunggu (<?= (int) $total ?>)</h2><?php if ($only !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= e($link([])) ?>">Tampilkan semua</a><?php endif; ?></div>
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Tanggal</th><th>Bukti</th><th>Sumber</th><th>Keterangan</th><th>Menunggu akun</th><th class="r">Masuk</th><th class="r">Keluar</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $p): ?>
      <tr>
        <td class="nowrap"><?= e(fmt_date($p['date'])) ?></td>
        <td class="nowrap"><?php if ($p['ref']): ?><a href="<?= e(url($p['ref'])) ?>"><?= e($p['code'] ?: '#' . $p['id']) ?></a><?php else: ?><?= e($p['code'] ?: '—') ?><?php endif; ?></td>
        <td><?= e($srcLabel[$p['src']] ?? $p['src']) ?></td>
        <td><?= e($p['desc']) ?></td>
        <td><?= e(implode(', ', array_unique(array_column($p['missing'], 'name')))) ?></td>
        <td class="r num"><?= e($m($p['in'])) ?></td>
        <td class="r num"><?= e($m($p['out'])) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php if ($pages > 1): ?>
<p class="mt-1">
  <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e($link(array_filter(['only' => $only, 'page' => $page - 1]))) ?>">‹ Sebelumnya</a><?php endif; ?>
  <span class="muted">Halaman <?= (int) $page ?> dari <?= (int) $pages ?></span>
  <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= e($link(array_filter(['only' => $only, 'page' => $page + 1]))) ?>">Berikutnya ›</a><?php endif; ?>
</p>
<?php endif; ?>
</div>
<?php endif; ?>
