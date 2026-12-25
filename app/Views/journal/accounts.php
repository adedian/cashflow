<?php
/** @var array $coa @var array $rows @var ?array $edit @var array $types @var string $type @var string $q @var array $balances @var string $asOf @var bool $isAdmin @var array $subgroups @var array $accounts @var array $categories @var array $kinds @var int $unmappedAcc @var int $unmappedCat */
$isEdit = $edit !== null;
$opts = static function (?int $sel) use ($coa): string {
    $o = '<option value="0">— belum dipetakan —</option>';
    foreach ($coa as $c) {
        if (!$c['is_active'] && (int) $c['id'] !== (int) $sel) { continue; }
        $o .= '<option value="' . (int) $c['id'] . '"' . ((int) $c['id'] === (int) $sel ? ' selected' : '') . '>' . e($c['code'] . ' — ' . $c['name']) . '</option>';
    }
    return $o;
};
?>
<?php if ($isAdmin && ($unmappedAcc || $unmappedCat)): ?>
<div class="alert alert-warn mb-2"><?= (int) $unmappedAcc ?> rekening dan <?= (int) $unmappedCat ?> kategori belum dipetakan ke akun (catatannya belum dijurnal).
  <form method="post" action="<?= e(url('/journal/defaults')) ?>" style="display:inline" data-confirm="Terapkan pemetaan bawaan? Rekening tanpa akun dibuatkan akun sendiri; hanya kategori yang akunnya jelas yang dipetakan, sisanya dibiarkan kosong. Pemetaan yang sudah diisi tidak diubah." data-confirm-ok="Ya, terapkan"><?= csrf_field() ?><button class="btn btn-sm" type="submit" data-no-lock>Terapkan pemetaan bawaan</button></form></div>
<?php endif; ?>

<section class="card">
  <form class="filters" method="get" action="<?= e(url('/journal/accounts')) ?>">
    <div class="field grow"><label for="q">Cari</label><input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Kode atau nama akun…" maxlength="100"></div>
    <div class="field"><label for="kelompok">Kelompok</label>
      <select class="input" id="kelompok" name="kelompok" data-no-combo>
        <option value="">Semua</option>
        <?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/journal/accounts')) ?>">Reset</a>
    </div>
  </form>
</section>

<?php if ($isAdmin): ?>
<section class="card mt-2" id="coa-form">
  <div class="card-head"><h2><?= $isEdit ? 'Ubah akun ' . e($edit['code']) : 'Tambah akun' ?></h2></div>
  <form method="post" action="<?= e(url('/journal/accounts' . ($isEdit ? '/' . (int) $edit['id'] : ''))) ?>" class="filters">
    <?= csrf_field() ?>
    <?php if ($isEdit): ?>
      <div class="field"><label>Kode</label><input class="input" value="<?= e($edit['code']) ?>" disabled></div>
    <?php else: ?>
      <div class="field"><label for="cc">Kode (6 angka) <span class="req">*</span></label><input class="input" id="cc" name="code" maxlength="6" inputmode="numeric" pattern="\d{6}" required placeholder="mis. 516100"></div>
    <?php endif; ?>
    <div class="field grow"><label for="cn">Nama akun <span class="req">*</span></label><input class="input" id="cn" name="name" maxlength="160" required value="<?= e($edit['name'] ?? '') ?>"></div>
    <div class="field"><label for="ct">Kelompok</label>
      <select class="input" id="ct" name="type" data-no-combo<?= $isEdit && $edit['is_system'] ? ' disabled' : '' ?>>
        <?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>" <?= ($edit['type'] ?? 'expense') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select><?php if ($isEdit && $edit['is_system']): ?><input type="hidden" name="type" value="<?= e($edit['type']) ?>"><?php endif; ?></div>
    <div class="field"><label for="cs">Jenis akun</label><input class="input" id="cs" name="subgroup" maxlength="60" list="coaSub" value="<?= e($edit['subgroup'] ?? '') ?>" placeholder="mis. Kas &amp; Bank">
      <datalist id="coaSub"><?php foreach ($subgroups as $s): ?><option value="<?= e($s) ?>"></option><?php endforeach; ?></datalist></div>
    <div class="field"><label for="cb">Saldo normal</label>
      <select class="input" id="cb" name="normal_balance" data-no-combo<?= $isEdit && $edit['is_system'] ? ' disabled' : '' ?>>
        <?php if (!$isEdit): ?><option value="">Ikuti kelompok</option><?php endif; ?>
        <option value="D" <?= ($edit['normal_balance'] ?? '') === 'D' ? 'selected' : '' ?>>Debit</option>
        <option value="K" <?= ($edit['normal_balance'] ?? '') === 'K' ? 'selected' : '' ?>>Kredit</option>
      </select></div>
    <?php if ($isEdit): ?><div class="field" style="flex:0 0 auto;align-self:center"><label class="check"><input type="checkbox" name="is_active" value="1" <?= $edit['is_active'] ? 'checked' : '' ?><?= $edit['is_system'] ? ' disabled' : '' ?>>Aktif</label></div><?php endif; ?>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Tambah akun' ?></button>
      <?php if ($isEdit): ?><a class="btn btn-ghost" href="<?= e(url('/journal/accounts')) ?>">Batal</a><?php endif; ?></div>
  </form>
</section>
<?php endif; ?>

<div class="jr-scroll mt-2">
<section class="card card-flush jr-list">
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Kode</th><th>Nama akun</th><th>Kelompok</th><th>Jenis akun</th><th>Saldo normal</th><th>Status</th><th class="r">Saldo akhir</th><?php if ($isAdmin): ?><th class="r">Aksi</th><?php endif; ?></tr></thead>
    <tbody>
      <?php foreach ($rows as $c): $used = (int) $c['n_acc'] + (int) $c['n_cat'] + (int) $c['n_lines']; $bal = $balances[(int) $c['id']] ?? '0.00'; ?>
      <tr class="<?= $c['is_active'] ? '' : 'voided' ?>">
        <td class="nowrap"><b><a href="<?= e(url('/journal/ledger?coa=' . (int) $c['id'])) ?>"><?= e($c['code']) ?></a></b></td>
        <td><?= e($c['name']) ?><?= $c['is_system'] ? ' <span class="pill pill-gray">sistem</span>' : '' ?><?php if ($isAdmin && $used): ?><div class="sub">dipakai: <?= (int) $c['n_acc'] ?> rekening · <?= (int) $c['n_cat'] ?> kategori · <?= (int) $c['n_lines'] ?> baris jurnal memorial</div><?php endif; ?></td>
        <td><?= e($types[$c['type']] ?? $c['type']) ?></td>
        <td><?= e($c['subgroup'] ?? '') ?></td>
        <td><?= $c['normal_balance'] === 'D' ? 'Debit' : 'Kredit' ?></td>
        <td><?= $c['is_active'] ? '<span class="pill pill-green">Aktif</span>' : '<span class="pill pill-gray">Nonaktif</span>' ?></td>
        <td class="r num"><?= bccomp($bal, '0', 2) === 0 ? '' : e(money($bal, false)) ?></td>
        <?php if ($isAdmin): ?>
        <td class="r nowrap">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('/journal/accounts?edit=' . (int) $c['id'])) ?>#coa-form">Ubah</a>
          <?php if (!$c['is_system'] && $used === 0): ?><form method="post" action="<?= e(url('/journal/accounts/' . (int) $c['id'] . '/delete')) ?>" style="display:inline" data-confirm="Hapus akun <?= e($c['code']) ?> (<?= e($c['name']) ?>)?" data-confirm-ok="Ya, hapus"><?= csrf_field() ?><button class="btn btn-ghost btn-sm" type="submit" data-no-lock>Hapus</button></form><?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="<?= $isAdmin ? 8 : 7 ?>" class="muted">Tidak ada akun yang cocok.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<p class="help mt-1">Saldo akhir s.d. <?= e(fmt_date($asOf)) ?> menurut saldo normal akun (minus = berlawanan dengan saldo normalnya). Catatan yang belum dipetakan belum termasuk.</p>

<?php if ($isAdmin): ?>
<form method="post" action="<?= e(url('/journal/mapping')) ?>" class="mt-2">
  <?= csrf_field() ?>
  <div class="grid g-2">
    <section class="card card-flush">
      <div class="card-head"><h2>Rekening bank → akun</h2></div>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>Rekening</th><th>Akun jurnal</th></tr></thead>
        <tbody>
          <?php foreach ($accounts as $a): ?>
          <tr class="<?= $a['is_active'] ? '' : 'voided' ?>"><td><b><?= e($a['code']) ?></b><div class="sub"><?= e($a['name']) ?></div></td>
            <td><select class="input" name="acc_coa[<?= (int) $a['id'] ?>]" data-combo><?= $opts($a['coa_id'] !== null ? (int) $a['coa_id'] : null) ?></select></td></tr>
          <?php endforeach; ?>
          <?php if (!$accounts): ?><tr><td colspan="2" class="muted">Belum ada rekening.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
    <section class="card card-flush">
      <div class="card-head"><h2>Kategori → akun lawan</h2></div>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>Kategori</th><th>Akun jurnal</th></tr></thead>
        <tbody>
          <?php foreach ($categories as $k): ?>
          <tr class="<?= $k['is_active'] ? '' : 'voided' ?>"><td><?= e($k['name']) ?><div class="sub"><?= e($kinds[$k['kind']] ?? $k['kind']) ?></div></td>
            <td><select class="input" name="cat_coa[<?= (int) $k['id'] ?>]" data-combo><?= $opts($k['coa_id'] !== null ? (int) $k['coa_id'] : null) ?></select></td></tr>
          <?php endforeach; ?>
          <?php if (!$categories): ?><tr><td colspan="2" class="muted">Belum ada kategori.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
  </div>
  <div class="mt-2" style="display:flex;gap:10px;flex-wrap:wrap"><button class="btn" type="submit" data-no-lock>Simpan pemetaan</button></div>
  <p class="help mt-1">Mutasi Masuk: <b>Debit</b> akun rekening, <b>Kredit</b> akun kategori. Mutasi Keluar: <b>Debit</b> akun kategori, <b>Kredit</b> akun rekening. Transfer otomatis antar rekening: <b>Debit</b> rekening penerima, <b>Kredit</b> rekening sumber. Dana Kas Kecil dari bank memakai kategori “Kas Kecil” → akun <b>112000 Kas Kecil</b>. Yang belum dipetakan tidak dijurnal.</p>
</form>
<?php endif; ?>
</div>
