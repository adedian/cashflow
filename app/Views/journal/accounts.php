<?php
/** @var array $coa @var ?array $edit @var array $types @var array $accounts @var array $categories @var array $kinds @var int $unmappedAcc @var int $unmappedCat */
$isEdit = $edit !== null;
$opts = static function (?int $sel, bool $blank = true) use ($coa): string {
    $o = $blank ? '<option value="0">— belum dipetakan —</option>' : '';
    foreach ($coa as $c) {
        if (!$c['is_active'] && (int) $c['id'] !== (int) $sel) { continue; }
        $o .= '<option value="' . (int) $c['id'] . '"' . ((int) $c['id'] === (int) $sel ? ' selected' : '') . '>' . e($c['code'] . ' — ' . $c['name']) . '</option>';
    }
    return $o;
};
?>
<?php if ($unmappedAcc || $unmappedCat): ?>
<div class="alert alert-warn mb-2"><?= (int) $unmappedAcc ?> rekening dan <?= (int) $unmappedCat ?> kategori belum dipetakan ke akun (jurnalnya masuk akun sementara <b>9-9999</b>).
  <form method="post" action="<?= e(url('/journal/defaults')) ?>" style="display:inline" data-confirm="Terapkan pemetaan bawaan? Rekening tanpa akun dibuatkan akun sendiri; kategori tanpa akun dipetakan menurut jenisnya. Pemetaan yang sudah diisi tidak diubah." data-confirm-ok="Ya, terapkan"><?= csrf_field() ?><button class="btn btn-sm" type="submit" data-no-lock>Terapkan pemetaan bawaan</button></form></div>
<?php endif; ?>

<section class="card" id="coa-form">
  <div class="card-head"><h2><?= $isEdit ? 'Ubah akun ' . e($edit['code']) : 'Tambah akun' ?></h2></div>
  <form method="post" action="<?= e(url('/journal/accounts' . ($isEdit ? '/' . (int) $edit['id'] : ''))) ?>" class="form-grid">
    <?= csrf_field() ?>
    <?php if ($isEdit): ?>
      <div class="field"><label>Kode</label><input class="input" value="<?= e($edit['code']) ?>" disabled></div>
    <?php else: ?>
      <div class="field"><label for="cc">Kode <span class="req">*</span></label><input class="input" id="cc" name="code" maxlength="20" required placeholder="mis. 6-1100"></div>
    <?php endif; ?>
    <div class="field"><label for="cn">Nama akun <span class="req">*</span></label><input class="input" id="cn" name="name" maxlength="160" required value="<?= e($edit['name'] ?? '') ?>"></div>
    <div class="field"><label for="ct">Jenis</label>
      <select class="input" id="ct" name="type" data-no-combo<?= $isEdit && $edit['is_system'] ? ' disabled' : '' ?>>
        <?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>" <?= ($edit['type'] ?? 'expense') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select><?php if ($isEdit && $edit['is_system']): ?><input type="hidden" name="type" value="<?= e($edit['type']) ?>"><?php endif; ?></div>
    <?php if ($isEdit): ?><div class="field" style="justify-content:flex-end"><label class="check"><input type="checkbox" name="is_active" value="1" <?= $edit['is_active'] ? 'checked' : '' ?><?= $edit['is_system'] ? ' disabled' : '' ?>>Aktif</label></div><?php endif; ?>
    <div class="field full" style="align-items:flex-start"><div style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Tambah akun' ?></button>
      <?php if ($isEdit): ?><a class="btn btn-ghost" href="<?= e(url('/journal/accounts')) ?>">Batal</a><?php endif; ?></div></div>
  </form>
</section>

<section class="card card-flush mt-2">
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Kode</th><th>Nama akun</th><th>Jenis</th><th class="r">Dipakai</th><th>Status</th><th class="r">Aksi</th></tr></thead>
    <tbody>
      <?php foreach ($coa as $c): $used = (int) $c['n_acc'] + (int) $c['n_cat'] + (int) $c['n_lines']; ?>
      <tr class="<?= $c['is_active'] ? '' : 'voided' ?>">
        <td class="nowrap"><b><?= e($c['code']) ?></b></td><td><?= e($c['name']) ?><?= $c['is_system'] ? ' <span class="pill pill-gray">sistem</span>' : '' ?></td>
        <td><?= e($types[$c['type']] ?? $c['type']) ?></td>
        <td class="r num"><?= (int) $c['n_acc'] ?> rek · <?= (int) $c['n_cat'] ?> kat · <?= (int) $c['n_lines'] ?> jurnal</td>
        <td><?= $c['is_active'] ? '<span class="pill pill-green">Aktif</span>' : '<span class="pill pill-gray">Nonaktif</span>' ?></td>
        <td class="r nowrap">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('/journal/accounts?edit=' . (int) $c['id'])) ?>#coa-form">Ubah</a>
          <?php if (!$c['is_system'] && $used === 0): ?><form method="post" action="<?= e(url('/journal/accounts/' . (int) $c['id'] . '/delete')) ?>" style="display:inline" data-confirm="Hapus akun <?= e($c['code']) ?> (<?= e($c['name']) ?>)?" data-confirm-ok="Ya, hapus"><?= csrf_field() ?><button class="btn btn-ghost btn-sm" type="submit" data-no-lock>Hapus</button></form><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody></table></div>
</section>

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
  <p class="help mt-1">Mutasi Masuk: <b>Debit</b> akun rekening, <b>Kredit</b> akun kategori. Mutasi Keluar: <b>Debit</b> akun kategori, <b>Kredit</b> akun rekening. Isi ulang Kas Kecil memakai kategori “Isi Kas Kecil” → akun <b>1-1100 Kas Kecil</b>. Yang belum dipetakan masuk akun sementara <b>9-9999</b> agar jurnal tetap seimbang.</p>
</form>
