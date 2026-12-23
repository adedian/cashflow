<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Models\Setting;
use RuntimeException;

/**
 * Kas Kecil: buku kas terpisah dari rekening bank (dana tunai untuk pengeluaran kecil).
 *  - expense  : pengeluaran kas kecil (mengurangi saldo)
 *  - other_in : penerimaan lain (mis. pengembalian sisa uang muka)
 *  - Dana dari bank TIDAK diinput di sini (mengikuti Cashflow MRB): baris Transaksi berkategori "Kas Kecil" / "Isi Kas Kecil" (atau Pihak
 *    "Kas Kecil") otomatis tampil di buku ini. Dibaca langsung dari Transaksi (tidak disalin), jadi ubah / batalkan / pulihkan di sana ikut
 *    berlaku. Bank keluar = Kas Kecil masuk; bank masuk (setor sisa kas) = Kas Kecil keluar. Transaksi sebelum tanggal saldo awal tidak dihitung.
 *  - Catatan "isi ulang dari bank" versi lama (petty_cash_entries dengan transaction_id) tidak dipakai lagi: uangnya sudah ada di Transaksi
 *    bank yang dulu dibuatnya, jadi transaksi itu diperlakukan sama seperti transaksi Kas Kecil lain. Barisnya tetap tersimpan sebagai riwayat.
 * Saldo = saldo awal (app_settings: petty_opening_balance / petty_opening_date) + masuk − keluar (yang tidak dibatalkan).
 * Kode bukti otomatis: KK yy/mm/nnn (keluar), KM yy/mm/nnn (masuk).
 */
final class PettyCashService
{
    /** Kategori Transaksi (atau nama Pihak) yang membuat transaksi itu masuk ke Kas Kecil. */
    public const BANK_CATEGORY = 'Kas Kecil';
    /** Kategori yang dulu dibuat otomatis oleh isian "isi ulang dari bank"; tetap dikenali. */
    public const TOPUP_CATEGORY = 'Isi Kas Kecil';
    public const KINDS = ['expense' => 'Pengeluaran', 'topup' => 'Dari Bank', 'other_in' => 'Penerimaan lain'];
    /** Jenis yang diinput lewat formulir Kas Kecil (dana dari bank datang otomatis dari Transaksi). */
    public const FORM_KINDS = ['expense' => 'Pengeluaran', 'other_in' => 'Penerimaan lain'];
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
        $s = Db::val(
            "SELECT COALESCE(SUM(CASE WHEN kind = 'expense' THEN -amount ELSE amount END), 0) FROM petty_cash_entries WHERE voided_at IS NULL AND transaction_id IS NULL" . ($asOf !== null ? ' AND entry_date <= ?' : ''),
            $asOf !== null ? [$asOf] : []
        );
        $bal = bcadd($open, (string) $s, 2);
        foreach (self::bankRows(null, $asOf) as $r) {
            $bal = $r['is_in'] ? bcadd($bal, $r['amount'], 2) : bcsub($bal, $r['amount'], 2);
        }
        return $bal;
    }

    /**
     * Baris Transaksi bank yang masuk Kas Kecil (lihat catatan di atas), satu per uraian, berbentuk sama dengan baris buku.
     * @return list<array>
     */
    public static function bankRows(?string $from, ?string $to): array
    {
        [, $openDate] = self::opening();
        $from = max((string) $from, (string) $openDate);   // yang lebih baru; '' = tanpa batas
        $cats = array_map(static fn($r) => (int) $r['id'], Db::all('SELECT id FROM categories WHERE name IN (?, ?)', [self::BANK_CATEGORY, self::TOPUP_CATEGORY])) ?: [0];
        $p = [...$cats, self::BANK_CATEGORY];
        $where = '';
        if ($from !== '') {
            $where .= ' AND t.tx_date >= ?';
            $p[] = $from;
        }
        if ($to !== null) {
            $where .= ' AND t.tx_date <= ?';
            $p[] = $to;
        }
        $rows = Db::all(
            'SELECT t.id AS transaction_id, t.tx_date, t.voucher_code, t.counterparty, t.note, t.incomplete, t.debit, t.credit, a.name AS source_name,
                    i.transaction_id AS has_item, COALESCE(i.description, t.description) AS description, i.amount AS item_amount,
                    c.name AS category_name, pr.name AS project_name
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             LEFT JOIN transaction_items i ON i.transaction_id = t.id
             LEFT JOIN categories c ON c.id = IF(i.transaction_id IS NULL, t.category_id, i.category_id)
             LEFT JOIN projects pr ON pr.id = IF(i.transaction_id IS NULL, t.project_id, i.project_id)
             WHERE t.voided_at IS NULL AND (IF(i.transaction_id IS NULL, t.category_id, i.category_id) IN (' . implode(',', array_fill(0, count($cats), '?')) . ') OR t.counterparty = ?)' . $where . '
             ORDER BY t.tx_date, t.id, i.line_no',
            $p
        );
        $out = [];
        $count = [];
        foreach ($rows as $r) {
            $bankOut = bccomp((string) $r['credit'], '0', 2) !== 0;
            $amount = $r['has_item'] !== null ? (string) $r['item_amount'] : (string) ($bankOut ? $r['credit'] : $r['debit']);
            $tid = (int) $r['transaction_id'];
            $count[$tid] = ($count[$tid] ?? 0) + 1;
            $out[] = [
                'id' => 0, 'transaction_id' => $tid, 'entry_date' => $r['tx_date'], 'kind' => 'topup', 'is_in' => $bankOut, 'from_bank' => true,
                'voucher_code' => $r['voucher_code'], 'counterparty' => $r['counterparty'], 'note' => $r['note'], 'incomplete' => $r['incomplete'],
                'voided_at' => null, 'source_name' => $r['source_name'], 'description' => (string) $r['description'],
                'amount' => bcadd($amount, '0', 2), 'category_name' => $r['category_name'], 'project_name' => $r['project_name'], 'line_no' => $count[$tid],
            ];
        }
        return $out;
    }

    /** Isi kolom Rekening Lawan di Transaksi: Pihak bila diisi; transaksi Kas Kecil tanpa Pihak memakai nama rekening banknya. */
    public static function partyName(array $t): string
    {
        $p = (string) ($t['counterparty'] ?? '');
        return $p === '' && in_array($t['category_name'] ?? '', [self::BANK_CATEGORY, self::TOPUP_CATEGORY], true) ? (string) ($t['account_name'] ?? '') : $p;
    }

    /** @return array{0:array,1:array} [data bersih, galat per field] */
    public static function validate(array $in, ?array $existing = null): array
    {
        $err = [];
        $kind = $existing['kind'] ?? (string) ($in['kind'] ?? '');
        if (!isset(self::FORM_KINDS[$kind])) {
            $err['kind'] = 'Pilih jenis catatan kas kecil.';
        }
        $date = Filters::date($in['entry_date'] ?? '');
        if ($date === null) {
            $err['entry_date'] = 'Tanggal tidak valid.';
        } elseif ($date > date('Y-m-d', strtotime('+366 days'))) {
            $err['entry_date'] = 'Tanggal terlalu jauh di masa depan.';
        }
        // Uraian & jumlah: pengeluaran / penerimaan lain = satu atau banyak baris (uraian + kategori + proyek + jumlah; jumlah catatan = Σ baris).
        // Bentuk lama (satu "description" + "amount" + category_id/project_id) tetap diterima sebagai satu baris.
        $lines = null;
        $desc = '';
        $amount = null;
        if (is_array($in['line_desc'] ?? null)) {
            [$lines, $amount, $le, $desc] = self::parseLines($in);
            $err += $le;
            if ($amount !== null && bccomp($amount, '0', 2) <= 0) {
                $err['items'] ??= 'Total jumlah harus lebih dari nol.';
            }
        } else {
            $amount = parse_amount($in['amount'] ?? '');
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
        } else {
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
        $d = [
            'kind' => $kind, 'entry_date' => $date ?? '', 'amount' => $amount ?? '0.00', 'description' => $desc,
            'counterparty' => mb_substr(trim((string) ($in['counterparty'] ?? '')), 0, 255) ?: null,
            'category_id' => $cat > 0 ? $cat : null, 'project_id' => $proj > 0 ? $proj : null,
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500) ?: null,
            // kiriman tanpa field = pertahankan nilai lama (catatan lama); tidak dicentang = komplit
            'incomplete' => array_key_exists('incomplete', $in) ? (!empty($in['incomplete']) && (string) $in['incomplete'] !== '0' ? 1 : 0) : (int) ($existing['incomplete'] ?? 0),
            'lines' => $lines,   // null = tidak ada rincian untuk disimpan; dilepas sebelum insert/update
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
     * Isi ulang lama selalu satu baris (kategori ditetapkan sistem).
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
                $lines = $d['lines'] ?? null;
                $d = array_diff_key($d, ['lines' => 1]);
                self::ensureParty($d);
                $id = Db::insert('petty_cash_entries', $d + ['voucher_code' => $code, 'created_by' => $userId]);
                self::saveLines($id, $lines);
                Audit::log('petty_create', 'petty_cash', (string) $id, $code . ' ' . $d['kind'] . ' ' . $d['amount'] . ' — ' . mb_substr($d['description'], 0, 120), null, $d + ['voucher_code' => $code, 'lines' => self::linesText($lines)]);
                Version::bump('transactions');
                return $id;
            });
        } finally {
            VoucherCode::unlock($lock);
        }
    }

    /**
     * Penerima / pengambil / penyetor otomatis masuk master Pihak bila belum ada (nama disamakan dengan huruf di master),
     * sehingga tampil di dropdown Pihak (Kas Kecil & Transaksi).
     */
    private static function ensureParty(array &$d): void
    {
        if (($d['counterparty'] ?? null) === null) {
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
     * Buku kas kecil periode $from..$to (catatan sendiri + Transaksi bank Kas Kecil): saldo awal periode, SATU BARIS PER URAIAN dengan
     * saldo berjalan, total masuk/keluar. Pada tanggal yang sama, dana dari bank diurutkan lebih dulu.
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
             WHERE e.transaction_id IS NULL AND e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.id',
            [$from, $to]
        );
        $items = self::itemsFor(array_map(static fn($r) => (int) $r['id'], $entries));
        $all = self::bankRows($from, $to);
        $counts = array_count_values(array_column($all, 'transaction_id'));
        foreach ($all as &$b) {
            $b['line_count'] = $counts[$b['transaction_id']];
        }
        unset($b);
        foreach ($entries as $r) {
            $lines = ($items[(int) $r['id']] ?? null) ?: self::lines($r);
            foreach ($lines as $k => $l) {
                $all[] = array_merge($r, [
                    'entry_amount' => $r['amount'], 'description' => $l['description'], 'amount' => $l['amount'],
                    'category_name' => $l['category_name'], 'project_name' => $l['project_name'], 'line_no' => $k + 1, 'line_count' => count($lines),
                    'is_in' => self::isIn($r['kind']), 'from_bank' => false,
                ]);
            }
        }
        // usort stabil: urutan baris dalam satu bukti tetap
        usort($all, static fn($a, $b) => [$a['entry_date'], !$a['from_bank']] <=> [$b['entry_date'], !$b['from_bank']]);
        $run = $opening;
        $in = '0.00';
        $out = '0.00';
        $res = [];
        $q = mb_strtolower($q);
        // pencarian cocok pada salah satu baris = seluruh bukti tampil
        $key = static fn(array $r): string => $r['from_bank'] ? 'b' . $r['transaction_id'] : 'p' . $r['id'];
        $hit = [];
        if ($q !== '') {
            foreach ($all as $r) {
                $hay = [$r['voucher_code'], $r['counterparty'], $r['note'], $r['source_name'], $r['description'], $r['category_name'], $r['project_name']];
                if (mb_strpos(mb_strtolower(implode(' ', array_map('strval', $hay))), $q) !== false) {
                    $hit[$key($r)] = true;
                }
            }
        }
        foreach ($all as $r) {
            $void = $r['voided_at'] !== null;
            if (!$void) {
                $run = $r['is_in'] ? bcadd($run, $r['amount'], 2) : bcsub($run, $r['amount'], 2);
                $r['is_in'] ? ($in = bcadd($in, $r['amount'], 2)) : ($out = bcadd($out, $r['amount'], 2));
            }
            // filter hanya menyaring tampilan, saldo tetap utuh
            if (($void && !$includeVoid) || ($kind !== '' && $r['kind'] !== $kind)
                || ($status === 'belum' && empty($r['incomplete'])) || ($status === 'komplit' && !empty($r['incomplete']))
                || ($q !== '' && !isset($hit[$key($r)]))) {
                continue;
            }
            $res[] = $r + ['bal' => $run];
        }
        return ['opening' => $opening, 'rows' => $res, 'in' => $in, 'out' => $out, 'closing' => $run];
    }
}
