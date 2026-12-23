<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use RuntimeException;

/**
 * Mutasi lawan otomatis antar rekening internal (meniru Cashflow MRB).
 *
 * Contoh: mutasi KELUAR dari "BCA Giro" dengan Pihak "Pinjaman Bank" -> otomatis muncul mutasi MASUK di rekening "BCA Loan"
 * tanpa input manual. Rekening internal tujuan dikenali berurutan (accountFor):
 *   1. nomor pada Bank / rekening pihak = Nomor rekening di Master Data → Rekening (apa pun nama Pihaknya);
 *   2. Pihak dihubungkan lewat accounts.party_id (Pihak terkait);
 *   3. nama Pihak persis nama rekening itu;
 *   4. Bank / rekening dikosongkan, tetapi semua rekening milik Pihak itu (Rekening Lawan) adalah satu rekening internal yang sama.
 * Bila sisi lawan sudah diketik manual, mutasi lawan tidak dibuat agar tidak tercatat ganda.
 *
 * PRINSIP DATA:
 *  - Transaksi yang diinput pengguna = ASAL (data lengkap: uraian, kategori, PPh, lampiran). Mutasi lawan = baris terpisah di rekening tujuan
 *    dengan transactions.mirror_of = id asal; arah kebalikan (keluar <-> masuk), tanggal & nominal sama, kategori jenis 'transfer'
 *    (dikeluarkan dari arus kas usaha; lihat LedgerService::NON_OPERATING), Kode bukti otomatis menurut awalan rekening tujuan.
 *  - Mutasi lawan tidak diubah / dibatalkan sendiri: selalu mengikuti asalnya (ubah, batalkan, pulihkan). Semua di dalam transaksi DB yang
 *    sama dengan penyimpanan asal (atomik). Saldo tidak disimpan: dihitung dari transaksi aktif, sehingga void mengembalikan saldo kedua rekening.
 *  - Pihak diganti ke pihak biasa (bukan rekening internal) -> mutasi lawan lama dibatalkan (void, riwayat tetap).
 *  - Pemanggil WAJIB memegang kunci penomoran (VoucherCode::lock('transactions')) karena kode bukti mutasi lawan ditetapkan di sini.
 */
final class MirrorService
{
    public const CATEGORY = 'Transfer Antar Rekening';

    /** ID kategori jenis 'transfer' untuk mutasi lawan; dibuat bila belum ada. */
    public static function categoryId(): int
    {
        $id = Db::val('SELECT id FROM categories WHERE name = ? AND kind = ? LIMIT 1', [self::CATEGORY, 'transfer']);
        return $id ? (int) $id : Db::insert('categories', ['name' => self::CATEGORY, 'kind' => 'transfer']);
    }

    /**
     * Rekening internal aktif yang dituju suatu transaksi (lihat urutan di atas); null bila tujuannya bukan rekening internal.
     * $detail = isi "Bank / rekening pihak". Nama tidak peka huruf besar/kecil.
     */
    public static function accountFor(?string $party, ?string $detail): ?array
    {
        if ($a = self::accountByNumber(self::numberIn($detail))) {
            return $a;
        }
        $party = trim((string) $party);
        if ($party === '') {
            return null;
        }
        $a = self::linkedAccount($party)
            ?? (Db::one('SELECT * FROM accounts WHERE is_active = 1 AND name = ? ORDER BY id LIMIT 1', [$party]) ?: null);
        return $a ?? (trim((string) $detail) === '' ? self::soloAccount($party) : null);
    }

    /** Nomor rekening yang bermakna (min. 8 digit, bukan angka berulang seperti 0000000000); selain itu ''. */
    private static function realNumber(string $s): string
    {
        $d = (string) preg_replace('/\D+/', '', $s);
        return strlen($d) >= 8 && !preg_match('/^(\d)\1*$/', $d) ? $d : '';
    }

    /** Nomor rekening di dalam label rekening lawan ("BCA ac. 1234567890" -> 1234567890): deret angka terakhir. */
    public static function numberIn(?string $label): string
    {
        return preg_match_all('/\d(?:[\d .\-]*\d)?/', (string) $label, $m) ? self::realNumber((string) end($m[0])) : '';
    }

    /** Peta nomor rekening internal aktif => baris rekening (bila nomor kembar, rekening pertama). */
    private static function numbered(): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM accounts WHERE is_active = 1 AND account_no IS NOT NULL ORDER BY id') as $a) {
            if (($n = self::realNumber((string) $a['account_no'])) !== '') {
                $out[$n] ??= $a;
            }
        }
        return $out;
    }

    private static function accountByNumber(string $no): ?array
    {
        return $no === '' ? null : (self::numbered()[$no] ?? null);
    }

    /** Pihak yang seluruh rekening aktifnya (Rekening Lawan) menunjuk satu rekening internal yang sama. */
    private static function soloAccount(string $party): ?array
    {
        $found = null;
        foreach (Db::all('SELECT c.label FROM counterparty_accounts c JOIN parties p ON p.id = c.party_id WHERE c.is_active = 1 AND p.name = ?', [$party]) as $r) {
            $a = self::accountByNumber(self::numberIn((string) $r['label']));
            if (!$a || ($found && (int) $found['id'] !== (int) $a['id'])) {
                return null;
            }
            $found = $a;
        }
        return $found;
    }

    private static function linkedAccount(string $party): ?array
    {
        return Db::one('SELECT a.* FROM accounts a JOIN parties p ON p.id = a.party_id WHERE a.is_active = 1 AND p.name = ? ORDER BY a.id LIMIT 1', [$party]) ?: null;
    }

    /**
     * Data petunjuk di formulir transaksi (nama rekening internal): 'party' = nama pihak huruf kecil (tautan / nama sama),
     * 'number' = nomor rekening, 'solo' = pihak yang seluruh rekeningnya rekening internal (dipakai bila Bank / rekening kosong).
     * @return array{party:array<string,string>,number:array<string,string>,solo:array<string,string>}
     */
    public static function hintMaps(): array
    {
        $party = [];
        foreach (Db::all('SELECT p.name AS party, a.name AS account FROM accounts a JOIN parties p ON p.id = a.party_id WHERE a.is_active = 1 ORDER BY a.id') as $r) {
            $party[mb_strtolower((string) $r['party'])] ??= (string) $r['account'];
        }
        foreach (Db::all('SELECT name FROM accounts WHERE is_active = 1 ORDER BY id') as $a) {
            $party[mb_strtolower((string) $a['name'])] ??= (string) $a['name'];
        }
        $number = array_map(static fn($a) => (string) $a['name'], self::numbered());
        $solo = [];
        foreach (Db::all('SELECT DISTINCT p.name FROM counterparty_accounts c JOIN parties p ON p.id = c.party_id WHERE c.is_active = 1') as $r) {
            if ($a = self::soloAccount((string) $r['name'])) {
                $solo[mb_strtolower((string) $r['name'])] = (string) $a['name'];
            }
        }
        return ['party' => $party, 'number' => $number, 'solo' => $solo];
    }

    /**
     * Apakah sisi lawan transaksi $s sudah diketik manual di rekening tujuan? Catatan manual itu bertanggal sama dan berarah berlawanan:
     * nominalnya sama (dari rekening asal, atau berkategori sama), atau berselisih sedikit (maks. 1%: pokok + bunga dicatat satu baris di
     * salah satu sisi) dan jelas dari rekening asal. Dihitung berpasangan: dua pemindahan bernominal sama pada hari yang sama dengan hanya satu catatan
     * lawan manual tetap dibuatkan satu mutasi lawan.
     */
    private static function typedByHand(array $s, int $targetId): bool
    {
        $inn = bccomp((string) $s['debit'], '0', 2) !== 0;
        $amt = $inn ? (string) $s['debit'] : (string) $s['credit'];
        $src = Db::one('SELECT name, account_no FROM accounts WHERE id = ?', [(int) $s['account_id']]);
        $srcName = mb_strtolower(trim((string) $src['name']));
        $srcNo = self::realNumber((string) $src['account_no']);
        $col = $inn ? 'credit' : 'debit';
        $rows = Db::all(
            "SELECT counterparty, counterparty_detail, category_id, $col AS amt FROM transactions
              WHERE account_id = ? AND voided_at IS NULL AND mirror_of IS NULL AND tx_date = ? AND $col >= ? AND $col <= ?",
            [$targetId, $s['tx_date'], bcsub($amt, bcdiv($amt, '100', 2), 2), bcadd($amt, bcdiv($amt, '100', 2), 2)]
        );
        $pairs = 0;
        foreach ($rows as $r) {
            $fromSrc = mb_strtolower(trim((string) $r['counterparty'])) === $srcName || ($srcNo !== '' && self::numberIn($r['counterparty_detail']) === $srcNo);
            $sameCat = bccomp((string) $r['amt'], $amt, 2) === 0 && $s['category_id'] !== null && (int) $r['category_id'] === (int) $s['category_id'];
            if ($fromSrc || $sameCat) {
                $pairs++;
            }
        }
        if ($pairs === 0) {
            return false;
        }
        // transaksi sejenis di rekening asal (s.d. yang ini) yang belum punya mutasi lawan otomatis ikut memakai catatan manual itu
        $claims = 0;
        foreach (Db::all(
            'SELECT t.counterparty, t.counterparty_detail FROM transactions t WHERE t.account_id = ? AND t.voided_at IS NULL AND t.mirror_of IS NULL AND t.tx_date = ? AND t.' . ($inn ? 'debit' : 'credit') . ' = ?
              AND t.id <= ? AND NOT EXISTS (SELECT 1 FROM transactions m WHERE m.mirror_of = t.id)',
            [(int) $s['account_id'], $s['tx_date'], $amt, (int) $s['id']]
        ) as $r) {
            $a = self::accountFor($r['counterparty'], $r['counterparty_detail']);
            if ($a && (int) $a['id'] === $targetId) {
                $claims++;
            }
        }
        return $pairs >= $claims;
    }

    /** Mutasi lawan (aktif/dibatalkan) milik suatu transaksi asal, bila ada. */
    public static function mirrorOf(int $srcId): ?array
    {
        return Db::one('SELECT t.id, t.account_id, t.voucher_code, t.voided_at, a.name AS account_name FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE t.mirror_of = ? ORDER BY t.id DESC LIMIT 1', [$srcId]) ?: null;
    }

    /** Transaksi asal dari suatu mutasi lawan (untuk halaman detail & pesan galat). */
    public static function sourceOf(int $mirrorOf): ?array
    {
        return Db::one('SELECT t.id, t.account_id, t.voucher_code, a.name AS account_name FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE t.id = ?', [$mirrorOf]) ?: null;
    }

    /** Pesan galat standar untuk mutasi lawan (dipakai TransactionService / TransactionController). */
    public static function ownedMessage(int $mirrorOf): string
    {
        $s = self::sourceOf($mirrorOf);
        return 'Mutasi ini tercatat otomatis dari transaksi asal' . ($s ? ' ' . ($s['voucher_code'] ?: '#' . $s['id']) . ' (' . $s['account_name'] . ')' : '')
            . ' dan tidak dapat diubah / dibatalkan sendiri. Ubah atau batalkan transaksi asalnya; mutasi ini ikut berubah.';
    }

    /** Kode bukti baru untuk rekening tujuan menurut awalan masuk/keluar rekening itu (BM/BK atau awalan khusus rekening). */
    private static function newCode(array $target, string $date, string $dir): string
    {
        return VoucherCode::next('transactions', VoucherCode::prefixFor($target, $dir), $date, (int) $target['id']);
    }

    /**
     * Samakan mutasi lawan dengan transaksi asal $srcId: dibuat bila tujuannya rekening internal, diperbarui bila sudah ada,
     * dibatalkan bila tujuannya bukan lagi rekening internal. Panggil di DALAM transaksi DB, setelah transaksi asal tersimpan.
     */
    public static function sync(int $srcId, int $userId): void
    {
        $s = Db::one('SELECT * FROM transactions WHERE id = ?', [$srcId]);
        if (!$s || !empty($s['mirror_of'])) {
            return;
        }
        $target = $s['voided_at'] === null ? self::accountFor($s['counterparty'] ?? null, $s['counterparty_detail'] ?? null) : null;
        if ($target && (int) $target['id'] === (int) $s['account_id']) {
            $target = null;   // Pihak = rekening asal itu sendiri: tidak ada lawan
        }
        $m = Db::one('SELECT * FROM transactions WHERE mirror_of = ? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$srcId]);
        if (!$target) {
            if ($m && $m['voided_at'] === null) {
                self::voidRow($m, $userId, $s['voided_at'] === null ? 'Tujuan transaksi asal bukan lagi rekening internal' : 'Transaksi asal dibatalkan');
            }
            return;
        }
        Db::one('SELECT id FROM accounts WHERE id = ? FOR UPDATE', [(int) $target['id']]);
        if (!$m && self::typedByHand($s, (int) $target['id'])) {
            return;
        }

        $inn = bccomp((string) $s['debit'], '0', 2) !== 0;               // arah transaksi asal
        $amt = bcadd($inn ? (string) $s['debit'] : (string) $s['credit'], '0', 2);
        $mDir = $inn ? 'out' : 'in';
        $srcName = (string) Db::val('SELECT name FROM accounts WHERE id = ?', [(int) $s['account_id']]);
        $srcParty = Db::val('SELECT p.name FROM accounts a JOIN parties p ON p.id = a.party_id WHERE a.id = ?', [(int) $s['account_id']]);
        $ref = (string) ($s['voucher_code'] ?: '#' . $s['id']);
        $desc = mb_substr(($inn ? 'Dana keluar ke ' : 'Dana masuk dari ') . $srcName . ' (' . $ref . ')'
            . (trim((string) ($s['description'] ?? '')) !== '' ? ' — ' . trim((string) $s['description']) : ''), 0, 500);
        $cat = self::categoryId();
        $row = [
            'account_id' => (int) $target['id'], 'tx_date' => $s['tx_date'], 'category_id' => $cat, 'project_id' => null,
            'counterparty' => $srcParty !== null && $srcParty !== false ? (string) $srcParty : null, 'description' => $desc, 'note' => null,
            'debit' => $mDir === 'in' ? $amt : '0.00', 'credit' => $mDir === 'out' ? $amt : '0.00', 'incomplete' => 0, 'mirror_of' => $srcId,
        ];

        if ($m) {
            // kode bukti dipertahankan selama rekening & arah tidak berubah (seperti transaksi biasa: kode tetap); selain itu nomor baru menurut rekening tujuan
            $sameKind = (int) $m['account_id'] === (int) $target['id'] && (bccomp((string) $m['debit'], '0', 2) !== 0) === ($mDir === 'in');
            $row['voucher_code'] = $sameKind && (string) $m['voucher_code'] !== '' ? $m['voucher_code'] : self::newCode($target, (string) $s['tx_date'], $mDir);
            if ((int) $m['account_id'] !== (int) $target['id']) {
                $row['seq'] = (int) Db::val('SELECT COALESCE(MAX(seq), 0) + 1 FROM transactions WHERE account_id = ?', [(int) $target['id']]);
            }
            $row += ['voided_at' => null, 'voided_by' => null, 'void_reason' => null, 'updated_by' => $userId, 'row_version' => (int) $m['row_version'] + 1];
            Db::update('transactions', (int) $m['id'], $row);
            $mid = (int) $m['id'];
            $act = $m['voided_at'] === null ? 'Perbarui' : 'Aktifkan kembali';
        } else {
            $row += ['voucher_code' => self::newCode($target, (string) $s['tx_date'], $mDir),
                'seq' => (int) Db::val('SELECT COALESCE(MAX(seq), 0) + 1 FROM transactions WHERE account_id = ?', [(int) $target['id']]), 'created_by' => $userId];
            $mid = Db::insert('transactions', $row);
            $act = 'Buat';
        }
        Db::q('DELETE FROM transaction_items WHERE transaction_id = ?', [$mid]);
        Db::insert('transaction_items', ['transaction_id' => $mid, 'line_no' => 1, 'description' => $desc, 'category_id' => $cat, 'amount' => $amt]);
        Audit::log('tx_mirror', 'transaction', (string) $mid, "$act mutasi lawan otomatis di {$target['name']} dari transaksi $ref: " . ($mDir === 'in' ? 'masuk ' : 'keluar ') . $amt, null,
            ['mirror_of' => $srcId, 'account' => $target['code'], 'tx_date' => $s['tx_date'], 'debit' => $row['debit'], 'credit' => $row['credit'], 'voucher_code' => $row['voucher_code']]);
    }

    /** Transaksi asal dibatalkan: mutasi lawannya ikut dibatalkan. Di dalam transaksi DB. */
    public static function onVoid(int $srcId, int $userId, string $reason): void
    {
        foreach (Db::all('SELECT * FROM transactions WHERE mirror_of = ? AND voided_at IS NULL FOR UPDATE', [$srcId]) as $m) {
            self::voidRow($m, $userId, 'Transaksi asal dibatalkan: ' . $reason);
        }
    }

    /** Transaksi asal dipulihkan: mutasi lawan disamakan lagi (dibuat / diaktifkan kembali bila Pihak masih rekening internal). Di dalam transaksi DB. */
    public static function onRestore(int $srcId, int $userId): void
    {
        self::sync($srcId, $userId);
    }

    private static function voidRow(array $m, int $userId, string $reason): void
    {
        Db::q('UPDATE transactions SET voided_at = NOW(), voided_by = ?, void_reason = ?, updated_by = ?, row_version = row_version + 1 WHERE id = ? AND voided_at IS NULL',
            [$userId, mb_substr($reason, 0, 255), $userId, (int) $m['id']]);
        Audit::log('tx_mirror_void', 'transaction', (string) $m['id'], 'Batalkan mutasi lawan otomatis ' . ($m['voucher_code'] ?: '#' . $m['id']) . ' — ' . $reason,
            ['voided' => false], ['voided' => true, 'reason' => $reason]);
    }

    /** Validasi tambahan untuk formulir: tujuan = rekening internal. @return array<string,string> galat per field */
    public static function validate(array $d): array
    {
        $err = [];
        $target = self::accountFor($d['counterparty'] ?? null, $d['counterparty_detail'] ?? null);
        if (!$target) {
            return $err;
        }
        if ((int) $target['id'] === (int) ($d['account_id'] ?? 0)) {
            // rekening sendiri sebagai tujuan (mis. biaya administrasi) boleh saja: tidak ada lawannya. Ditolak hanya bila Pihak ditautkan eksplisit.
            $linked = self::linkedAccount(trim((string) ($d['counterparty'] ?? '')));
            if ($linked && (int) $linked['id'] === (int) $target['id']) {
                $err['counterparty'] = 'Pihak ini adalah rekening ' . $target['name'] . ' itu sendiri. Pilih rekening sumber yang berbeda dari rekening penerima.';
            }
        } elseif (($d['tx_date'] ?? '') !== '' && $d['tx_date'] < $target['opening_date']) {
            $err['tx_date'] = 'Tanggal tidak boleh sebelum tanggal saldo awal rekening ' . $target['name'] . ' (' . fmt_date($target['opening_date']) . ').';
        }
        return $err;
    }
}
