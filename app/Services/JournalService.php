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
 * Akun rekening = accounts.coa_id, akun kategori = categories.coa_id; yang belum dipetakan jatuh ke akun sementara 9-9999 "Belum Dipetakan"
 * (jurnal tetap seimbang, ditandai agar dilengkapi di Daftar Akun). Isi ulang Kas Kecil dijurnal lewat transaksi bank berkategori "Isi Kas Kecil"
 * yang dipetakan ke akun Kas Kecil, jadi tidak dijurnal dua kali.
 */
final class JournalService
{
    public const SUSPENSE = '9-9999';
    public const PETTY = '1-1100';
    public const OPENING = '3-9000';

    public const TYPES = ['asset' => 'Aset', 'liability' => 'Kewajiban', 'equity' => 'Ekuitas', 'revenue' => 'Pendapatan', 'expense' => 'Beban'];
    /** Pemetaan bawaan jenis kategori → kode akun lawan. */
    public const KIND_DEFAULT = ['pendapatan' => '4-1000', 'biaya' => '6-1000', 'pajak' => '6-2000', 'pembiayaan' => '2-2000', 'transfer' => '1-9000', 'lainnya' => '6-9000'];
    public const SRC_LABEL = ['transaksi' => 'Transaksi', 'kaskecil' => 'Kas Kecil', 'saldo' => 'Saldo awal', 'manual' => 'Manual'];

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

    public static function idByCode(string $code): int
    {
        foreach (self::coa() as $id => $r) {
            if ($r['code'] === $code) {
                return $id;
            }
        }
        // akun bawaan hilang (mis. terhapus manual): buat ulang agar jurnal tidak pecah
        $name = ['1-1100' => 'Kas Kecil', '3-9000' => 'Saldo Awal', '9-9999' => 'Belum Dipetakan (akun sementara)'][$code] ?? $code;
        $type = $code === '3-9000' ? 'equity' : 'asset';
        $id = Db::insert('coa_accounts', ['code' => $code, 'name' => $name, 'type' => $type, 'is_system' => 1]);
        self::flush();
        return $id;
    }

    public static function suspenseId(): int
    {
        return self::idByCode(self::SUSPENSE);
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

    /** Saldo normal akun: true = debit (aset, beban), false = kredit. */
    public static function normalDebit(string $type): bool
    {
        return in_array($type, ['asset', 'expense'], true);
    }

    private static function line(int $coa, string $d, string $c, ?string $memo = null): array
    {
        return ['coa' => $coa, 'd' => $d, 'c' => $c, 'memo' => $memo, 'unmapped' => $coa === self::suspenseId()];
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
        $sus = self::suspenseId();
        $out = [];
        $accCoa = [];
        foreach (Db::all('SELECT id, name, coa_id, opening_balance, opening_date, balance_mode FROM accounts') as $a) {
            $accCoa[(int) $a['id']] = ($a['coa_id'] !== null && isset(self::coa()[(int) $a['coa_id']])) ? (int) $a['coa_id'] : $sus;
            if (bccomp((string) $a['opening_balance'], '0', 2) !== 0 && ($to === null || $a['opening_date'] <= $to)) {
                $amt = (string) $a['opening_balance'];
                $bank = $accCoa[(int) $a['id']];
                $eq = self::openingId();
                // aset: Debit rekening / Kredit saldo awal; pinjaman (kredit − debit): Debit saldo awal / Kredit rekening
                $lines = $a['balance_mode'] === 'asset'
                    ? [self::signed($bank, 'd', $amt), self::signed($eq, 'c', $amt)]
                    : [self::signed($eq, 'd', $amt), self::signed($bank, 'c', $amt)];
                $out[] = ['key' => 'O' . $a['id'], 'date' => $a['opening_date'], 'code' => null, 'desc' => 'Saldo awal ' . $a['name'], 'src' => 'saldo', 'ref' => null, 'id' => (int) $a['id'], 'lines' => $lines];
            }
        }
        // saldo awal Kas Kecil
        $po = (string) Setting::get('petty_opening_balance', '0');
        $pd = Filters::date(Setting::get('petty_opening_date', ''));
        if ($pd !== null && bccomp($po, '0', 2) !== 0 && ($to === null || $pd <= $to)) {
            $out[] = ['key' => 'OK', 'date' => $pd, 'code' => null, 'desc' => 'Saldo awal Kas Kecil', 'src' => 'saldo', 'ref' => '/petty-cash', 'id' => 0,
                'lines' => [self::signed(self::pettyId(), 'd', $po), self::signed(self::openingId(), 'c', $po)]];
        }
        $catCoa = [];
        foreach (Db::all('SELECT id, coa_id FROM categories') as $c) {
            $catCoa[(int) $c['id']] = ($c['coa_id'] !== null && isset(self::coa()[(int) $c['coa_id']])) ? (int) $c['coa_id'] : $sus;
        }
        $cat = static fn($id) => $id !== null && isset($catCoa[(int) $id]) ? $catCoa[(int) $id] : $sus;

        // Transaksi bank (tidak termasuk yang dibatalkan)
        $w = $to !== null ? ' AND t.tx_date <= ?' : '';
        $p = $to !== null ? [$to] : [];
        $items = [];
        foreach (Db::all('SELECT i.transaction_id, i.description, i.category_id, i.amount FROM transaction_items i JOIN transactions t ON t.id = i.transaction_id WHERE t.voided_at IS NULL' . $w . ' ORDER BY i.transaction_id, i.line_no', $p) as $i) {
            $items[(int) $i['transaction_id']][] = $i;
        }
        foreach (Db::all('SELECT t.id, t.tx_date, t.voucher_code, t.description, t.debit, t.credit, t.account_id, t.category_id FROM transactions t WHERE t.voided_at IS NULL' . $w . ' ORDER BY t.tx_date, t.id', $p) as $t) {
            $bank = $accCoa[(int) $t['account_id']] ?? $sus;
            $deb = (string) $t['debit'];
            $cre = (string) $t['credit'];
            $in = bccomp($deb, '0', 2) !== 0;
            $outv = bccomp($cre, '0', 2) !== 0;
            $lines = [];
            if ($in) {
                $lines[] = self::line($bank, $deb, '0.00');
            }
            if ($outv) {
                $lines[] = self::line($bank, '0.00', $cre);
            }
            $its = $items[(int) $t['id']] ?? [];
            $sum = '0.00';
            foreach ($its as $i) {
                $sum = bcadd($sum, (string) $i['amount'], 2);
            }
            $net = bcsub($deb, $cre, 2);   // >0 masuk bersih, <0 keluar bersih
            if ($its && ($in xor $outv) && bccomp(ltrim($sum, '-'), ltrim($net, '-'), 2) === 0) {
                foreach ($its as $i) {
                    $lines[] = self::signed($cat($i['category_id'] ?? $t['category_id']), $in ? 'c' : 'd', (string) $i['amount'], (string) $i['description']);
                }
            } else {
                // data lama/impor atau nilai masuk & keluar sekaligus: satu baris lawan untuk selisih tiap sisi
                $cc = $cat($t['category_id']);
                if ($in) {
                    $lines[] = self::line($cc, '0.00', $deb, (string) $t['description']);
                }
                if ($outv) {
                    $lines[] = self::line($cc, $cre, '0.00', (string) $t['description']);
                }
            }
            if (!$lines) {
                continue;
            }
            $out[] = ['key' => 'T' . $t['id'], 'date' => $t['tx_date'], 'code' => $t['voucher_code'], 'desc' => (string) $t['description'], 'src' => 'transaksi', 'ref' => '/transactions/' . $t['id'], 'id' => (int) $t['id'], 'lines' => $lines];
        }

        // Kas Kecil (isi ulang sudah dijurnal oleh transaksi banknya)
        $petty = self::pettyId();
        $pItems = [];   // baris uraian per catatan (kategori per baris)
        foreach (Db::all("SELECT i.entry_id, i.description, i.category_id, i.amount FROM petty_cash_items i JOIN petty_cash_entries e ON e.id = i.entry_id WHERE e.voided_at IS NULL AND e.kind <> 'topup'" . ($to !== null ? ' AND e.entry_date <= ?' : '') . ' ORDER BY i.entry_id, i.line_no', $p) as $i) {
            $pItems[(int) $i['entry_id']][] = $i;
        }
        foreach (Db::all("SELECT id, entry_date, kind, voucher_code, description, category_id, amount FROM petty_cash_entries WHERE voided_at IS NULL AND kind <> 'topup'" . ($to !== null ? ' AND entry_date <= ?' : '') . ' ORDER BY entry_date, id', $p) as $e) {
            $amt = (string) $e['amount'];
            $its = $pItems[(int) $e['id']] ?? [];
            $sum = '0.00';
            foreach ($its as $i) {
                $sum = bcadd($sum, (string) $i['amount'], 2);
            }
            if ($its && bccomp($sum, $amt, 2) === 0) {
                // satu baris lawan per uraian (kategori masing-masing); nominal negatif (potongan) membalik sisinya
                $lines = [];
                if ($e['kind'] !== 'expense') {
                    $lines[] = self::line($petty, $amt, '0.00');
                }
                foreach ($its as $i) {
                    $lines[] = self::signed($cat($i['category_id'] ?? $e['category_id']), $e['kind'] === 'expense' ? 'd' : 'c', (string) $i['amount'], (string) $i['description']);
                }
                if ($e['kind'] === 'expense') {
                    $lines[] = self::line($petty, '0.00', $amt);
                }
            } else {
                $lines = $e['kind'] === 'expense'
                    ? [self::line($cat($e['category_id']), $amt, '0.00', (string) $e['description']), self::line($petty, '0.00', $amt)]
                    : [self::line($petty, $amt, '0.00'), self::line($cat($e['category_id']), '0.00', $amt, (string) $e['description'])];
            }
            $out[] = ['key' => 'K' . $e['id'], 'date' => $e['entry_date'], 'code' => $e['voucher_code'], 'desc' => (string) $e['description'], 'src' => 'kaskecil', 'ref' => '/petty-cash/' . $e['id'], 'id' => (int) $e['id'], 'lines' => $lines];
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
        usort($out, static fn($a, $b) => [$a['date'], $rank[$a['src']], $a['id']] <=> [$b['date'], $rank[$b['src']], $b['id']]);
        return $out;
    }

    /** Jumlah baris jurnal yang jatuh ke akun sementara "Belum Dipetakan" pada kumpulan jurnal. */
    public static function unmappedCount(array $entries): int
    {
        $n = 0;
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                if ($l['unmapped']) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * Buku Besar satu akun: saldo awal (sebelum $from), mutasi per baris dalam periode dengan saldo berjalan, saldo akhir.
     * @return array{coa:array,opening:string,rows:array,debit:string,credit:string,closing:string}
     */
    public static function ledger(int $coaId, string $from, string $to): array
    {
        $coa = self::coa()[$coaId] ?? null;
        if (!$coa) {
            throw new \RuntimeException('Akun tidak ditemukan.');
        }
        $nd = self::normalDebit($coa['type']);
        $sign = static fn(string $d, string $c): string => $nd ? bcsub($d, $c, 2) : bcsub($c, $d, 2);
        $opening = '0.00';
        $rows = [];
        $run = null;
        $td = '0.00';
        $tc = '0.00';
        foreach (self::entries($to) as $e) {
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
                $rows[] = ['date' => $e['date'], 'code' => $e['code'], 'desc' => $e['desc'] !== '' ? $e['desc'] : (string) ($l['memo'] ?? ''), 'src' => $e['src'], 'ref' => $e['ref'], 'd' => $l['d'], 'c' => $l['c'], 'bal' => $run];
            }
        }
        return ['coa' => $coa, 'opening' => $opening, 'rows' => $rows, 'debit' => $td, 'credit' => $tc, 'closing' => $run ?? $opening];
    }

    /**
     * Neraca saldo periode: per akun saldo awal (sebelum $from), mutasi debit/kredit, saldo akhir (menurut saldo normal akun).
     * @return array{rows:array,sum:array<string,string>,balanced:bool,unmapped:int}
     */
    public static function trial(string $from, string $to): array
    {
        $acc = [];
        foreach (self::entries($to) as $e) {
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
        return ['rows' => $rows, 'sum' => $sum, 'balanced' => bccomp($sum['ed'], $sum['ec'], 2) === 0 && bccomp($sum['d'], $sum['c'], 2) === 0, 'unmapped' => isset($acc[self::suspenseId()]) ? 1 : 0];
    }

    /**
     * Terapkan pemetaan bawaan: kategori tanpa akun → akun menurut jenisnya; rekening tanpa akun → dibuatkan akun sendiri (aset / kewajiban).
     * Pemetaan yang sudah diisi tidak diubah. @return array{categories:int,accounts:int}
     */
    public static function applyDefaults(): array
    {
        $nc = 0;
        $na = 0;
        Db::tx(function () use (&$nc, &$na) {
            self::flush();
            $petty = self::pettyId();
            foreach (Db::all('SELECT id, name, kind FROM categories WHERE coa_id IS NULL') as $c) {
                $target = $c['name'] === PettyCashService::TOPUP_CATEGORY ? $petty : self::idByCode(self::KIND_DEFAULT[$c['kind']] ?? self::SUSPENSE);
                Db::q('UPDATE categories SET coa_id = ? WHERE id = ?', [$target, (int) $c['id']]);
                $nc++;
            }
            foreach (Db::all('SELECT id, code, name, balance_mode FROM accounts WHERE coa_id IS NULL') as $a) {
                $asset = $a['balance_mode'] === 'asset';
                $code = ($asset ? '1-2' : '2-3') . str_pad((string) $a['id'], 3, '0', STR_PAD_LEFT);
                $id = Db::val('SELECT id FROM coa_accounts WHERE code = ?', [$code]);
                if (!$id) {
                    $id = Db::insert('coa_accounts', ['code' => $code, 'name' => mb_substr(($asset ? 'Bank — ' : 'Pinjaman — ') . $a['name'], 0, 160), 'type' => $asset ? 'asset' : 'liability']);
                }
                Db::q('UPDATE accounts SET coa_id = ? WHERE id = ?', [(int) $id, (int) $a['id']]);
                $na++;
            }
            self::flush();
            if ($nc || $na) {
                Audit::log('coa_defaults', 'coa', null, "Pemetaan bawaan Jurnal diterapkan: $nc kategori, $na rekening");
            }
        });
        return ['categories' => $nc, 'accounts' => $na];
    }

    /** Kode jurnal manual berikutnya ("JU mm/nn"), di bawah kunci. */
    public static function newManualCode(string $date): string
    {
        return VoucherCode::next('journal_entries', 'JU', $date);
    }
}
