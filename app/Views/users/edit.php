<?php /** Ubah pengguna + penyesuaian hak akses per pengguna (meniru Edit User di sistem stok).
 * @var array $u @var int $me @var array $roles @var array $modules @var array $actionLabels @var array $overrides @var array $matrix @var array $errors */
$self = (int) $u['id'] === $me;
$hasOverrides = !empty($overrides);
$err = static fn(string $k) => isset($errors[$k]) ? '<div class="help" style="color:var(--red)">' . e($errors[$k]) . '</div>' : '';
?>
<section class="card" style="max-width:900px">
  <form method="post" action="<?= e(url('/users/' . (int) $u['id'] . '/edit')) ?>" id="userForm">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Data pengguna</h2></div>
    <div class="filters" style="align-items:flex-start">
      <div class="field grow"><label for="fn">Nama lengkap <span class="req">*</span></label><input class="input" id="fn" name="full_name" maxlength="120" required value="<?= e($u['full_name']) ?>"><?= $err('full_name') ?></div>
      <div class="field"><label for="roleSelect">Role <span class="req">*</span></label>
        <select class="input" id="roleSelect" name="role" data-no-combo required<?= $self ? ' disabled title="Peran akun sendiri tidak dapat diubah"' : '' ?>>
          <?php foreach ($roles as $k => $label): ?><option value="<?= e($k) ?>"<?= $u['role'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select><?= $err('role') ?></div>
      <div class="field"><label for="un">Username <span class="req">*</span></label><input class="input" id="un" name="username" maxlength="50" required autocomplete="off" value="<?= e($u['username']) ?>"><?= $err('username') ?></div>
      <div class="field"><label for="pw">Password</label><input class="input" id="pw" name="password" type="password" autocomplete="new-password" placeholder="Kosongkan jika tidak ingin mengubah"><?= $err('password') ?></div>
    </div>

    <div class="card-head" style="margin-top:18px">
      <div><h2>Hak akses</h2>
        <p class="help" style="margin:2px 0 0">Secara bawaan pengguna mengikuti hak akses perannya. Aktifkan penyesuaian untuk memberi / mencabut akses tertentu khusus pengguna ini.</p></div>
      <label class="check"><input type="checkbox" name="customize_permissions" id="customizePerms" value="1"<?= $hasOverrides ? ' checked' : '' ?>>Sesuaikan akses untuk pengguna ini</label>
    </div>

    <div id="permSAWarn" class="alert alert-info" style="display:none">Peran <b>Super Admin</b> selalu memiliki seluruh akses — penyesuaian tidak berlaku.</div>

    <div id="permPanel" style="display:none">
      <div class="alert alert-warn">Baris <span class="pill pill-yellow">kuning</span> = berbeda dari bawaan peran. Master Data, Impor Excel, Audit Log, Pengguna, Pengaturan &amp; Backup, Proyeksi, Catatan, dan Tutup bulan tetap khusus Super Admin dan tidak dapat disesuaikan.</div>
      <div class="table-wrap"><table class="tbl perm-table">
        <thead><tr><th style="min-width:200px">Modul</th><th style="min-width:130px">Aksi</th><th class="c" style="width:90px">Boleh?</th></tr></thead>
        <tbody id="permBody">
        <?php foreach ($modules as $mod => $def): $first = true; foreach ($def['actions'] as $act => $_): $key = $mod . '.' . $act; ?>
          <tr>
            <?php if ($first): ?><td rowspan="<?= count($def['actions']) ?>"><b><?= e($def['label']) ?></b></td><?php $first = false; endif; ?>
            <td><span class="pill pill-gray"><?= e($actionLabels[$act] ?? $act) ?></span></td>
            <td class="c"><input type="checkbox" name="uperm[<?= e($key) ?>]" value="1" data-key="<?= e($key) ?>" disabled></td>
          </tr>
        <?php endforeach; endforeach; ?>
        </tbody></table></div>
    </div>

    <script id="perm-data" type="application/json"><?= json_encode(['matrix' => $matrix, 'overrides' => (object) $overrides, 'self' => $self], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>

    <div style="display:flex;gap:10px;margin-top:16px">
      <button class="btn" type="submit"><svg class="i i-sm"><use href="#i-check"/></svg>Simpan</button>
      <a class="btn btn-ghost" href="<?= e(url('/users')) ?>">Batal</a>
    </div>
  </form>
</section>
