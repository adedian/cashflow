<?php
/** @var array $t @var array $errors @var ?int $id @var array $coa @var array $templates */
$v = static fn(string $k, $d = '') => $t[$k] ?? $d;
$fe = static fn(string $k) => isset($errors[$k]) ? '<div class="err">' . e($errors[$k]) . '</div>' : '';
$action = $id ? url('/journal/' . $id) : url('/journal');
$lines = $t['lines'] ?? [];
$lines = $lines ?: [['coa_id' => '', 'debit' => '', 'credit' => '', 'memo' => '']];
$coaOpts = '';
foreach ($coa as $c) {
    $coaOpts .= '<option value="' . (int) $c['id'] . '">' . e($c['code'] . ' — ' . $c['name']) . '</option>';
}
$renderLine = static function (array $l) use ($coaOpts): string {
    $cid = (string) ($l['coa_id'] ?? '');
    $opts = $cid !== '' ? str_replace('value="' . (int) $cid . '">', 'value="' . (int) $cid . '" selected>', $coaOpts) : $coaOpts;
    return '<div class="jl-row">'
        . '<select class="input jl-coa" name="line_coa[]" aria-label="Akun" data-combo data-combo-placeholder="Ketik untuk mencari akun…"><option value="">— pilih akun —</option>' . $opts . '</select>'
        . '<input class="input num jl-d" name="line_debit[]" inputmode="decimal" autocomplete="off" placeholder="Debit" aria-label="Debit" value="' . e((string) ($l['debit'] ?? '')) . '">'
        . '<input class="input num jl-c" name="line_credit[]" inputmode="decimal" autocomplete="off" placeholder="Kredit" aria-label="Kredit" value="' . e((string) ($l['credit'] ?? '')) . '">'
        . '<input class="input jl-m" name="line_memo[]" maxlength="255" placeholder="Memo (opsional)" aria-label="Memo" value="' . e((string) ($l['memo'] ?? '')) . '">'
        . '<button type="button" class="btn btn-ghost btn-sm btn-icon" data-jl-del title="Hapus baris" aria-label="Hapus baris"><svg class="i i-sm" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>'
        . '</div>';
};
?>
<section class="card form-wide">
  <?php if (!empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert"><?= e($errors['_']) ?></div><?php endif; ?>
  <?php if ($errors && empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert">Periksa kembali isian yang ditandai.</div><?php endif; ?>
  <form method="post" action="<?= e($action) ?>" id="jrForm" novalidate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <?php if ($templates): ?>
      <div class="field full">
        <label for="jrTemplate">Contoh transaksi (opsional)</label>
        <select class="input" id="jrTemplate" data-no-combo>
          <option value="">— isi sendiri —</option>
          <?php foreach ($templates as $k => $m): ?><option value="<?= e($k) ?>" data-desc="<?= e($m['desc']) ?>" data-d="<?= e($m['d']) ?>" data-c="<?= e($m['c']) ?>" data-hint="<?= e($m['hint']) ?>"><?= e($m['label']) ?></option><?php endforeach; ?>
        </select>
        <span class="help" id="jrHint">Memilih contoh mengisi keterangan serta akun debit (baris 1) dan kredit (baris 2); nominal diisi sendiri.</span>
      </div>
      <?php endif; ?>
      <div class="field">
        <label for="entry_date">Tanggal <span class="req">*</span></label>
        <input class="input" type="date" id="entry_date" name="entry_date" value="<?= e($v('entry_date')) ?>" required><?= $fe('entry_date') ?>
      </div>
      <div class="field">
        <label for="voucher_code">Kode jurnal</label>
        <input class="input" id="voucher_code" type="text" value="<?= e($v('voucher_code')) ?>" readonly tabindex="-1" placeholder="Otomatis saat disimpan (JM yy/bb/nnn)">
      </div>
      <div class="field full">
        <label for="description">Keterangan <span class="req">*</span></label>
        <input class="input" id="description" name="description" maxlength="500" value="<?= e($v('description')) ?>" placeholder="mis. Amortisasi sewa kantor bulan Desember"><?= $fe('description') ?>
      </div>
      <div class="field full">
        <label>Baris jurnal <span class="req">*</span></label>
        <div class="jl-head" aria-hidden="true"><span>Akun</span><span class="r">Debit (Rp)</span><span class="r">Kredit (Rp)</span><span>Memo</span><span></span></div>
        <div id="jlRows"><?php foreach ($lines as $l): ?><?= $renderLine($l) ?><?php endforeach; ?></div>
        <template id="jlTpl"><?= $renderLine(['coa_id' => '', 'debit' => '', 'credit' => '', 'memo' => '']) ?></template>
        <div><button type="button" class="btn btn-ghost btn-sm" id="jlAdd"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah baris</button></div>
        <div class="jl-total" id="jlTotal" aria-live="polite">Total debit <b id="jlTd">0</b> · total kredit <b id="jlTc">0</b> · <span id="jlDiff"></span></div>
        <?= $fe('lines') ?>
        <span class="help">Isi debit ATAU kredit pada tiap baris. Jurnal hanya dapat disimpan bila total debit sama dengan total kredit. Akun kas, bank, dan Kas Kecil tidak tersedia karena jurnal memorial khusus non-kas. Akun & kodenya dikelola Super Admin di Laporan Keuangan → Daftar Akun.</span>
      </div>
    </div>
    <div class="mt-3" style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" type="submit">Simpan</button>
      <a class="btn btn-ghost" href="<?= e($id ? url('/journal/' . $id) : url('/journal/memorial')) ?>">Batal</a>
    </div>
  </form>
</section>
