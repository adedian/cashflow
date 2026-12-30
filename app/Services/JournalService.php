<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Models\Setting;

/**
 * Jurnal (pembukuan berpasangan) di atas data yang sudah ada.
 *  - Jurnal OTOMATIS dibentuk setiap kali dibaca (tidak disimpan) dari: Transaksi bank (tiap baris uraian), Kas Kecil, dan saldo awal rekening,
 *    sehingga ubah/batal/pulihkan transaksi selalu konsisten dengan jurnalnya.
 *  - Jurnal MANUAL disimpan di journal_entries/journal_lines (penyesuaian; debit harus sama dengan kredit).
 * Aturan jurnal transaksi: Mutasi Masuk → Debit akun rekening / Kredit akun kategori; Mutasi Keluar → Debit akun kategori / Kredit akun rekening.
 * Transfer otomatis antar rekening internal = SATU jurnal (Debit rekening penerima / Kredit rekening sumber), apa pun kategori asalnya.
 * Akun rekening = accounts.coa_id, akun kategori = categories.coa_id. Bila salah satunya belum ada, catatan itu TIDAK dijurnal dan masuk
 * antrean "Belum Dipetakan" (tidak ada akun tebakan / akun sementara). Isi ulang Kas Kecil dijurnal lewat transaksi bank berkategori
 * "Isi Kas Kecil" yang dipetakan ke akun Kas Kecil, jadi tidak dijurnal dua kali.
 */
final class JournalService
{
    public const PETTY = '112000';
    public const TRANSIT = '119900';
    public const OPENING = '390000';

    public const TYPES = ['asset' => 'Aset', 'liability' => 'Liabilitas', 'equity' => 'Ekuitas', 'revenue' => 'Pendapatan', 'expense' => 'Beban'];
    /** Akun bawaan sistem: kode => [nama, kelompok, jenis akun, saldo normal]. Dibuat ulang bila hilang. */
    private const SYSTEM = [
        self::PETTY => ['Kas Kecil', 'asset', 'Kas & Bank', 'D'],
        self::TRANSIT => ['Transit Antar Rekening', 'asset', 'Kas & Bank', 'D'],
        self::OPENING => ['Saldo Awal', 'equity', 'Saldo Awal', 'K'],
    ];
    /**
     * Pemetaan bawaan kategori → kode akun, HANYA untuk kategori yang akunnya jelas dari namanya (huruf kecil).
     * Kategori lain sengaja tidak dipetakan: menunggu keputusan accounting (antrean "Belum Dipetakan").
     */
    public const NAME_DEFAULT = [
        'penerimaan proyek' => '410000', 'penerimaan penjualan lampu' => '420000', 'pendapatan bunga' => '611000', 'pendapatan lain-lain' => '616000',
        'diskon proyek' => '460000', 'biaya gaji project' => '523000', 'fee proyek' => '512300', 'biaya komisi' => '512100', 'biaya gaji staff' => '531000',
        'biaya pelatihan' => '531700', 'biaya internet' => '533300', 'biaya telpon' => '533300', 'biaya langganan' => '533300',
        'biaya pemanfaatan kendaraan' => '534000', 'biaya sewa kendaraan' => '534100', 'biaya kirim' => '538000', 'biaya asosiasi' => '539000',
        'biaya iuran kantor' => '539000', 'biaya perijinan' => '539000', 'biaya konsultan' => '539100', 'biaya pemeliharaan gedung' => '551000',
        'biaya pemeliharaan inventaris kantor' => '552000', 'biaya pemeliharaan kendaraan' => '554000', 'biaya asuransi kendaraan' => '555000',
        'biaya lain-lain' => '580000', 'biaya admin bank' => '621000', 'biaya transfer' => '623000', 'biaya bunga bank' => '625000',
        'pajak bunga bank' => '624000', 'pajak pbb' => '571000', 'pindah dana' => self::TRANSIT, 'transfer antar rekening' => self::TRANSIT,
        'kas kecil' => self::PETTY, 'bon sementara' => '114400', 'piutang karyawan' => '114300', 'uang muka' => '117200',
        'pembayaran hutang usaha' => '211000',
    ];
    public const SRC_LABEL = ['transaksi' => 'Transaksi', 'kaskecil' => 'Kas Kecil', 'saldo' => 'Saldo awal', 'manual' => 'Memorial'];

    private static ?array $coa = null;

    public static function flush(): void
    {
        self::$coa = null;
    }

    /** @return array<int,array> id => baris coa_accounts */
    public static function coa(): array
    {
        if (self::$coa === null) {
            self::$coa = [];
            foreach (Db::all('SELECT * FROM coa_accounts ORDER BY code') as $r) {
                self::$coa[(int) $r['id']] = $r;
            }
        }
        return self::$coa;
    }

    public static function findByCode(string $code): ?int
    {
        foreach (self::coa() as $id => $r) {
            if ($r['code'] === $code) {
                return $id;
            }
        }
        return null;
    }

    /** ID akun bawaan sistem; dibuat ulang bila hilang (mis. terhapus manual) agar jurnal tidak pecah. */
    public static function idByCode(string $code): int
    {
        $id = self::findByCode($code);
        if ($id !== null) {
            return $id;
        }
        if (!isset(self::SYSTEM[$code])) {
            throw new \RuntimeException('Akun ' . $code . ' tidak ditemukan.');
        }
        [$name, $type, $sub, $nb] = self::SYSTEM[$code];
        $id = Db::insert('coa_accounts', ['code' => $code, 'name' => $name, 'type' => $type, 'subgroup' => $sub, 'normal_balance' => $nb, 'is_system' => 1]);
        self::flush();
        return $id;
    }

    public static function pettyId(): int
    {
        $set = (int) Setting::get('coa_petty_cash', '0');
        return ($set > 0 && isset(self::coa()[$set])) ? $set : self::idByCode(self::PETTY);
    }

    public static function openingId(): int
    {
        return self::idByCode(self::OPENING);
    }

    /** Saldo normal akun: true = debit, false = kredit (disimpan per akun karena akun kontra berbeda dari kelompoknya). */
    public static function normalDebit(array $coa): bool
    {
        return ($coa['normal_balance'] ?? 'D') === 'D';
    }

    /** coa = 0 berarti belum dipetakan (catatannya tidak akan dijurnal). */
    private static function line(int $coa, string $d, string $c, ?string $memo = null): array
    {
        return ['coa' => $coa, 'd' => $d, 'c' => $c, 'memo' => $memo, 'code' => null, 'missing' => null];
    }

    /** Baris jurnal untuk nominal bertanda $a di sisi $side ('d'|'c'); nominal negatif membalik sisinya. */
    private static function signed(int $coa, string $side, string $a, ?string $memo = null): array
    {
        $neg = bccomp($a, '0', 2) < 0;
        $abs = ltrim($a, '-');
        $debit = ($side === 'd') !== $neg;
        return self::line($coa, $debit ? $abs : '0.00', $debit ? '0.00' : $abs, $memo);
    }

    /**
     * Semua jurnal (otomatis + manual) sampai tanggal $to (termasuk), terurut tanggal → jenis → nomor.
     * @return array<int,array{key:string,date:string,code:?string,desc:string,src:string,ref:?string,id:int,lines:array}>
     */
    public static function entries(?string $to = null): array
    {
        return self::build($to)['entries'];
    }

    /**
     * Catatan yang BELUM dijurnal karena rekening / kategorinya belum punya akun.
     * @return array<int,array{date:string,code:?string,desc:string,src:string,ref:?string,id:int,in:string,out:string,missing:array}>
     */
    public static function pending(?string $from = null, ?string $to = null): array
    {
        $rows = self::build($to)['pending'];
        return $from === null ? $rows : array_values(array_filter($rows, static fn($p) => $p['date'] >= $from));
    }

    /**
     * Daftar Jurnal Umum tersaring (halaman & cetak): periode, sumber, kata kunci.
     * @return array{rows:array,debit:string,credit:string,pending:array{n:int,in:string,out:string}}
     */
    public static function listing(string $from, string $to, string $src, string $q): array
    {
        $built = self::build($to);
        $coa = self::coa();
        $rows = [];
        $td = '0.00';
        $tc = '0.00';
        $q = mb_strtolower($q);
        foreach ($built['entries'] as $e) {
            if ($e['date'] < $from || ($src !== '' && $e['src'] !== $src)) {
                continue;
            }
            if ($q !== '') {
                $hay = mb_strtolower($e['desc'] . ' ' . $e['code']);
                foreach ($e['lines'] as $l) {
                    $hay .= ' ' . mb_strtolower(($coa[$l['coa']]['code'] ?? '') . ' ' . ($coa[$l['coa']]['name'] ?? '') . ' ' . ($l['memo'] ?? '') . ' ' . ($l['code'] ?? ''));
                }
                if (mb_strpos($hay, $q) === false) {
                    continue;
                }
            }
            $rows[] = $e;
            foreach ($e['lines'] as $l) {
                $td = bcadd($td, $l['d'], 2);
                $tc = bcadd($tc, $l['c'], 2);
            }
        }
        $pending = array_filter($built['pending'], static fn($p) => $p['date'] >= $from);
        return ['rows' => $rows, 'debit' => $td, 'credit' => $tc, 'pending' => self::pendingSum($pending)];
    }

    /** @return array{n:int,in:string,out:string} */
    public static function pendingSum(array $pending): array
    {
        $in = '0.00';
        $out = '0.00';
        foreach ($pending as $p) {
            $in = bcadd($in, $p['in'], 2);
            $out = bcadd($out, $p['out'], 2);
        }
        return ['n' => count($pending), 'in' => $in, 'out' => $out];
    }

    /** @return array{entries:array,pending:array} */
    public static function build(?string $to = null): array
    {
        $coa = self::coa();
        $out = [];
        $pending = [];
        // catatan lengkap masuk jurnal; yang ada barisnya tanpa akun masuk antrean (utuh, tidak pernah dijurnal separuh)
        $add = static function (array $entry, string $in, string $outAmt) use (&$out, &$pending): void {
            $missing = [];
            foreach ($entry['lines'] as $l) {
                if ($l['coa'] === 0 && $l['missing'] !== null) {
                    // baris rekening: debit = uang masuk; baris lawan (kategori): kredit = uang masuk
                    $acc = $l['missing']['t'] === 'acc';
                    $missing[] = $l['missing'] + ['in' => $acc ? $l['d'] : $l['c'], 'out' => $acc ? $l['c'] : $l['d']];
                }
            }
            if (!$missing) {
                $out[] = $entry;
                return;
            }
            unset($entry['lines']);
            $pending[] = $entry + ['in' => $in, 'out' => $outAmt, 'missing' => $missing];
        };
        $accCoa = [];
        $accName = [];
        foreach (Db::all('SELECT id, name, coa_id, opening_balance, opening_date, balance_mode FROM accounts') as $a) {
            $accCoa[(int) $a['id']] = ($a['coa_id'] !== null && isset($coa[(int) $a['coa_id']])) ? (int) $a['coa_id'] : 0;
            $accName[(int) $a['id']] = (string) $a['name'];
        }
        $bankLine = static function (int $accId, string $d, string $c, ?string $memo = null) use (&$accCoa, &$accName): array {
            $l = self::signed($accCoa[$accId] ?? 0, 'd', bcsub($d, $c, 2), $memo);   // nominal minus membalik sisinya
            if ($l['coa'] === 0) {
                $l['missing'] = ['t' => 'acc', 'id' => $accId, 'name' => $accName[$accId] ?? '?'];
            }
            return $l;
        };

        foreach (Db::all('SELECT id, name, opening_balance, opening_date, balance_mode FROM accounts') as $a) {
            if (bccomp((string) $a['opening_balance'], '0', 2) === 0 || ($to !== null && $a['opening_date'] > $to)) {
                continue;
            }
            $amt = (string) $a['opening_balance'];
            $eq = self::openingId();
            // aset: Debit rekening / Kredit saldo awal; pinjaman (kredit − debit): Debit saldo awal / Kredit rekening
            $asset = $a['balance_mode'] === 'asset';
            $bl = self::signed($accCoa[(int) $a['id']], $asset ? 'd' : 'c', $amt);
            if ($bl['coa'] === 0) {
                $bl['missing'] = ['t' => 'acc', 'id' => (int) $a['id'], 'name' => (string) $a['name']];
            }
            $add(['key' => 'O' . $a['id'], 'date' => $a['opening_date'], 'code' => null, 'desc' => 'Saldo awal ' . $a['name'], 'src' => 'saldo', 'ref' => null, 'id' => (int) $a['id'],
                'lines' => $asset ? [$bl, self::signed($eq, 'c', $amt)] : [self::signed($eq, 'd', $amt), $bl]], '0.00', '0.00');   // saldo awal bukan arus masuk/keluar
        }
        // saldo awal Kas Kecil
        $po = (string) Setting::get('petty_opening_balance', '0');
        $pd = Filters::date(Setting::get('petty_opening_date', ''));
        if ($pd !== null && bccomp($po, '0', 2) !== 0 && ($to === null || $pd <= $to)) {
            $out[] = ['key' => 'OK', 'date' => $pd, 'code' => null, 'desc' => 'Saldo awal Kas Kecil', 'src' => 'saldo', 'ref' => '/petty-cash', 'id' => 0,
                'lines' => [self::signed(self::pettyId(), 'd', $po), self::signed(self::openingId(), 'c', $po)]];
        }
        $catCoa = [];
        $catName = [];
        foreach (Db::all('SELECT id, name, coa_id FROM categories') as $c) {
            $catCoa[(int) $c['id']] = ($c['coa_id'] !== null && isset($coa[(int) $c['coa_id']])) ? (int) $c['coa_id'] : 0;
            $catName[(int) $c['id']] = (string) $c['name'];
        }
        // baris lawan menurut kategori; sisi ('d'|'c') dan nominal bertanda seperti signed()
        $catLine = static function ($catId, string $side, string $amt, ?string $memo = null) use (&$catCoa, &$catName): array {
            $id = $catId !== null ? (int) $catId : 0;
            $l = self::signed($catCoa[$id] ?? 0, $side, $amt, $memo);
            if ($l['coa'] === 0) {
                $l['missing'] = ['t' => 'cat', 'id' => isset($catName[$id]) ? $id : 0, 'name' => $catName[$id] ?? 'Tanpa kategori'];
            }
            return $l;
        };

        // Transaksi bank (tidak termasuk yang dibatalkan)
        $w = $to !== null ? ' AND t.tx_date <= ?' : '';
        $p = $to !== null ? [$to] : [];
        $items = [];
        foreach (Db::all('SELECT i.transaction_id, i.description, i.category_id, i.amount FROM transaction_items i JOIN transactions t ON t.id = i.transaction_id WHERE t.voided_at IS NULL' . $w . ' ORDER BY i.transaction_id, i.line_no', $p) as $i) {
            $items[(int) $i['transaction_id']][] = $i;
        }
        $txs = Db::all('SELECT t.id, t.tx_date, t.voucher_code, t.description, t.debit, t.credit, t.account_id, t.category_id, t.mirror_of, t.counterparty FROM transactions t WHERE t.voided_at IS NULL' . $w . ' ORDER BY t.tx_date, t.id', $p);
        $byId = [];
        foreach ($txs as $t) {
            $byId[(int) $t['id']] = $t;
        }
        // id transaksi asal => mutasi lawannya; digabung hanya bila nominalnya benar-benar berpasangan
        $mirrors = [];
        $merged = [];
        foreach ($txs as $t) {
            $o = $t['mirror_of'] !== null ? ($byId[(int) $t['mirror_of']] ?? null) : null;
            if ($o !== null && !isset($mirrors[(int) $o['id']]) && bccomp((string) $o['debit'], (string) $t['credit'], 2) === 0 && bccomp((string) $o['credit'], (string) $t['debit'], 2) === 0) {
                $mirrors[(int) $o['id']] = $t;
                $merged[(int) $t['id']] = true;
            }
        }
        $petty = self::pettyId();
        foreach ($txs as $t) {
            if (isset($merged[(int) $t['id']])) {
                continue;   // dijurnal bersama transaksi asalnya
            }
            $acc = (int) $t['account_id'];
            $deb = (string) $t['debit'];
            $cre = (string) $t['credit'];
            $in = bccomp($deb, '0', 2) !== 0;
            $outv = bccomp($cre, '0', 2) !== 0;
            $lines = [];
            if ($in) {
                $lines[] = $bankLine($acc, $deb, '0.00');
            }
            if ($outv) {
                $lines[] = $bankLine($acc, '0.00', $cre);
            }
            if ($m = $mirrors[(int) $t['id']] ?? null) {
                // transfer antar rekening internal: lawannya adalah rekening penerima, bukan kategori
                $mm = 'Mutasi lawan ' . ($m['voucher_code'] ?: '#' . $m['id']);
                foreach ([[(string) $m['debit'], '0.00'], ['0.00', (string) $m['credit']]] as [$md, $mc]) {
                    if (bccomp($md, '0', 2) !== 0 || bccomp($mc, '0', 2) !== 0) {
                        $ml = $bankLine((int) $m['account_id'], $md, $mc, $mm);
                        $ml['code'] = $m['voucher_code'];
                        $ml['mirror'] = true;   // memonya hanya "Mutasi lawan …": Buku Besar tetap memakai keterangan transaksi asal
                        $lines[] = $ml;
                    }
                }
            } else {
                // Pihak "Kas Kecil" = dananya masuk buku Kas Kecil, apa pun kategorinya: lawannya akun Kas Kecil
                $contra = strcasecmp(trim((string) $t['counterparty']), PettyCashService::BANK_CATEGORY) === 0
                    ? static fn($catId, string $side, string $amt, ?string $memo = null): array => self::signed($petty, $side, $amt, $memo)
                    : $catLine;
                $its = $items[(int) $t['id']] ?? [];
                $sum = '0.00';
                foreach ($its as $i) {
                    $sum = bcadd($sum, (string) $i['amount'], 2);
                }
                $net = bcsub($deb, $cre, 2);   // >0 masuk bersih, <0 keluar bersih
                if ($its && ($in xor $outv) && bccomp(ltrim($sum, '-'), ltrim($net, '-'), 2) === 0) {
                    foreach ($its as $i) {
                        $lines[] = $contra($i['category_id'] ?? $t['category_id'], $in ? 'c' : 'd', (string) $i['amount'], (string) $i['description']);
                    }
                } else {
                    // data lama/impor atau nilai masuk & keluar sekaligus: satu baris lawan untuk selisih tiap sisi
                    if ($in) {
                        $lines[] = $contra($t['category_id'], 'c', $deb, (string) $t['description']);
                    }
                    if ($outv) {
                        $lines[] = $contra($t['category_id'], 'd', $cre, (string) $t['description']);
                    }
                }
            }
            if (!$lines) {
                continue;
            }
            $add(['key' => 'T' . $t['id'], 'date' => $t['tx_date'], 'code' => $t['voucher_code'], 'desc' => (string) $t['description'], 'src' => 'transaksi', 'ref' => '/transactions/' . $t['id'], 'id' => (int) $t['id'], 'lines' => $lines], $deb, $cre);
        }

        // Kas Kecil (dana dari bank, termasuk isi ulang lama, sudah dijurnal oleh transaksi banknya)
        $pItems = [];   // baris uraian per catatan (kategori per baris)
        foreach (Db::all("SELECT i.entry_id, i.description, i.category_id, i.amount FROM petty_cash_items i JOIN petty_cash_entries e ON e.id = i.entry_id WHERE e.voided_at IS NULL AND e.kind <> 'topup'" . ($to !== null ? ' AND e.entry_date <= ?' : '') . ' ORDER BY i.entry_id, i.line_no', $p) as $i) {
            $pItems[(int) $i['entry_id']][] = $i;
        }
        foreach (Db::all("SELECT id, entry_date, kind, voucher_code, description, category_id, amount FROM petty_cash_entries WHERE voided_at IS NULL AND kind <> 'topup'" . ($to !== null ? ' AND entry_date <= ?' : '') . ' ORDER BY entry_date, id', $p) as $e) {
            $amt = (string) $e['amount'];
            $exp = $e['kind'] === 'expense';
            $its = $pItems[(int) $e['id']] ?? [];
            $sum = '0.00';
            foreach ($its as $i) {
                $sum = bcadd($sum, (string) $i['amount'], 2);
            }
            if ($its && bccomp($sum, $amt, 2) === 0) {
                // satu baris lawan per uraian (kategori masing-masing); nominal negatif (potongan) membalik sisinya
                $lines = [];
                foreach ($its as $i) {
                    $lines[] = $catLine($i['category_id'] ?? $e['category_id'], $exp ? 'd' : 'c', (string) $i['amount'], (string) $i['description']);
                }
            } else {
                $lines = [$catLine($e['category_id'], $exp ? 'd' : 'c', $amt, (string) $e['description'])];
            }
            $lines = $exp ? [...$lines, self::signed($petty, 'c', $amt)] : [self::signed($petty, 'd', $amt), ...$lines];
            $add(['key' => 'K' . $e['id'], 'date' => $e['entry_date'], 'code' => $e['voucher_code'], 'desc' => (string) $e['description'], 'src' => 'kaskecil', 'ref' => '/petty-cash/' . $e['id'], 'id' => (int) $e['id'], 'lines' => $lines],
                $exp ? '0.00' : $amt, $exp ? $amt : '0.00');
        }

        // Jurnal manual
        $man = [];
        foreach (Db::all('SELECT l.entry_id, l.coa_id, l.debit, l.credit, l.memo FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE e.voided_at IS NULL' . ($to !== null ? ' AND e.entry_date <= ?' : '') . ' ORDER BY l.entry_id, l.line_no', $p) as $l) {
            $man[(int) $l['entry_id']][] = self::line((int) $l['coa_id'], (string) $l['debit'], (string) $l['credit'], $l['memo']);
        }
        foreach (Db::all('SELECT id, entry_date, voucher_code, description FROM journal_entries WHERE voided_at IS NULL' . ($to !== null ? ' AND entry_date <= ?' : '') . ' ORDER BY entry_date, id', $p) as $e) {
            if (!empty($man[(int) $e['id']])) {
                $out[] = ['key' => 'J' . $e['id'], 'date' => $e['entry_date'], 'code' => $e['voucher_code'], 'desc' => (string) $e['description'], 'src' => 'manual', 'ref' => '/journal/' . $e['id'], 'id' => (int) $e['id'], 'lines' => $man[(int) $e['id']]];
            }
        }

        $rank = ['saldo' => 0, 'transaksi' => 1, 'kaskecil' => 2, 'manual' => 3];
        $sort = static fn($a, $b) => [$a['date'], $rank[$a['src']], $a['id']] <=> [$b['date'], $rank[$b['src']], $b['id']];
        usort($out, $sort);
        usort($pending, $sort);
        return ['entries' => $out, 'pending' => $pending];
    }

    /**
     * Buku Besar satu akun: saldo awal (sebelum $from), mutasi per baris dalam periode dengan saldo berjalan, saldo akhir.
     * Keterangan tiap baris = uraian baris akun itu sendiri (uraian Transaksi / Kas Kecil, memo jurnal memorial), bukan gabungan seluruh
     * transaksi; baris rekening / kas (tanpa uraian sendiri) memakai keterangan transaksinya.
     * @return array{coa:array,opening:string,rows:array,debit:string,credit:string,closing:string,pending:array}
     */
    public static function ledger(int $coaId, string $from, string $to, ?array $built = null): array
    {
        $coa = self::coa()[$coaId] ?? null;
        if (!$coa) {
            throw new \RuntimeException('Akun tidak ditemukan.');
        }
        $nd = self::normalDebit($coa);
        $sign = static fn(string $d, string $c): string => $nd ? bcsub($d, $c, 2) : bcsub($c, $d, 2);
        $opening = '0.00';
        $rows = [];
        $run = null;
        $td = '0.00';
        $tc = '0.00';
        $built ??= self::build($to);
        $all = self::coa();
        foreach ($built['entries'] as $e) {
            foreach ($e['lines'] as $l) {
                if ($l['coa'] !== $coaId) {
                    continue;
                }
                if ($e['date'] < $from) {
                    $opening = bcadd($opening, $sign($l['d'], $l['c']), 2);
                    continue;
                }
                $run ??= $opening;
                $run = bcadd($run, $sign($l['d'], $l['c']), 2);
                $td = bcadd($td, $l['d'], 2);
                $tc = bcadd($tc, $l['c'], 2);
                $contra = [];
                foreach ($e['lines'] as $o) {
                    if ($o['coa'] !== $coaId && isset($all[$o['coa']])) {
                        $contra[$o['coa']] = $all[$o['coa']]['code'] . ' ' . $all[$o['coa']]['name'];
                    }
                }
                $own = empty($l['mirror']) ? trim((string) ($l['memo'] ?? '')) : '';
                $desc = $own !== '' ? $own : ($e['desc'] !== '' ? $e['desc'] : (string) ($l['memo'] ?? ''));
                $rows[] = ['contra' => count($contra) > 1 ? 'Beberapa akun' : (string) reset($contra), 'date' => $e['date'], 'code' => $l['code'] ?? $e['code'], 'desc' => $desc,'src' => $e['src'], 'ref' => $e['ref'], 'd' => $l['d'], 'c' => $l['c'], 'bal' => $run];
            }
        }
        return ['coa' => $coa, 'opening' => $opening, 'rows' => $rows, 'debit' => $td, 'credit' => $tc, 'closing' => $run ?? $opening, 'pending' => self::pendingSum($built['pending'])];
    }

    /**
     * Buku Besar untuk layar & cetak: satu akun bila $coaId > 0; bila 0, semua akun yang punya saldo awal atau mutasi (urut kode).
     * @return array<int,array>
     */
    public static function ledgers(int $coaId, string $from, string $to, ?array $built = null): array
    {
        $built ??= self::build($to);
        if ($coaId > 0) {
            return [self::ledger($coaId, $from, $to, $built)];
        }
        $out = [];
        foreach (array_keys(self::coa()) as $id) {
            $led = self::ledger((int) $id, $from, $to, $built);
            if ($led['rows'] || bccomp($led['opening'], '0', 2) !== 0) {
                $out[] = $led;
            }
        }
        return $out;
    }

    /**
     * Akun kas & bank: rekening perusahaan, Kas Kecil, dan akun berjenis "Kas & Bank" (kecuali Transit). Saldonya berasal dari menu
     * Transaksi / Kas Kecil, sehingga tidak boleh dipakai di Jurnal Memorial (jurnal non-kas).
     * @return array<int,bool> coa_id => true
     */
    public static function cashIds(): array
    {
        $ids = [self::pettyId() => true];
        foreach (Db::all('SELECT coa_id FROM accounts WHERE coa_id IS NOT NULL') as $a) {
            $ids[(int) $a['coa_id']] = true;
        }
        foreach (self::coa() as $id => $c) {
            if (($c['subgroup'] ?? '') === 'Kas & Bank' && $c['code'] !== self::TRANSIT) {
                $ids[$id] = true;
            }
        }
        return $ids;
    }

    /**
     * Daftar Jurnal Memorial (termasuk yang dibatalkan, agar dapat dibuka & dipulihkan). Total hanya menghitung yang aktif.
     * @param string $status '' = semua, 'aktif', 'batal'
     * @return array{rows:array,debit:string,credit:string,active:int}
     */
    public static function memorials(string $from, string $to, string $q = '', string $status = ''): array
    {
        $coa = self::coa();
        $where = 'e.entry_date BETWEEN ? AND ?' . ($status === 'aktif' ? ' AND e.voided_at IS NULL' : ($status === 'batal' ? ' AND e.voided_at IS NOT NULL' : ''));
        $rows = [];
        foreach (Db::all("SELECT e.id, e.entry_date, e.voucher_code, e.description, e.voided_at FROM journal_entries e WHERE $where ORDER BY e.entry_date, e.id", [$from, $to]) as $e) {
            $rows[(int) $e['id']] = $e + ['lines' => []];
        }
        foreach (Db::all("SELECT l.entry_id, l.coa_id, l.debit, l.credit, l.memo FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE $where ORDER BY l.entry_id, l.line_no", [$from, $to]) as $l) {
            if (isset($rows[(int) $l['entry_id']])) {
                $rows[(int) $l['entry_id']]['lines'][] = $l;
            }
        }
        $q = mb_strtolower($q);
        $td = '0.00';
        $tc = '0.00';
        $active = 0;
        foreach ($rows as $id => $e) {
            if ($q !== '') {
                $hay = mb_strtolower($e['voucher_code'] . ' ' . $e['description']);
                foreach ($e['lines'] as $l) {
                    $a = $coa[(int) $l['coa_id']] ?? [];
                    $hay .= ' ' . mb_strtolower(($a['code'] ?? '') . ' ' . ($a['name'] ?? '') . ' ' . $l['memo']);
                }
                if (mb_strpos($hay, $q) === false) {
                    unset($rows[$id]);
                    continue;
                }
            }
            if ($e['voided_at'] === null) {
                $active++;
                foreach ($e['lines'] as $l) {
                    $td = bcadd($td, (string) $l['debit'], 2);
                    $tc = bcadd($tc, (string) $l['credit'], 2);
                }
            }
        }
        return ['rows' => array_values($rows), 'debit' => $td, 'credit' => $tc, 'active' => $active];
    }

    /**
     * Neraca saldo periode: per akun saldo awal (sebelum $from), mutasi debit/kredit, saldo akhir (menurut saldo normal akun).
     * @return array{rows:array,sum:array<string,string>,balanced:bool,pending:array}
     */
    public static function trial(string $from, string $to): array
    {
        $acc = [];
        $built = self::build($to);
        foreach ($built['entries'] as $e) {
            foreach ($e['lines'] as $l) {
                $k = $l['coa'];
                $acc[$k] ??= ['od' => '0.00', 'oc' => '0.00', 'd' => '0.00', 'c' => '0.00'];
                if ($e['date'] < $from) {
                    $acc[$k]['od'] = bcadd($acc[$k]['od'], $l['d'], 2);
                    $acc[$k]['oc'] = bcadd($acc[$k]['oc'], $l['c'], 2);
                } else {
                    $acc[$k]['d'] = bcadd($acc[$k]['d'], $l['d'], 2);
                    $acc[$k]['c'] = bcadd($acc[$k]['c'], $l['c'], 2);
                }
            }
        }
        $rows = [];
        $sum = ['od' => '0.00', 'oc' => '0.00', 'd' => '0.00', 'c' => '0.00', 'ed' => '0.00', 'ec' => '0.00'];
        foreach (self::coa() as $id => $c) {
            if (!isset($acc[$id])) {
                continue;
            }
            $a = $acc[$id];
            // saldo dinyatakan sebagai pasangan (debit, kredit): selisih bersih ditaruh di sisi mana pun yang positif
            $open = bcsub($a['od'], $a['oc'], 2);
            $end = bcadd($open, bcsub($a['d'], $a['c'], 2), 2);
            $r = ['id' => $id, 'code' => $c['code'], 'name' => $c['name'], 'type' => $c['type'],
                'od' => bccomp($open, '0', 2) > 0 ? $open : '0.00', 'oc' => bccomp($open, '0', 2) < 0 ? ltrim($open, '-') : '0.00',
                'd' => $a['d'], 'c' => $a['c'],
                'ed' => bccomp($end, '0', 2) > 0 ? $end : '0.00', 'ec' => bccomp($end, '0', 2) < 0 ? ltrim($end, '-') : '0.00'];
            if (bccomp($r['od'], '0', 2) === 0 && bccomp($r['oc'], '0', 2) === 0 && bccomp($r['d'], '0', 2) === 0 && bccomp($r['c'], '0', 2) === 0) {
                continue;
            }
            foreach (['od', 'oc', 'd', 'c', 'ed', 'ec'] as $k) {
                $sum[$k] = bcadd($sum[$k], $r[$k], 2);
            }
            $rows[] = $r;
        }
        return ['rows' => $rows, 'sum' => $sum, 'balanced' => bccomp($sum['ed'], $sum['ec'], 2) === 0 && bccomp($sum['d'], $sum['c'], 2) === 0, 'pending' => self::pendingSum($built['pending'])];
    }

    /** Saldo akhir tiap akun sampai $to menurut saldo normalnya. @return array<int,string> coa_id => saldo */
    public static function balances(?string $to = null): array
    {
        $coa = self::coa();
        $out = [];
        foreach (self::entries($to) as $e) {
            foreach ($e['lines'] as $l) {
                $id = $l['coa'];
                if (!isset($coa[$id])) {
                    continue;
                }
                $v = self::normalDebit($coa[$id]) ? bcsub($l['d'], $l['c'], 2) : bcsub($l['c'], $l['d'], 2);
                $out[$id] = bcadd($out[$id] ?? '0.00', $v, 2);
            }
        }
        return $out;
    }

    /** Akun bawaan untuk sebuah kategori, atau null bila harus diputuskan sendiri. */
    public static function defaultFor(string $name, string $kind): ?int
    {
        if ($name === PettyCashService::TOPUP_CATEGORY) {
            return self::pettyId();
        }
        $code = self::NAME_DEFAULT[mb_strtolower(trim($name))] ?? ($kind === 'transfer' ? self::TRANSIT : null);
        return $code === null ? null : self::findByCode($code);
    }

    /** Kode 6 digit berikutnya untuk akun rekening: 111100, 111200, … (bank) / 212100, 212200, … (pinjaman). */
    private static function nextBankCode(bool $asset): string
    {
        $prefix = $asset ? '111' : '212';
        $used = array_flip(array_map('strval', array_column(self::coa(), 'code')));
        foreach ([...range(100, 900, 100), ...range(901, 999)] as $n) {
            if (!isset($used[$prefix . $n])) {
                return $prefix . $n;
            }
        }
        throw new \RuntimeException('Kode akun rekening sudah habis.');
    }

    /**
     * Terapkan pemetaan bawaan: kategori yang jelas (NAME_DEFAULT / jenis transfer) → akunnya; rekening tanpa akun → dibuatkan akun sendiri.
     * Kategori lain dibiarkan kosong. Pemetaan yang sudah diisi tidak diubah. @return array{categories:int,accounts:int,skipped:int}
     */
    public static function applyDefaults(): array
    {
        $nc = 0;
        $na = 0;
        $skip = 0;
        Db::tx(function () use (&$nc, &$na, &$skip) {
            self::flush();
            foreach (Db::all('SELECT id, name, kind FROM categories WHERE coa_id IS NULL') as $c) {
                $target = self::defaultFor((string) $c['name'], (string) $c['kind']);
                if ($target === null) {
                    $skip++;
                    continue;
                }
                Db::q('UPDATE categories SET coa_id = ? WHERE id = ?', [$target, (int) $c['id']]);
                $nc++;
            }
            foreach (Db::all('SELECT id, name, balance_mode FROM accounts WHERE coa_id IS NULL ORDER BY sort_order, id') as $a) {
                $asset = $a['balance_mode'] === 'asset';
                $id = Db::insert('coa_accounts', ['code' => self::nextBankCode($asset), 'name' => mb_substr(($asset ? 'Bank — ' : 'Pinjaman — ') . $a['name'], 0, 160),
                    'type' => $asset ? 'asset' : 'liability', 'subgroup' => $asset ? 'Kas & Bank' : 'Hutang Bank', 'normal_balance' => $asset ? 'D' : 'K']);
                Db::q('UPDATE accounts SET coa_id = ? WHERE id = ?', [$id, (int) $a['id']]);
                self::flush();
                $na++;
            }
            if ($nc || $na) {
                Audit::log('coa_defaults', 'coa', null, "Pemetaan bawaan Jurnal diterapkan: $nc kategori, $na rekening");
            }
        });
        return ['categories' => $nc, 'accounts' => $na, 'skipped' => $skip];
    }

    /** Kode jurnal memorial berikutnya ("JM yy/bb/nnn"), di bawah kunci. */
    public static function newManualCode(string $date): string
    {
        return VoucherCode::next('journal_entries', 'JM', $date);
    }
}
