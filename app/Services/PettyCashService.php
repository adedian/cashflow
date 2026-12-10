<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Models\Setting;
use RuntimeException;

/**
 * Kas Kecil: buku kas terpisah dari rekening bank (dana tunai untuk pengeluaran kecil).
 *  - expense  : pengeluaran kas kecil (mengurangi saldo)
 *  - topup    : isi ulang dari rekening bank → otomatis membuat Transaksi keluar di bank (kategori "Isi Kas Kecil", jenis Transfer antar rekening,
 *               jadi tidak terhitung sebagai biaya usaha); membatalkan isi ulang ikut membatalkan transaksi bank itu
 *  - other_in : penerimaan lain (mis. pengembalian sisa uang muka)
 * Saldo = saldo awal (app_settings: petty_opening_balance / petty_opening_date) + masuk − keluar (entri yang tidak dibatalkan).
 * Kode bukti otomatis: KK mm/nn (keluar), KM mm/nn (masuk).
 */
final class PettyCashService
{
    public const TOPUP_CATEGORY = 'Isi Kas Kecil';
    public const KINDS = ['expense' => 'Pengeluaran', 'topup' => 'Isi ulang dari bank', 'other_in' => 'Penerimaan lain'];
    public const PREFIX_OUT = 'KK';
    public const PREFIX_IN = 'KM';
    public const MAX_LINES = 30;

    public static function isIn(string $kind): bool
    {
        return $kind !== 'expense';
    }

    /** @return array{0:string,1:?string} [saldo awal, tanggal saldo awal] */
    public static function opening(): array
    {
        $a = parse_amount(Setting::get('petty_opening_balance', '0'), true) ?? '0.00';
        return [$a, Filters::date(Setting::get('petty_opening_date', ''))];
    }

    /** Saldo kas kecil per akhir hari $asOf (null = semua entri). */
    public static function balance(?string $asOf = null): string
    {
        [$open] = self::opening();
        $r = Db::one(
            "SELECT COALESCE(SUM(CASE WHEN kind = 'expense' THEN -amount ELSE amount END), 0) AS s FROM petty_cash_entries WHERE voided_at IS NULL" . ($asOf !== null ? ' AND entry_date <= ?' : ''),
            $asOf !== null ? [$asOf] : []
        );
        return bcadd($open, (string) $r['s'], 2);
    }

    /** Kategori "Isi Kas Kecil" (jenis Transfer, dipetakan ke akun Kas Kecil); dibuat bila belum ada. */
    public static function topupCategoryId(): int
    {
        $id = Db::val('SELECT id FROM categories WHERE name = ?', [self::TOPUP_CATEGORY]);
        if (!$id) {
            $id = Db::insert('categories', ['name' => self::TOPUP_CATEGORY, 'kind' => 'transfer', 'coa_id' => JournalService::pettyId()]);
            Version::bump('master');
        } else {
            Db::q('UPDATE categories SET coa_id = ? WHERE id = ? AND coa_id IS NULL', [JournalService::pettyId(), (int) $id]);
        }
        return (int) $id;
    }

    /** @return array{0:array,1:array} [data bersih, galat per field] */
    public static function validate(array $in, ?array $existing = null): array
    {
        $err = [];
        $kind = $existing['kind'] ?? (string) ($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            $err['kind'] = 'Pilih jenis catatan kas kecil.';
        }
        $locked = $existing !== null && ($existing['kind'] ?? '') === 'topup';   // isi ulang: tanggal, jumlah & rekening sumber terkunci (sudah menjadi transaksi bank)
        $date = $locked ? $existing['entry_date'] : Filters::date($in['entry_date'] ?? '');
        if ($date === null) {
            $err['entry_date'] = 'Tanggal tidak valid.';
        } elseif ($date > date('Y-m-d', strtotime('+366 days'))) {
            $err['entry_date'] = 'Tanggal terlalu jauh di masa depan.';
        }
        // Uraian & jumlah: pengeluaran / penerimaan lain = satu atau banyak baris (uraian + kategori + proyek + jumlah; jumlah catatan = Σ baris).
        // Bentuk lama (satu "description" + "amount" + category_id/project_id) tetap diterima sebagai satu baris. Isi ulang = satu uraian & jumlah.
        $lines = null;
        $desc = '';
        $amount = null;
        if ($kind !== 'topup' && is_array($in['line_desc'] ?? null)) {
            [$lines, $amount, $le, $desc] = self::parseLines($in);
            $err += $le;
            if ($amount !== null && bccomp($amount, '0', 2) <= 0) {
                $err['items'] ??= 'Total jumlah harus lebih dari nol.';
            }
        } else {
            $amount = $locked ? bcadd((string) $existing['amount'], '0', 2) : parse_amount($in['amount'] ?? '');
            if ($amount === null) {
                $err['amount'] = 'Jumlah tidak valid (contoh: 150000 atau 150.000,50).';
            } elseif (bccomp($amount, '0', 2) <= 0) {
                $err['amount'] = 'Jumlah harus lebih dari nol.';
            } elseif (bccomp($amount, '9999999999999.99', 2) > 0) {
                $err['amount'] = 'Jumlah terlalu besar.';
            }
            $desc = mb_substr(trim((string) ($in['description'] ?? '')), 0, 500);
            if ($desc === '') {
                $err['description'] = 'Uraian wajib diisi.';
            }
        }
        $cat = 0;
        $proj = 0;
        if ($lines !== null) {
            // kategori & proyek ada di TIAP baris; kolom pada catatan = nilai bersama bila semua baris sama, selain itu kosong
            $common = static function (string $k) use ($lines): int {
                $v = array_values(array_unique(array_map(static fn($l) => (int) ($l[$k] ?? 0), $lines)));
                return count($v) === 1 ? $v[0] : 0;
            };
            $cat = $common('category_id');
            $proj = $common('project_id');
        } elseif ($kind !== 'topup') {
            $cat = (int) ($in['category_id'] ?? 0);
            $proj = (int) ($in['project_id'] ?? 0);
            if ($cat > 0 && !Db::one('SELECT id FROM categories WHERE id = ? AND is_active = 1', [$cat])) {
                $err['category_id'] = 'Kategori tidak valid.';
            }
            if ($proj > 0 && !Db::one('SELECT id FROM projects WHERE id = ? AND is_active = 1', [$proj])) {
                $err['project_id'] = 'Proyek tidak valid.';
            }
            if ($desc !== '' && $amount !== null) {
                $lines = [['description' => $desc, 'category_id' => $cat > 0 ? $cat : null, 'project_id' => $proj > 0 ? $proj : null, 'amount' => $amount]];
            }
        }
        $src = null;
        if ($kind === 'topup') {
            if ($locked) {
                $src = (int) $existing['source_account_id'];
            } else {
                $src = (int) ($in['source_account_id'] ?? 0);
                if (!Db::one('SELECT id FROM accounts WHERE id = ? AND is_active = 1', [$src])) {
                    $err['source_account_id'] = 'Pilih rekening bank sumber isi ulang.';
                }
            }
        }
        $d = [
            'kind' => $kind, 'entry_date' => $date ?? '', 'amount' => $amount ?? '0.00', 'description' => $desc,
            'counterparty' => mb_substr(trim((string) ($in['counterparty'] ?? '')), 0, 255) ?: null,
            'category_id' => $cat > 0 ? $cat : null, 'project_id' => $proj > 0 ? $proj : null, 'source_account_id' => $src ?: null,
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500) ?: null,
            // kiriman tanpa field = pertahankan nilai lama (catatan lama); tidak dicentang = komplit
            'incomplete' => array_key_exists('incomplete', $in) ? (!empty($in['incomplete']) && (string) $in['incomplete'] !== '0' ? 1 : 0) : (int) ($existing['incomplete'] ?? 0),
            'lines' => $lines,   // null = tidak ada rincian untuk disimpan (isi ulang); dilepas sebelum insert/update
        ];
        return [$d, $err];
    }

    /**
     * Baris uraian dari formulir: line_desc[] + line_cat[] + line_proj[] + line_amount[] (baris kosong diabaikan; jumlah boleh negatif = potongan).
     * @return array{0:?array,1:?string,2:array,3:string} [baris, total, galat, ringkasan uraian]
     */
    private static function parseLines(array $in): array
    {
        $err = [];
        $bad = static fn(?string $a) => $a === null
            ? 'Jumlah tidak valid (contoh: 150000 atau 150.000,50).'
            : (bccomp($a, '0', 2) === 0 ? 'Jumlah tidak boleh nol.' : (bccomp($a, '9999999999999.99', 2) > 0 || bccomp($a, '-9999999999999.99', 2) < 0 ? 'Jumlah terlalu besar.' : null));
        $descs = array_values($in['line_desc']);
        $amts = is_array($in['line_amount'] ?? null) ? array_values($in['line_amount']) : [];
        $cats = is_array($in['line_cat'] ?? null) ? array_values($in['line_cat']) : [];
        $projs = is_array($in['line_proj'] ?? null) ? array_values($in['line_proj']) : [];
        $okCat = array_flip(array_map('intval', array_column(Db::all('SELECT id FROM categories WHERE is_active = 1'), 'id')));
        $okProj = array_flip(array_map('intval', array_column(Db::all('SELECT id FROM projects WHERE is_active = 1'), 'id')));
        $lines = [];
        $total = '0.00';
        foreach ($descs as $i => $rawDesc) {
            $desc = is_scalar($rawDesc) ? trim((string) $rawDesc) : '';
            $rawAmt = is_scalar($amts[$i] ?? null) ? trim((string) $amts[$i]) : '';
            $cid = is_scalar($cats[$i] ?? null) ? (int) $cats[$i] : 0;
            $pid = is_scalar($projs[$i] ?? null) ? (int) $projs[$i] : 0;
            if ($desc === '' && $rawAmt === '' && $cid === 0 && $pid === 0) {
                continue;   // baris kosong diabaikan
            }
            $row = $i + 1;
            if (count($lines) >= self::MAX_LINES) {
                $err['items'] ??= 'Uraian terlalu banyak (maksimal ' . self::MAX_LINES . ' baris).';
                break;
            }
            if ($desc === '') {
                $err['items'] ??= 'Uraian baris ' . $row . ' wajib diisi.';
            }
            $a = $rawAmt === '' ? null : parse_amount($rawAmt, true);
            if ($rawAmt === '') {
                $err['items'] ??= 'Jumlah baris ' . $row . ' wajib diisi.';
            } elseif (($m = $bad($a)) !== null) {
                $err['items'] ??= 'Jumlah baris ' . $row . ': ' . lcfirst(rtrim($m, '.')) . '.';
            }
            if ($cid > 0 && !isset($okCat[$cid])) {
                $err['items'] ??= 'Kategori baris ' . $row . ' tidak valid.';
            }
            if ($pid > 0 && !isset($okProj[$pid])) {
                $err['items'] ??= 'Proyek baris ' . $row . ' tidak valid.';
            }
            if ($a !== null) {
                $total = bcadd($total, $a, 2);
            }
            $lines[] = ['description' => mb_substr($desc, 0, 500), 'category_id' => $cid > 0 ? $cid : null, 'project_id' => $pid > 0 ? $pid : null, 'amount' => $a ?? '0.00'];
        }
        if (!$lines) {
            $err['items'] = 'Isi minimal satu uraian beserta jumlahnya.';
            return [[], null, $err, ''];
        }
        if (!isset($err['items']) && bccomp($total, '9999999999999.99', 2) > 0) {
            $err['items'] = 'Total jumlah terlalu besar.';
        }
        return [$lines, $err ? null : $total, $err, mb_substr(implode(' · ', array_column($lines, 'description')), 0, 500)];
    }

    /**
     * Rincian uraian suatu catatan: tabel petty_cash_items; catatan lama (tanpa baris) = satu baris dari uraian, kategori, proyek & jumlah catatan.
     * Isi ulang selalu satu baris (kategori ditetapkan sistem).
     * @return list<array{description:string,amount:string,category_id:?int,project_id:?int,category_name:?string,project_name:?string}>
     */
    public static function lines(array $e): array
    {
        $rows = self::itemsFor([(int) $e['id']])[(int) $e['id']] ?? [];
        if ($rows) {
            return $rows;
        }
        $name = static fn(string $t, $id) => $id !== null && (int) $id > 0 ? (Db::val('SELECT name FROM ' . $t . ' WHERE id = ?', [(int) $id]) ?: null) : null;
        $cid = ($e['category_id'] ?? null) !== null ? (int) $e['category_id'] : null;
        $pid = ($e['project_id'] ?? null) !== null ? (int) $e['project_id'] : null;
        return [[
            'description' => (string) ($e['description'] ?? ''), 'amount' => bcadd((string) ($e['amount'] ?? '0'), '0', 2), 'category_id' => $cid, 'project_id' => $pid,
            'category_name' => $e['kind'] === 'topup' ? self::TOPUP_CATEGORY : ($e['category_name'] ?? $name('categories', $cid)), 'project_name' => $e['project_name'] ?? $name('projects', $pid),
        ]];
    }

    /** Baris tersimpan untuk beberapa catatan sekaligus. @return array<int,list<array>> entry_id => baris urut */
    private static function itemsFor(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (Db::all(
            'SELECT i.entry_id, i.description, i.amount, i.category_id, i.project_id, c.name AS category_name, p.name AS project_name
             FROM petty_cash_items i LEFT JOIN categories c ON c.id = i.category_id LEFT JOIN projects p ON p.id = i.project_id
             WHERE i.entry_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY i.entry_id, i.line_no',
            array_values($ids)
        ) as $r) {
            $out[(int) $r['entry_id']][] = [
                'description' => (string) $r['description'], 'amount' => bcadd((string) $r['amount'], '0', 2),
                'category_id' => $r['category_id'] !== null ? (int) $r['category_id'] : null, 'project_id' => $r['project_id'] !== null ? (int) $r['project_id'] : null,
                'category_name' => $r['category_name'], 'project_name' => $r['project_name'],
            ];
        }
        return $out;
    }

    /** Ganti seluruh baris tersimpan suatu catatan (dipanggil di dalam transaksi DB). */
    private static function saveLines(int $id, ?array $lines): void
    {
        if ($lines === null) {
            return;
        }
        Db::q('DELETE FROM petty_cash_items WHERE entry_id = ?', [$id]);
        foreach (array_values($lines) as $i => $l) {
            Db::insert('petty_cash_items', ['entry_id' => $id, 'line_no' => $i + 1, 'description' => $l['description'], 'category_id' => $l['category_id'] ?? null, 'project_id' => $l['project_id'] ?? null, 'amount' => $l['amount']]);
        }
    }

    private static function linesText(?array $lines): string
    {
        return implode(' | ', array_map(static fn($l) => $l['description'] . ' [kat=' . ($l['category_id'] ?? '-') . ', proy=' . ($l['project_id'] ?? '-') . '] ' . $l['amount'], $lines ?? []));
    }

    public static function create(array $d, int $userId): int
    {
        $lock = VoucherCode::lock('petty_cash_entries');
        try {
            return (int) Db::tx(function () use ($d, $userId) {
                $code = VoucherCode::next('petty_cash_entries', self::isIn($d['kind']) ? self::PREFIX_IN : self::PREFIX_OUT, $d['entry_date']);
                $txId = null;
                if ($d['kind'] === 'topup') {
                    $txId = self::bankTransaction($d, $code, $userId);
                }
                $lines = $d['lines'] ?? null;
                $d = array_diff_key($d, ['lines' => 1]);
                self::ensureParty($d);
                $id = Db::insert('petty_cash_entries', $d + ['voucher_code' => $code, 'transaction_id' => $txId, 'created_by' => $userId]);
                self::saveLines($id, $lines);
                Audit::log('petty_create', 'petty_cash', (string) $id, $code . ' ' . $d['kind'] . ' ' . $d['amount'] . ' — ' . mb_substr($d['description'], 0, 120), null, $d + ['voucher_code' => $code, 'transaction_id' => $txId, 'lines' => self::linesText($lines)]);
                Version::bump('transactions');
                return $id;
            });
        } finally {
            VoucherCode::unlock($lock);
        }
    }

    /**
     * Penerima / pengambil / penyetor otomatis masuk master Pihak bila belum ada (nama disamakan dengan huruf di master),
     * sehingga tampil di dropdown Pihak (Kas Kecil & Transaksi). Isi ulang tidak memakai penerima.
     */
    private static function ensureParty(array &$d): void
    {
        if (($d['kind'] ?? '') === 'topup' || ($d['counterparty'] ?? null) === null) {
            return;
        }
        $name = PartyService::clean((string) $d['counterparty']);
        if ($name === '') {
            $d['counterparty'] = null;
            return;
        }
        $canon = PartyService::canonical($name);
        if ($canon === null) {
            $pid = Db::insert('parties', ['name' => $name]);
            Audit::log('party_create', 'party', (string) $pid, "Tambah pihak $name (dari Kas Kecil)", null, ['name' => $name]);
            Version::bump('master');
            $canon = $name;
        }
        $d['counterparty'] = $canon;
    }

    /** Transaksi bank keluar untuk isi ulang kas kecil (lewat TransactionService agar kode bukti, audit & saldo konsisten). */
    private static function bankTransaction(array $d, string $code, int $userId): int
    {
        [$td, $err] = TransactionService::validate([
            'account_id' => $d['source_account_id'], 'tx_date' => $d['entry_date'], 'direction' => 'out',
            'line_desc' => [mb_substr('Isi Kas Kecil ' . $code . ' — ' . $d['description'], 0, 500)],
            'line_cat' => [self::topupCategoryId()], 'line_proj' => [''], 'line_amount' => [$d['amount']],
            'counterparty' => '', 'line_note' => [''],
        ]);
        if ($err) {
            throw new RuntimeException('Transaksi bank untuk isi ulang tidak valid: ' . implode(' ', array_map('strval', $err)));
        }
        return TransactionService::create($td, $userId, null);
    }

    public static function update(int $id, array $d, int $userId): void
    {
        Db::tx(function () use ($id, $d, $userId) {
            $old = Db::one('SELECT * FROM petty_cash_entries WHERE id = ? FOR UPDATE', [$id]);
            if (!$old) {
                throw new RuntimeException('Catatan kas kecil tidak ditemukan.');
            }
            if ($old['voided_at'] !== null) {
                throw new RuntimeException('Catatan yang sudah dibatalkan tidak dapat diubah. Pulihkan terlebih dahulu.');
            }
            $d['kind'] = $old['kind'];
            self::ensureParty($d);
            $set = array_intersect_key($d, array_flip(['entry_date', 'amount', 'description', 'counterparty', 'category_id', 'project_id', 'note', 'incomplete'])) + ['updated_by' => $userId];
            Db::update('petty_cash_entries', $id, $set);
            $before = array_intersect_key($old, $set);
            if (($d['lines'] ?? null) !== null) {
                $before['lines'] = self::linesText(self::lines($old));
                $set['lines'] = self::linesText($d['lines']);
                self::saveLines($id, $d['lines']);
            }
            Audit::log('petty_update', 'petty_cash', (string) $id, 'Ubah ' . $old['voucher_code'] . ': ' . mb_substr($d['description'], 0, 120), $before, $set);
            Version::bump('transactions');
        });
    }

    public static function void(int $id, int $userId, string $reason): void
    {
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') {
            throw new RuntimeException('Alasan pembatalan wajib diisi.');
        }
        Db::tx(function () use ($id, $userId, $reason) {
            $old = Db::one('SELECT * FROM petty_cash_entries WHERE id = ? FOR UPDATE', [$id]);
            if (!$old) {
                throw new RuntimeException('Catatan kas kecil tidak ditemukan.');
            }
            if ($old['voided_at'] !== null) {
                throw new RuntimeException('Catatan sudah dibatalkan.');
            }
            if ($old['transaction_id'] !== null && Db::val('SELECT voided_at FROM transactions WHERE id = ?', [(int) $old['transaction_id']]) === null) {
                TransactionService::void((int) $old['transaction_id'], $userId, 'Isi kas kecil ' . $old['voucher_code'] . ' dibatalkan: ' . $reason);
            }
            Db::q('UPDATE petty_cash_entries SET voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ?', [$userId, $reason, $id]);
            Audit::log('petty_void', 'petty_cash', (string) $id, 'Batalkan ' . $old['voucher_code'] . ' — ' . $reason, ['voided' => false], ['voided' => true, 'reason' => $reason]);
            Version::bump('transactions');
        });
    }

    public static function restore(int $id, int $userId): void
    {
        Db::tx(function () use ($id, $userId) {
            $old = Db::one('SELECT * FROM petty_cash_entries WHERE id = ? FOR UPDATE', [$id]);
            if (!$old || $old['voided_at'] === null) {
                throw new RuntimeException('Catatan tidak ditemukan atau tidak dalam keadaan dibatalkan.');
            }
            if ($old['transaction_id'] !== null && Db::val('SELECT voided_at FROM transactions WHERE id = ?', [(int) $old['transaction_id']]) !== null) {
                TransactionService::restore((int) $old['transaction_id'], $userId);
            }
            Db::q('UPDATE petty_cash_entries SET voided_at = NULL, voided_by = NULL, void_reason = NULL, updated_by = ? WHERE id = ?', [$userId, $id]);
            Audit::log('petty_restore', 'petty_cash', (string) $id, 'Pulihkan ' . $old['voucher_code'], ['voided' => true], ['voided' => false]);
            Version::bump('transactions');
        });
    }

    /** Filter daftar/cetak Kas Kecil dari query string; Tutup bulan mengunci periode untuk semua akun kecuali Super Admin. */
    public static function filters(\App\Core\Request $req, bool $isAdmin): array
    {
        $from = Filters::date($req->str('from')) ?? date('Y-m-01');
        $to = Filters::date($req->str('to')) ?? date('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $lock = Filters::tutupBerlaku();
        if ($lock) {
            [$from, $to] = Filters::tutupPeriode();
        }
        $kind = $req->str('kind');
        return [
            'from' => $from, 'to' => $to, 'lock' => $lock, 'kind' => isset(self::KINDS[$kind]) ? $kind : '',
            'q' => mb_substr($req->str('q'), 0, 100), 'void' => $isAdmin && $req->str('void') === '1',
            'status' => in_array($req->str('status'), ['komplit', 'belum'], true) ? $req->str('status') : '',
        ];
    }

    /**
     * Buku kas kecil periode $from..$to: saldo awal periode, SATU BARIS PER URAIAN dengan saldo berjalan, total masuk/keluar.
     * Tiap baris memuat data catatan + uraian, kategori, proyek & jumlah baris itu (line_no, line_count; catatan & penerima dipakai di baris pertama).
     * Baris yang dibatalkan hanya tampil bila $includeVoid (tidak memengaruhi saldo).
     * @return array{opening:string,rows:array,in:string,out:string,closing:string}
     */
    public static function book(string $from, string $to, string $kind = '', string $q = '', bool $includeVoid = false, string $status = ''): array
    {
        $opening = self::balance(date('Y-m-d', strtotime($from . ' -1 day')));
        $entries = Db::all(
            'SELECT e.*, c.name AS category_name, p.name AS project_name, a.name AS source_name FROM petty_cash_entries e
             LEFT JOIN categories c ON c.id = e.category_id LEFT JOIN projects p ON p.id = e.project_id LEFT JOIN accounts a ON a.id = e.source_account_id
             WHERE e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.id',
            [$from, $to]
        );
        $items = self::itemsFor(array_map(static fn($r) => (int) $r['id'], $entries));
        $run = $opening;
        $in = '0.00';
        $out = '0.00';
        $res = [];
        $q = mb_strtolower($q);
        foreach ($entries as $r) {
            $void = $r['voided_at'] !== null;
            $isIn = self::isIn($r['kind']);
            $lines = ($items[(int) $r['id']] ?? null) ?: self::lines($r);
            $show = !(($void && !$includeVoid) || ($kind !== '' && $r['kind'] !== $kind)
                || ($status === 'belum' && empty($r['incomplete'])) || ($status === 'komplit' && !empty($r['incomplete'])));   // filter Status data hanya menyaring tampilan, saldo tetap utuh
            if ($show && $q !== '') {
                $hay = [$r['voucher_code'], $r['counterparty'], $r['note'], $r['source_name']];
                foreach ($lines as $l) {
                    array_push($hay, $l['description'], $l['category_name'], $l['project_name']);
                }
                $show = mb_strpos(mb_strtolower(implode(' ', array_map('strval', $hay))), $q) !== false;
            }
            foreach ($lines as $k => $l) {
                if (!$void) {
                    $run = $isIn ? bcadd($run, $l['amount'], 2) : bcsub($run, $l['amount'], 2);
                    $isIn ? ($in = bcadd($in, $l['amount'], 2)) : ($out = bcadd($out, $l['amount'], 2));
                }
                if (!$show) {
                    continue;
                }
                $res[] = array_merge($r, [
                    'entry_amount' => $r['amount'], 'description' => $l['description'], 'amount' => $l['amount'],
                    'category_name' => $l['category_name'], 'project_name' => $l['project_name'], 'line_no' => $k + 1, 'line_count' => count($lines), 'bal' => $run,
                ]);
            }
        }
        return ['opening' => $opening, 'rows' => $res, 'in' => $in, 'out' => $out, 'closing' => $run];
    }
}
