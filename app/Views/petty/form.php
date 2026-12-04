<?php
/** @var array $t @var array $errors @var ?int $id @var array $accounts @var array $categories @var array $projects @var string $balance */
$kinds = \App\Services\PettyCashService::KINDS;
$kindLabels = \App\Models\Lookup::KIND_LABEL;
$v = static fn(string $k, $d = '') => $t[$k] ?? $d;
$fe = static fn(string $k) => isset($errors[$k]) ? '<div class="err">' . e($errors[$k]) . '</div>' : '';
$action = $id ? url('/petty-cash/' . $id) : url('/petty-cash');
$kind = (string) $v('kind', 'expense');
$locked = $id && $kind === 'topup';   // isi ulang: tanggal, jumlah & bank sumber terkunci (sudah jadi transaksi bank)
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
      <div class="field">
        <label for="amount">Jumlah (Rp) <span class="req">*</span></label>
        <input class="input num" id="amount" name="amount" inputmode="decimal" autocomplete="off" value="<?= e($v('amount')) ?>" placeholder="mis. 150.000"<?= $locked ? ' readonly' : '' ?>><?= $fe('amount') ?>
      </div>
      <div class="field">
        <label for="voucher_code">Kode bukti</label>
        <input class="input" id="voucher_code" type="text" value="<?= e($v('voucher_code')) ?>" readonly tabindex="-1" placeholder="Otomatis saat disimpan" data-vc-preview="<?= $id ? '0' : '1' ?>" aria-live="polite">
        <span class="help">KK = kas kecil keluar, KM = kas kecil masuk; nomor pasti ditetapkan saat disimpan.</span>
      </div>
      <div class="field full">
        <label for="description">Uraian <span class="req">*</span></label>
        <input class="input" id="description" name="description" maxlength="500" value="<?= e($v('description')) ?>" placeholder="mis. Beli ATK, parkir, bensin"><?= $fe('description') ?>
      </div>
      <div class="field" data-kind-only="expense other_in">
        <label for="counterparty">Penerima / pengambil / penyetor</label>
        <input class="input" id="counterparty" name="counterparty" maxlength="255" value="<?= e($v('counterparty')) ?>" placeholder="nama orang / toko"><?= $fe('counterparty') ?>
      </div>
      <div class="field" data-kind-only="topup">
        <label for="source_account_id">Rekening bank sumber <span class="req">*</span></label>
        <select class="input" id="source_account_id" name="source_account_id" data-combo<?= $locked ? ' disabled' : '' ?>>
          <option value="">— pilih —</option>
          <?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>" <?= (int) $v('source_account_id', 0) === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
        </select><?= $fe('source_account_id') ?>
        <span class="help">Isi ulang otomatis menjadi Transaksi keluar di rekening ini (kategori “Isi Kas Kecil”, tidak terhitung biaya usaha).</span>
      </div>
      <div class="field" data-kind-only="expense other_in">
        <label for="category_id">Kategori</label>
        <select class="input" id="category_id" name="category_id" data-combo data-combo-placeholder="Ketik untuk mencari kategori…">
          <option value="">— belum dikategorikan —</option>
          <?php $cur = null; foreach ($categories as $c): if ($cur !== $c['kind']) { echo $cur !== null ? '</optgroup>' : ''; echo '<optgroup label="' . e($kindLabels[$c['kind']] ?? $c['kind']) . '">'; $cur = $c['kind']; } ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $v('category_id', 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
          <?php endforeach; if ($cur !== null) echo '</optgroup>'; ?>
        </select><?= $fe('category_id') ?>
      </div>
      <div class="field" data-kind-only="expense other_in">
        <label for="project_id">Proyek</label>
        <select class="input" id="project_id" name="project_id" data-combo data-combo-placeholder="Ketik untuk mencari proyek…">
          <option value="">— tanpa proyek —</option>
          <?php foreach ($projects as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (int) $v('project_id', 0) === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
        </select><?= $fe('project_id') ?>
      </div>
      <div class="field full">
        <label for="note">Catatan</label>
        <input class="input" id="note" name="note" maxlength="500" value="<?= e($v('note')) ?>">
      </div>
    </div>
    <?php if ($locked): ?><p class="help mt-1">Tanggal, jumlah, dan rekening sumber isi ulang terkunci karena sudah menjadi transaksi bank. Bila salah, batalkan catatan ini lalu buat yang baru.</p><?php endif; ?>
    <div class="mt-3" style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" type="submit">Simpan</button>
      <a class="btn btn-ghost" href="<?= e($id ? url('/petty-cash/' . $id) : url('/petty-cash')) ?>">Batal</a>
    </div>
  </form>
</section>
