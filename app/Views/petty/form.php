<?php
/** @var array $t @var array $lineRows @var array $errors @var ?int $id @var array $accounts @var array $categories @var array $projects @var string $balance */
$kinds = \App\Services\PettyCashService::KINDS;
$kindLabels = \App\Models\Lookup::KIND_LABEL;
$v = static fn(string $k, $d = '') => $t[$k] ?? $d;
$fe = static fn(string $k) => isset($errors[$k]) ? '<div class="err">' . e($errors[$k]) . '</div>' : '';
$action = $id ? url('/petty-cash/' . $id) : url('/petty-cash');
$kind = (string) $v('kind', 'expense');
$locked = $id && $kind === 'topup';   // isi ulang: tanggal, jumlah & bank sumber terkunci (sudah jadi transaksi bank)
// baris uraian (pengeluaran / penerimaan lain): uraian + kategori + proyek + jumlah per baris; total = Σ jumlah
$lineRows = $lineRows ?: [['description' => '', 'category_id' => '', 'project_id' => '', 'amount' => '']];
$lineTotal = '0.00';
foreach ($lineRows as $lr) {
    $pa = parse_amount($lr['amount'] ?? '', true);
    $lineTotal = $pa !== null ? bcadd($lineTotal, $pa, 2) : $lineTotal;
}
$catHtml = '';
$curKind = null;
foreach ($categories as $c) {
    if ($curKind !== $c['kind']) {
        $catHtml .= ($curKind !== null ? '</optgroup>' : '') . '<optgroup label="' . e($kindLabels[$c['kind']] ?? $c['kind']) . '">';
        $curKind = $c['kind'];
    }
    $catHtml .= '<option value="' . (int) $c['id'] . '">' . e($c['name']) . '</option>';
}
$catHtml .= $curKind !== null ? '</optgroup>' : '';
$projHtml = '';
foreach ($projects as $p) {
    $projHtml .= '<option value="' . (int) $p['id'] . '">' . e($p['name']) . '</option>';
}
$renderLine = static function (array $r) use ($catHtml, $projHtml): string {
    $cid = (int) ($r['category_id'] ?? 0);
    $pid = (int) ($r['project_id'] ?? 0);
    $cats = $cid > 0 ? str_replace('value="' . $cid . '">', 'value="' . $cid . '" selected>', $catHtml) : $catHtml;
    $projs = $pid > 0 ? str_replace('value="' . $pid . '">', 'value="' . $pid . '" selected>', $projHtml) : $projHtml;
    return '<div class="line-row">'
        . '<input class="input line-desc" name="line_desc[]" maxlength="500" value="' . e((string) ($r['description'] ?? '')) . '" placeholder="Uraian" aria-label="Uraian">'
        . '<div class="line-pick line-pick-cat"><select class="input line-cat" name="line_cat[]" aria-label="Kategori" data-combo-create-event data-combo-placeholder="Ketik untuk mencari kategori…"><option value="">— belum dikategorikan —</option>' . $cats . '</select></div>'
        . '<div class="line-pick line-pick-proj"><select class="input line-proj" name="line_proj[]" aria-label="Proyek" data-combo-create-event data-combo-placeholder="Ketik untuk mencari proyek…"><option value="">— tanpa proyek —</option>' . $projs . '</select></div>'
        . '<input class="input num line-amt" name="line_amount[]" type="text" inputmode="decimal" value="' . e((string) ($r['amount'] ?? '')) . '" placeholder="Jumlah (Rp)" aria-label="Jumlah (Rp)" autocomplete="off">'
        . '<button type="button" class="btn btn-ghost btn-sm btn-icon line-del" data-line-del title="Hapus baris" aria-label="Hapus baris"><svg class="i i-sm" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>'
        . '</div>';
};
?>
<section class="card form-wide">
  <?php if (!empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert"><?= e($errors['_']) ?></div><?php endif; ?>
  <?php if ($errors && empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert">Periksa kembali isian yang ditandai.</div><?php endif; ?>
  <div class="alert alert-info mb-2">Saldo kas kecil saat ini: <b class="num"><?= e(money($balance)) ?></b></div>
  <form method="post" action="<?= e($action) ?>" id="pettyForm" novalidate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="field full">
        <label>Jenis <span class="req">*</span></label>
        <?php if ($id): ?>
          <div><span class="pill pill-blue"><?= e($kinds[$kind] ?? $kind) ?></span> <span class="help">Jenis tidak dapat diubah setelah disimpan.</span></div>
          <input type="hidden" id="pcKind" name="kind" value="<?= e($kind) ?>">
        <?php else: ?>
          <div style="display:flex;gap:18px;flex-wrap:wrap;min-height:44px;align-items:center">
            <?php foreach ($kinds as $k => $l): ?><label class="check"><input type="radio" name="kind" value="<?= e($k) ?>" <?= $kind === $k ? 'checked' : '' ?>><?= e($l) ?></label><?php endforeach; ?>
          </div><?= $fe('kind') ?>
        <?php endif; ?>
      </div>
      <div class="field">
        <label for="entry_date">Tanggal <span class="req">*</span></label>
        <input class="input" type="date" id="entry_date" name="entry_date" value="<?= e($v('entry_date')) ?>" required<?= $locked ? ' readonly' : '' ?>><?= $fe('entry_date') ?>
      </div>
      <div class="field" data-kind-only="topup">
        <label for="amount">Jumlah (Rp) <span class="req">*</span></label>
        <input class="input num" id="amount" name="amount" inputmode="decimal" autocomplete="off" value="<?= e($v('amount')) ?>" placeholder="mis. 500.000"<?= $locked ? ' readonly' : '' ?>><?= $fe('amount') ?>
      </div>
      <div class="field" data-kind-only="expense other_in">
        <label for="pcTotal">Total (Rp)</label>
        <input class="input num" type="text" id="pcTotal" value="<?= e(money($lineTotal, false)) ?>" readonly tabindex="-1" aria-live="polite">
        <span class="help">Dihitung otomatis dari jumlah semua uraian.</span>
      </div>
      <div class="field">
        <label for="voucher_code">Kode bukti</label>
        <input class="input" id="voucher_code" type="text" value="<?= e($v('voucher_code')) ?>" readonly tabindex="-1" placeholder="Otomatis saat disimpan" data-vc-preview="<?= $id ? '0' : '1' ?>" aria-live="polite">
        <span class="help">KK = kas kecil keluar, KM = kas kecil masuk; nomor pasti ditetapkan saat disimpan.</span>
      </div>
      <div class="field full" data-kind-only="topup">
        <label for="description">Uraian <span class="req">*</span></label>
        <input class="input" id="description" name="description" maxlength="500" value="<?= e($kind === 'topup' ? $v('description') : '') ?>" placeholder="mis. Isi ulang kas kecil bulan Desember"><?= $fe('description') ?>
      </div>
      <div class="field full" data-kind-only="expense other_in">
        <label>Uraian <span class="req">*</span></label>
        <div class="lines lines-petty" id="pcLines" data-max="<?= (int) \App\Services\PettyCashService::MAX_LINES ?>">
          <div class="line-head" aria-hidden="true"><span>Uraian</span><span>Kategori</span><span>Proyek</span><span class="r">Jumlah (Rp)</span><span></span></div>
          <div id="pcLineRows">
            <?php foreach ($lineRows as $lr): ?><?= $renderLine($lr) ?><?php endforeach; ?>
          </div>
          <template id="pcLineTpl"><?= $renderLine(['description' => '', 'category_id' => '', 'project_id' => '', 'amount' => '']) ?></template>
        </div>
        <div><button type="button" class="btn btn-ghost btn-sm" id="pcLineAdd"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah uraian</button></div>
        <span class="help">Setiap uraian punya kategori, proyek, dan jumlahnya sendiri (mis. beli ATK, parkir, bensin dalam satu bukti). Jumlah boleh negatif untuk potongan: awali dengan tanda −. Total dijumlahkan otomatis.</span>
        <?= $fe('items') ?><?= $fe('description') ?><?= $fe('category_id') ?><?= $fe('project_id') ?>
      </div>
      <div class="field" data-kind-only="expense other_in">
        <label for="counterparty">Penerima / pengambil / penyetor</label>
        <?php $curParty = trim((string) $v('counterparty')); $partyNames = array_column($parties, 'name'); ?>
        <div class="field-pick"><select class="input" id="counterparty" name="counterparty" data-combo data-combo-create="/api/parties" data-combo-placeholder="Ketik untuk mencari pihak…">
          <option value="">— pilih pihak —</option>
          <?php if ($curParty !== '' && !in_array(mb_strtolower($curParty), array_map('mb_strtolower', $partyNames), true)): ?><option value="<?= e($curParty) ?>" selected><?= e($curParty) ?> (belum di master)</option><?php endif; ?>
          <?php foreach ($partyNames as $pn): ?><option value="<?= e($pn) ?>" <?= mb_strtolower($pn) === mb_strtolower($curParty) ? 'selected' : '' ?>><?= e($pn) ?></option><?php endforeach; ?>
        </select></div><?= $fe('counterparty') ?>
        <span class="help">Tidak ada di daftar? Ketik namanya lalu pilih “Tambah” — otomatis masuk <a href="<?= e(url('/master?tab=parties')) ?>">Master Data → Customer</a> dan bisa dipakai di Transaksi.</span>
      </div>
      <div class="field" data-kind-only="topup">
        <label for="source_account_id">Rekening bank sumber <span class="req">*</span></label>
        <select class="input" id="source_account_id" name="source_account_id" data-combo<?= $locked ? ' disabled' : '' ?>>
          <option value="">— pilih —</option>
          <?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>" <?= (int) $v('source_account_id', 0) === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
        </select><?= $fe('source_account_id') ?>
        <span class="help">Isi ulang otomatis menjadi Transaksi keluar di rekening ini (kategori “Isi Kas Kecil”, tidak terhitung biaya usaha).</span>
      </div>
      <div class="field full">
        <label for="note">Catatan</label>
        <input class="input" id="note" name="note" maxlength="500" value="<?= e($v('note')) ?>">
      </div>
    </div>
    <div class="mt-2">
      <input type="hidden" name="incomplete" value="0">
      <label class="check"><input type="checkbox" name="incomplete" value="1" <?= !empty($v('incomplete')) && (string) $v('incomplete') !== '0' ? 'checked' : '' ?>><b>Data belum komplit</b></label>
      <span class="help">Centang bila data catatan ini belum lengkap; bisa disaring lewat filter Status data di daftar Kas Kecil.</span>
    </div>
    <?php if ($locked): ?><p class="help mt-1">Tanggal, jumlah, dan rekening sumber isi ulang terkunci karena sudah menjadi transaksi bank. Bila salah, batalkan catatan ini lalu buat yang baru.</p><?php endif; ?>
    <div class="mt-3" style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" type="submit">Simpan</button>
      <a class="btn btn-ghost" href="<?= e($id ? url('/petty-cash/' . $id) : url('/petty-cash')) ?>">Batal</a>
    </div>
  </form>
</section>
