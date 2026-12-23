<?php /** @var array $rows @var array $tot @var string $q @var string $status @var string $kind @var bool $isAdmin @var int $page @var bool $unissued @var string $issue */ ?>
<section class="card">
  <form class="filters" method="get" action="<?= e(url('/invoices')) ?>" id="invFilter">
    <input type="hidden" name="kind" value="<?= e($kind) ?>">
    <?php if ($unissued): ?><input type="hidden" name="issue" value="<?= e($issue) ?>"><?php endif; ?>
    <div class="field grow"><label for="q">Cari</label><input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="<?= $kind === 'lampu' ? 'Customer, no. surat jalan, kode bukti, info…' : 'Customer, proyek, no. invoice…' ?>" maxlength="100"></div>
    <?php if ($unissued): ?>
    <div class="field"><label for="status">Status</label>
      <select class="input" id="status" name="status">
        <option value="">Masih ada sisa</option>
        <option value="done" <?= $status === 'done' ? 'selected' : '' ?>>Diterbitkan penuh (histori)</option>
        <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>Semua</option>
      </select></div>
    <?php else: ?>
    <div class="field"><label for="status">Status</label>
      <select class="input" id="status" name="status">
        <option value="">Semua</option>
        <option value="open" <?= $status === 'open' ? 'selected' : '' ?>>Masih ada sisa</option>
        <option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>Lunas</option>
        <option value="late" <?= $status === 'late' ? 'selected' : '' ?>>Lewat jatuh tempo</option>
        <?php if ($kind === 'lampu'): ?><option value="unknown" <?= $status === 'unknown' ? 'selected' : '' ?>>Perlu konfirmasi</option><?php endif; ?>
      </select></div>
    <?php endif; ?>
    <?php if (!$unissued && $kind === 'proyek' && is_admin()): /* Tutup bulan: cookie di browser Super Admin (tutup.js), seperti Piutang Usaha Cashflow MRB */ ?>
    <div class="field" style="flex:0 0 auto;justify-content:flex-end">
      <label class="check tutup-check" id="tutupBox" data-cookie="<?= e(\App\Services\Filters::TUTUP_PIUTANG_COOKIE) ?>" title="Pilih dulu bulan di filter Bulan, lalu centang Tutup bulan: daftar dan kartu ringkasan terkunci pada bulan itu di browser ini sampai centang dihilangkan. Akun lain tidak terpengaruh."><input type="checkbox" id="tutupBulan" <?= !empty($tutup) ? 'checked' : '' ?>><b>Tutup bulan</b></label>
    </div>
    <?php endif; ?>
    <div class="field" style="flex:0 0 auto;flex-direction:row;gap:8px">
      <button class="btn" type="submit" data-no-lock>Terapkan</button>
      <a class="btn btn-ghost" href="<?= e(url('/invoices?kind=' . $kind . ($unissued ? '&issue=' . $issue : ''))) ?>">Reset</a>
    </div>
  </form>
</section>
<?php if (!empty($tutup)): ?>
<div class="alert alert-info mb-2" role="status"><b>Tutup bulan aktif:</b> hanya piutang bulan invoice <b><?= e(count($tutup) > 6 ? count($tutup) . ' bulan (' . month_label($tutup[0]) . ' – ' . month_label($tutup[count($tutup) - 1]) . ')' : implode(', ', array_map('month_label', $tutup))) ?></b> yang ditampilkan. Hilangkan centang <b>Tutup bulan</b> untuk melihat semua bulan lagi.</div>
<?php endif; ?>
<section id="invResults" data-query="<?= e(qs_merge(['kind' => $kind, 'issue' => $issue !== '' ? $issue : null, 'q' => $q, 'status' => $status, 'page' => $page > 1 ? $page : null])) ?>">
  <?= \App\Core\View::partial($unissued ? 'invoices/_unissued' : 'invoices/_list', get_defined_vars()) ?>
</section>
<?php if (!$unissued && $kind === 'proyek' && $isAdmin): ?>
<div class="modal-back" id="docModal" aria-hidden="true" data-action-base="<?= e(url('/invoices')) ?>">
  <div class="modal sm" role="dialog" aria-modal="true" aria-labelledby="docTitle">
    <form method="post" action="" id="docForm">
      <?= csrf_field() ?>
      <input type="hidden" name="q" value=""><input type="hidden" name="status" value=""><input type="hidden" name="page" value="">
      <div class="modal-head"><h3 id="docTitle">Ubah proforma &amp; faktur pajak</h3><button type="button" class="icon-btn" style="background:#eef1f8;color:#3b4566" data-close-modal aria-label="Tutup"><svg class="i"><use href="#i-x"/></svg></button></div>
      <div class="modal-body">
        <div class="field"><label for="docPno">No. Proforma Invoice</label><input class="input" type="text" id="docPno" name="proforma_no" maxlength="80" autocomplete="off"></div>
        <div class="field mt-2"><label for="docPdate">Tanggal Proforma Invoice</label><input class="input" type="date" id="docPdate" name="proforma_date"></div>
        <div class="field mt-2"><label for="docTno">Faktur Pajak (nama / nomor)</label><input class="input" type="text" id="docTno" name="tax_no" maxlength="100" autocomplete="off"></div>
        <div class="field mt-2"><label for="docTdate">Tanggal Faktur Pajak</label><input class="input" type="date" id="docTdate" name="tax_date"></div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-orange">Simpan</button>
        <button type="button" class="btn btn-ghost" data-close-modal>Batal</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
