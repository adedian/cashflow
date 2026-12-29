<?php
/** @var array $t @var array $errors @var ?int $id @var ?string $warn @var array $accounts @var array $categories @var array $projects @var array $counterpartyAccounts @var string $idem @var array $lineRows @var array $refInfos @var array $suppliers @var array $mirrorMaps (party/number/solo => nama rekening internal; MirrorService::hintMaps) */  /* $t['pph_cut_rate'] = persentase Potongan PPh (kosong = tidak ada) */
$kinds = \App\Models\Lookup::KIND_LABEL;
$v = static fn(string $k, $d = '') => $t[$k] ?? $d;
$fe = static fn(string $k) => isset($errors[$k]) ? '<div class="err">' . e($errors[$k]) . '</div>' : '';
$action = $id ? url('/transactions/' . $id) : url('/transactions');
$auto = (!$id && $v('source_ref') && !$errors) ? ' data-auto="1"' : '';   // isian dari tombol Bayar/Terima/Realisasikan: ikut dikosongkan bila referensi diganti
// baris uraian: [{description, category_id, project_id, amount}] — dari kiriman (saat galat), rincian tersimpan (ubah), atau satu baris (baru / tombol Bayar·Terima)
$lineRows = $lineRows ?: [['description' => '', 'category_id' => '', 'project_id' => '', 'amount' => '', 'source_ref' => '', 'note' => '']];
$legacyLink = !empty($t['legacy_link']);   // bukti penerimaan Piutang historis: tidak dapat dihubungkan ke sumber lain
$lineTotal = '0.00';
foreach ($lineRows as $lr) {
    $pa = parse_amount($lr['amount'] ?? '', true);
    $lineTotal = $pa !== null ? bcadd($lineTotal, $pa, 2) : $lineTotal;
}
// Potongan PPh (opsional): persentase dari kiriman/ubah; nominalnya dihitung ulang server (TransactionService::pphCut), di sini hanya untuk tampilan awal
$cutRate = trim((string) ($t['pph_cut_rate'] ?? ''));
$cutOn = $cutRate !== '';
if ($cutOn) {
    [$cutLine] = \App\Services\TransactionService::pphCut(['pph_cut_rate' => $cutRate], $lineRows, $lineTotal);
    if ($cutLine) { $lineTotal = bcadd($lineTotal, (string) $cutLine['amount'], 2); }
}
// pilihan kategori (dikelompokkan menurut jenis) & proyek, dibuat sekali lalu dipakai tiap baris (nilai terpilih ditandai per baris)
$catHtml = '';
$curKind = null;
foreach ($categories as $c) {
    if ($curKind !== $c['kind']) {
        $catHtml .= ($curKind !== null ? '</optgroup>' : '') . '<optgroup label="' . e($kinds[$c['kind']] ?? $c['kind']) . '">';
        $curKind = $c['kind'];
    }
    $catHtml .= '<option value="' . (int) $c['id'] . '">' . e($c['name']) . '</option>';
}
$catHtml .= $curKind !== null ? '</optgroup>' : '';
$projHtml = '';
foreach ($projects as $p) {
    $projHtml .= '<option value="' . (int) $p['id'] . '">' . e($p['name']) . '</option>';
}
$renderLine = static function (array $r, bool $first, string $auto) use ($catHtml, $projHtml, $refInfos, $legacyLink, $id): string {
    $idD = $first ? ' id="description"' : '';
    $idA = $first ? ' id="amount"' : '';
    $cid = (int) ($r['category_id'] ?? 0);
    $pid = (int) ($r['project_id'] ?? 0);
    $cats = $cid > 0 ? str_replace('value="' . $cid . '">', 'value="' . $cid . '" selected>', $catHtml) : $catHtml;
    $projs = $pid > 0 ? str_replace('value="' . $pid . '">', 'value="' . $pid . '" selected>', $projHtml) : $projHtml;
    $ref = trim((string) ($r['source_ref'] ?? ''));
    $info = $ref !== '' ? ($refInfos[$ref] ?? null) : null;
    $refHtml = $legacyLink
        ? '<div class="line-pick line-pick-ref"><input type="hidden" name="line_ref[]" value=""><span class="help">—</span></div>'
        : '<div class="line-pick line-pick-ref"><div class="line-ref" data-combo-remote="/api/refs" data-dir-name="direction" data-party-id="counterparty" data-combo-create-event data-placeholder="Cari / ketik No. invoice / PO…" data-tx="' . ($id ? (int) $id : '') . '" data-selected="' . e($info ? json_encode($info, JSON_UNESCAPED_UNICODE) : 'null') . '">'
            . '<input type="hidden" class="combo-value" name="line_ref[]" value="' . e($ref) . '"></div></div>';
    return '<div class="line-row">'
        . '<input class="input line-desc" name="line_desc[]"' . $idD . ' maxlength="500" value="' . e((string) ($r['description'] ?? '')) . '" placeholder="Uraian" aria-label="Uraian"' . ($first ? $auto : '') . '>'
        . $refHtml
        . '<div class="line-pick line-pick-cat"><select class="input line-cat" name="line_cat[]" aria-label="Kategori" data-combo-create-event data-combo-placeholder="Ketik untuk mencari kategori…"><option value="">— belum dikategorikan —</option>' . $cats . '</select></div>'
        . '<div class="line-pick line-pick-proj"><select class="input line-proj" name="line_proj[]" aria-label="Proyek" data-combo-create-event data-combo-placeholder="Ketik untuk mencari proyek…"><option value="">— tanpa proyek —</option>' . $projs . '</select></div>'
        . '<input class="input num line-amt" name="line_amount[]"' . $idA . ' type="text" inputmode="decimal" value="' . e((string) ($r['amount'] ?? '')) . '" placeholder="Jumlah (Rp)" aria-label="Jumlah (Rp)" autocomplete="off"' . ($first ? $auto : '') . '>'
        . '<input class="input line-note" name="line_note[]" maxlength="500" value="' . e((string) ($r['note'] ?? '')) . '" placeholder="Catatan" aria-label="Catatan">'
        . '<button type="button" class="btn btn-ghost btn-sm btn-icon line-del" data-line-del title="Hapus baris" aria-label="Hapus baris"><svg class="i i-sm" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>'
        . '<div class="ref-hint line-hint" hidden aria-live="polite"></div>'
        . '</div>';
};
?>
<section class="card form-wide">
  <?php if (!empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert"><?= e($errors['_']) ?></div><?php endif; ?>
  <?php if (!empty($warn)): ?><div class="alert alert-warn mb-2"><?= e($warn) ?></div><?php endif; ?>
  <?php if ($errors && empty($errors['_'])): ?><div class="alert alert-danger mb-2" role="alert">Periksa kembali isian yang ditandai.</div><?php endif; ?>

  <form method="post" action="<?= e($action) ?>" id="txForm" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="idem_key" value="<?= e($idem) ?>">
    <?php if ($id): ?><input type="hidden" name="row_version" value="<?= e($v('row_version')) ?>"><?php endif; ?>
    <div class="form-grid">
      <div class="field">
        <label for="account_id">Rekening <span class="req">*</span></label>
        <select class="input" id="account_id" name="account_id" data-combo required>
          <option value="">— pilih —</option>
          <?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>" <?= (int) $v('account_id', 0) === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
        </select><?= $fe('account_id') ?>
      </div>
      <div class="field">
        <label for="tx_date">Tanggal <span class="req">*</span></label>
        <input class="input" type="date" id="tx_date" name="tx_date" value="<?= e($v('tx_date')) ?>" required><?= $fe('tx_date') ?>
      </div>
      <div class="field">
        <label>Jenis <span class="req">*</span></label>
        <div style="display:flex;gap:18px;height:44px;align-items:center">
          <label class="check"><input type="radio" name="direction" value="in" <?= $v('direction') === 'in' ? 'checked' : '' ?>>Mutasi Masuk (debit)</label>
          <label class="check"><input type="radio" name="direction" value="out" <?= $v('direction') === 'out' ? 'checked' : '' ?>>Mutasi Keluar (kredit)</label>
        </div><?= $fe('direction') ?>
      </div>
      <div class="field">
        <label for="txTotal">Total nominal (Rp)</label>
        <input class="input num" type="text" id="txTotal" value="<?= e(money($lineTotal, false)) ?>" readonly tabindex="-1" aria-live="polite">
        <span class="help">Dihitung otomatis dari jumlah semua uraian di bawah.</span><?= $fe('amount') ?>
      </div>
      <div class="field">
        <label for="voucher_code">Kode bukti</label>
        <?php $vcNow = trim((string) $v('voucher_code')); ?>
        <input class="input" id="voucher_code" type="text" value="<?= e($vcNow) ?>" readonly tabindex="-1" placeholder="Otomatis saat disimpan" data-vc-preview="<?= $vcNow === '' ? '1' : '0' ?>" aria-live="polite">
        <span class="help"><?php $vcLow = $vcNow !== '' ? \App\Services\VoucherCode::lowerFor('transactions', $vcNow, (string) $v('tx_date')) : null; ?><?= $vcNow === '' ? 'Dibuat otomatis dari rekening, jenis, dan bulan transaksi (mis. BK 26/12/005); nomor terlewat diisi lebih dulu. Nomor pasti ditetapkan saat disimpan.' : ($vcLow !== null ? 'Otomatis: saat disimpan kode ini menjadi <strong>' . e($vcLow) . '</strong> (mengisi nomor yang terlewat); transaksi berikutnya kembali memakai ' . e($vcNow) . '.' : 'Kode bukti otomatis dan tetap (tidak berubah saat transaksi diubah).') ?></span>
      </div>
      <div class="field">
        <label for="counterparty">Pihak (penerima/pembayar)</label>
        <?php $curParty = trim((string) $v('counterparty')); $partyNames = array_column($parties, 'name');
        // Pencarian Pihak ikut mencocokkan nama pemilik & bank/no. rekening miliknya (master Rekening Lawan): mengetik nama di buku tabungan menemukan Pihaknya.
        $partySub = [];
        foreach ($counterpartyAccounts as $ca) {
            $pk = mb_strtolower((string) ($ca['party_name'] ?? ''));
            if ($pk === '') { continue; }
            $holder = trim((string) ($ca['account_holder'] ?? ''));
            $partySub[$pk][] = ($holder !== '' ? 'a.n. ' . $holder . ' · ' : '') . cp_label($ca['label']);
        } ?>
        <div class="field-pick"><select class="input" id="counterparty" name="counterparty" data-combo data-combo-create="/api/parties" data-combo-placeholder="Ketik untuk mencari pihak…"<?= $auto ?>>
          <option value="">— pilih pihak —</option>
          <?php if ($curParty !== '' && !in_array(mb_strtolower($curParty), array_map('mb_strtolower', $partyNames), true)): ?><option value="<?= e($curParty) ?>" selected><?= e($curParty) ?> (belum di master)</option><?php endif; ?>
          <?php foreach ($partyNames as $pn): $sub = implode(' | ', $partySub[mb_strtolower($pn)] ?? []); ?><option value="<?= e($pn) ?>"<?= $sub !== '' ? ' data-sub="' . e($sub) . '"' : '' ?> <?= mb_strtolower($pn) === mb_strtolower($curParty) ? 'selected' : '' ?>><?= e($pn) ?></option><?php endforeach; ?>
        </select></div><?= $fe('counterparty') ?>
        <span class="help">Bisa dicari juga lewat nama pemilik atau nomor rekeningnya. Tidak ada di daftar? Ketik namanya lalu pilih “Tambah”. Daftar dikelola di <a href="<?= e(url('/master?tab=parties')) ?>">Master Data → Customer</a>.</span>
        <?php /* Tujuan = rekening internal (nomor rekening / Pihak terkait / nama rekening): mutasi lawannya otomatis tercatat di rekening itu (MirrorService); teks petunjuk diisi transactions.js */
        $mj = static fn(string $k) => e(json_encode($mirrorMaps[$k] ?? [], JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT)); ?>
        <div class="alert alert-info mt-1" id="mirrorHint" role="status" aria-live="polite" hidden data-map="<?= $mj('party') ?>" data-nums="<?= $mj('number') ?>" data-solo="<?= $mj('solo') ?>" style="margin-bottom:0"></div>
      </div>
      <div class="field full">
        <label for="description">Uraian <span class="req">*</span></label>
        <div class="lines" id="lines" data-max="<?= (int) \App\Services\TransactionService::MAX_LINES ?>">
          <div class="line-head" aria-hidden="true"><span>Uraian</span><span>No. Invoice / PO</span><span>Kategori</span><span>Proyek</span><span class="r">Jumlah (Rp)</span><span>Catatan</span><span></span></div>
          <div id="lineRows">
            <?php foreach ($lineRows as $i => $lr): ?><?= $renderLine($lr, $i === 0, $auto) ?><?php endforeach; ?>
          </div>
          <template id="lineTpl"><?= $renderLine(['description' => '', 'category_id' => '', 'project_id' => '', 'amount' => '', 'source_ref' => '', 'note' => ''], false, '') ?></template>
        </div>
        <?php /* Potongan PPh: baris uraian otomatis bernilai negatif = persentase × (Σ uraian ÷ 0,11); persentase dikirim sebagai pph_cut_rate (kosong/nonaktif = tanpa potongan), nominal dihitung ulang server */ ?>
        <div class="pph-cut-bar">
          <button type="button" class="btn btn-ghost btn-sm" id="lineAdd"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah uraian</button>
          <button type="button" class="btn btn-ghost btn-sm" id="pphCutBtn" aria-controls="pphCutBox"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah Potongan PPh</button>
          <div class="pph-cut" id="pphCutBox"<?= $cutOn ? '' : ' hidden' ?>>
            <label for="pph_cut_rate">Persentase PPh (%)</label>
            <input class="input num" id="pph_cut_rate" name="pph_cut_rate" type="text" inputmode="decimal" maxlength="7" value="<?= e($cutRate) ?>" placeholder="mis. 2" autocomplete="off"<?= $cutOn ? '' : ' disabled' ?>>
            <button type="button" class="btn btn-ghost btn-sm btn-icon" id="pphCutOff" title="Hapus potongan PPh" aria-label="Hapus potongan PPh"><svg class="i i-sm" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
          </div>
        </div><?= $fe('pph_cut_rate') ?>
        <div class="line-row line-pph" id="pphCutRow" hidden>
          <input class="input line-desc" id="pphCutDesc" readonly tabindex="-1" aria-label="Potongan PPh">
          <div class="line-pick line-pick-ref"><span class="help">otomatis</span></div>
          <div class="line-pick line-pick-cat"><input class="input" id="pphCutCat" readonly tabindex="-1" aria-label="Kategori potongan PPh"></div>
          <div class="line-pick line-pick-proj"><input class="input" id="pphCutProj" readonly tabindex="-1" aria-label="Proyek potongan PPh"></div>
          <input class="input num line-amt" id="pphCutAmt" readonly tabindex="-1" aria-label="Nominal potongan PPh">
          <input class="input line-note" readonly tabindex="-1" placeholder="—" aria-label="Catatan potongan PPh">
          <button type="button" class="btn btn-ghost btn-sm btn-icon line-del" id="pphCutDel" title="Hapus potongan PPh" aria-label="Hapus potongan PPh"><svg class="i i-sm" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
          <div class="ref-hint line-hint" id="pphCutHint" aria-live="polite"></div>
        </div>
        <?php if (!$id): /* pembayaran supplier otomatis diambil dari Hutang Usaha; tampil & aktif hanya bila transactions.js menemukan hutang milik Pihak */ ?>
        <div class="alert alert-info mt-1" id="autoDebt" role="status" aria-live="polite" hidden style="margin-bottom:0">
          <input type="hidden" name="auto_debt" value="0" disabled>
          <label class="check"><input type="checkbox" name="auto_debt" value="1" disabled <?= (string) $v('auto_debt', '1') !== '0' ? 'checked' : '' ?>><b>Potong otomatis dari Hutang Usaha</b></label>
          <div id="autoDebtPlan"></div>
        </div>
        <?php endif; ?>
        <?php if ($legacyLink): ?>
          <div class="ref-hint mt-1">Transaksi ini tercatat sebagai bukti penerimaan <a href="<?= e(url('/invoices/' . (int) $t['legacy_link'])) ?>">Piutang #<?= (int) $t['legacy_link'] ?></a> (data historis), sehingga kolom No. Invoice / PO tidak dapat diubah. Lepaskan tautannya di halaman Piutang bila perlu.</div>
        <?php endif; ?>
        <span class="help">Setiap uraian punya No. invoice / PO, kategori, proyek, jumlah, dan catatannya sendiri (mis. tagihan dan potongan PPh). Jumlah boleh bernilai negatif untuk potongan: awali dengan tanda −. Total dijumlahkan otomatis; laporan per kategori dan per proyek dihitung dari tiap uraian. “Tambah Potongan PPh” menambah satu baris potongan otomatis (negatif) senilai persentase × (jumlah uraian ÷ 0,11); jumlah uraian lainnya tidak berubah.</span>
        <span class="help">No. invoice / PO: pilihan mengikuti jenis transaksi — Mutasi Masuk → Piutang / Proyeksi penerimaan; Mutasi Keluar → Hutang / Proyeksi pengeluaran. Bila Pihak sudah dipilih, daftar hanya menampilkan tagihan milik pihak itu (kosongkan Pihak untuk melihat semua). Kosongkan bila tanpa referensi. Belum ada di daftar? Ketik nomornya lalu pilih “Tambah”. Beberapa uraian boleh memilih invoice yang sama (jumlahnya dijumlahkan).</span>
        <?= $fe('items') ?><?= $fe('description') ?><?= $fe('category_id') ?><?= $fe('project_id') ?><?= $fe('source_ref') ?>
        <?php if (!empty($errors['_dup'])): ?><label class="check"><input type="checkbox" name="confirm_dup" value="1">Ini pembayaran terpisah — tetap catat</label><?php endif; ?>
        <?php $legacyRef = trim((string) $v('ref_no')); if ($legacyRef !== '' && $id && !array_filter($lineRows, static fn($lr) => trim((string) ($lr['source_ref'] ?? '')) !== '')): ?>
          <label class="check help"><input type="checkbox" name="ref_clear" value="1">Hapus teks No. referensi lama “<?= e($legacyRef) ?>” (bukan referensi terhubung)</label>
        <?php endif; ?>
      </div>
      <div class="field">
        <label for="counterparty_detail">Bank / rekening pihak <span class="help">(hanya terlihat Super Admin)</span></label>
        <div class="field-pick"><select class="input" id="counterparty_detail" name="counterparty_detail" data-combo-create-event data-combo-placeholder="Ketik untuk mencari bank / rekening…">
          <option value="">— pilih rekening lawan —</option>
          <?php $curCp = trim((string) $v('counterparty_detail')); $cpLabels = array_column($counterpartyAccounts, 'label'); ?>
          <?php if ($curCp !== '' && !in_array($curCp, $cpLabels, true)): ?><option value="<?= e($curCp) ?>" selected><?= e(cp_label($curCp)) ?> (belum di master)</option><?php endif; ?>
          <?php /* data-party = Pihak pemilik, data-holder = nama di buku tabungan; transactions.js menautkan Pihak ↔ Bank/rekening lewat atribut ini */ ?>
          <?php foreach ($counterpartyAccounts as $ca):
            $holder = trim((string) ($ca['account_holder'] ?? ''));
            $caSub = implode(' · ', array_filter([trim((string) ($ca['party_name'] ?? '')), $holder !== '' ? 'a.n. ' . $holder : ''], static fn($x) => $x !== '')); ?><option value="<?= e($ca['label']) ?>" data-party="<?= e((string) ($ca['party_name'] ?? '')) ?>" data-holder="<?= e($holder) ?>"<?= $caSub !== '' ? ' data-sub="' . e($caSub) . '"' : '' ?> <?= $ca['label'] === $curCp ? 'selected' : '' ?>><?= e(cp_label($ca['label'])) ?></option><?php endforeach; ?>
        </select></div><?= $fe('counterparty_detail') ?>
        <span class="help" id="cpCount" role="status" hidden></span>
        <span class="help">Setelah Pihak dipilih, daftar hanya memuat rekening Pihak itu (satu rekening langsung terisi; kosongkan Pihak untuk melihat semua). Bagian ini yang tercetak di bukti BK/BM. Rekening baru: ketik bank dan nomornya lalu pilih “Tambah”. Daftar dikelola di <a href="<?= e(url('/master?tab=counterparties')) ?>">Master Data → Rekening Lawan</a>.</span>
      </div>
    </div>
    <div class="field mt-3">
      <input type="hidden" name="incomplete" value="0">
      <label class="check"><input type="checkbox" name="incomplete" value="1" <?= !empty($v('incomplete')) && (string) $v('incomplete') !== '0' ? 'checked' : '' ?>><b>Data belum komplit</b></label>
      <span class="help">Centang bila data transaksi ini masih perlu dilengkapi (mis. invoice, kategori, atau rekening belum ada). Transaksi akan ditandai “Belum komplit” dan bisa difilter di daftar Transaksi. Bila datanya sudah lengkap, tidak perlu dicentang.</span>
    </div>
    <div class="mt-3" style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" type="submit">Simpan</button>
      <a class="btn btn-ghost" href="<?= e($id ? url('/transactions/' . $id) : url('/transactions')) ?>">Batal</a>
    </div>
  </form>
</section>

<?php /* dialog tambah cepat No. Invoice/PO (Hutang bila Mutasi Keluar, Piutang bila Mutasi Masuk) — dibuka dari pilihan “Tambah” di kolom No. Invoice / PO */ ?>
<div class="modal-back" id="quickRef" aria-hidden="true">
  <div class="modal sm" role="dialog" aria-modal="true" aria-labelledby="qrTitle">
    <div class="modal-head"><h3 id="qrTitle">Tambah invoice / PO baru</h3><button type="button" class="icon-btn" style="background:#eef1f8;color:#3b4566" data-close-modal aria-label="Tutup"><svg class="i"><use href="#i-x"/></svg></button></div>
    <div class="modal-body">
      <div class="form-grid" style="grid-template-columns:1fr">
        <div class="alert alert-info" id="qrKind" style="margin:0"></div>
        <div class="field">
          <label for="qrNo">No. invoice / PO <span class="req">*</span></label>
          <input class="input" id="qrNo" maxlength="80" autocomplete="off">
        </div>
        <div class="field">
          <label for="qrParty"><span id="qrPartyLbl">Supplier</span> <span class="req">*</span></label>
          <select class="input" id="qrParty" data-combo-create-event data-combo-placeholder="Ketik untuk mencari…"
            data-suppliers="<?= e(json_encode(array_column($suppliers, 'name'), JSON_UNESCAPED_UNICODE)) ?>" data-parties="<?= e(json_encode(array_values($partyNames), JSON_UNESCAPED_UNICODE)) ?>">
            <option value="">— pilih —</option>
          </select>
          <span class="help">Otomatis mengikuti kolom Pihak di formulir. Tidak ada di daftar? Ketik namanya lalu pilih “Tambah”.</span>
        </div>
        <div class="field">
          <label for="qrAmt">Nominal tagihan (Rp) <span class="req">*</span></label>
          <input class="input num" id="qrAmt" inputmode="decimal" autocomplete="off" placeholder="Total tagihan">
        </div>
        <div class="field">
          <label for="qrDue">Tgl. jatuh tempo <span class="req" id="qrDueReq" hidden>*</span></label>
          <input class="input" type="date" id="qrDue">
        </div>
        <div class="field">
          <label for="qrDesc">Keterangan</label>
          <input class="input" id="qrDesc" maxlength="255" autocomplete="off">
        </div>
        <div class="err" id="qrErr" hidden role="alert"></div>
        <span class="help">Tersimpan sebagai <b id="qrKindName">Hutang</b> baru dan langsung dipilih di baris uraian. Nomor + pihak yang sama tidak dibuat ganda — yang sudah ada langsung dipilih. Lengkapi datanya kemudian di menu <span id="qrMenu">Hutang</span>.</span>
      </div>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-ghost" data-close-modal>Batal</button>
      <button type="button" class="btn" id="qrSave">Simpan &amp; pilih</button>
    </div>
  </div>
</div>

<?php /* dialog tambah Bank/rekening pihak (master: Rekening Lawan) — dibuka dari pilihan “Tambah” di dropdown Bank/rekening */ ?>
<div class="modal-back" id="quickBank" aria-hidden="true">
  <div class="modal sm" role="dialog" aria-modal="true" aria-labelledby="qbTitle">
    <div class="modal-head"><h3 id="qbTitle">Tambah bank / rekening pihak</h3><button type="button" class="icon-btn" style="background:#eef1f8;color:#3b4566" data-close-modal aria-label="Tutup"><svg class="i"><use href="#i-x"/></svg></button></div>
    <div class="modal-body">
      <div class="form-grid" style="grid-template-columns:1fr">
        <div class="field">
          <label for="qbBank">Bank <span class="req">*</span></label>
          <input class="input" id="qbBank" maxlength="80" autocomplete="off" placeholder="mis. BCA">
        </div>
        <div class="field">
          <label for="qbNo">Nomor rekening <span class="req">*</span></label>
          <input class="input num" id="qbNo" maxlength="40" inputmode="numeric" autocomplete="off" placeholder="6–30 digit angka">
        </div>
        <div class="field">
          <label for="qbParty">Pemilik rekening (pihak)</label>
          <select class="input" id="qbParty" data-combo data-combo-create="/api/parties" data-combo-placeholder="Ketik untuk mencari pihak…">
            <option value="">— tanpa pihak —</option>
            <?php foreach ($partyNames as $pn): ?><option value="<?= e($pn) ?>"><?= e($pn) ?></option><?php endforeach; ?>
          </select>
          <span class="help">Otomatis mengikuti kolom Pihak di formulir. Bila dipilih, rekening dihubungkan dengan pihak tersebut.</span>
        </div>
        <div class="err" id="qbErr" hidden role="alert"></div>
        <span class="help">Tersimpan ke Master Data → Rekening Lawan dan langsung dipilih. Rekening dengan bank &amp; nomor yang sama tidak dibuat ganda — yang sudah ada langsung dipilih.</span>
      </div>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn btn-ghost" data-close-modal>Batal</button>
      <button type="button" class="btn" id="qbSave">Simpan &amp; pilih</button>
    </div>
  </div>
</div>
