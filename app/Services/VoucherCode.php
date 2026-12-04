<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Kode bukti otomatis: "<AWALAN> <YY>/<BB>/<NNN>" — mis. "BK 26/12/016" = bukti bank keluar ke-16 pada Desember 2026.
 *  - AWALAN: per rekening & arah (accounts.voucher_prefix_in / _out; kosong → BM untuk masuk, BK untuk keluar);
 *    Kas Kecil memakai KK (keluar) dan KM (masuk); Jurnal manual memakai JU.
 *  - YY = tahun (2 digit), BB = bulan tanggal transaksi, NNN = nomor urut berikutnya untuk awalan yang sama pada bulan & tahun
 *    yang sama (kode yang sudah ada ikut dihitung, termasuk milik transaksi yang dibatalkan, sehingga nomor tidak dipakai ulang).
 * Penetapan nomor dilakukan di bawah kunci database (GET_LOCK) agar dua pengguna yang menyimpan bersamaan tidak mendapat nomor yang sama.
 */
final class VoucherCode
{
    public const DEFAULT_IN = 'BM';
    public const DEFAULT_OUT = 'BK';

    /** Tabel yang boleh dihitung nomornya (nama tabel tidak pernah berasal dari input pengguna). */
    private const TABLES = ['transactions' => 'tx_date', 'petty_cash_entries' => 'entry_date', 'journal_entries' => 'entry_date'];

    /** Awalan huruf yang aman dicetak: huruf/angka besar, maks. 10 karakter. */
    public static function cleanPrefix($raw): ?string
    {
        $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $raw));
        return $p === '' ? null : substr($p, 0, 10);
    }

    /** Awalan untuk rekening bank & arah ('in' | 'out'). */
    public static function prefixFor(?array $account, string $dir): string
    {
        $k = $dir === 'in' ? 'voucher_prefix_in' : 'voucher_prefix_out';
        return self::cleanPrefix($account[$k] ?? '') ?? ($dir === 'in' ? self::DEFAULT_IN : self::DEFAULT_OUT);
    }

    /** Ambil kunci penomoran untuk satu tabel; kembalikan nama kunci (atau null bila gagal setelah menunggu 8 detik). */
    public static function lock(string $table): ?string
    {
        $name = 'cf_vc_' . $table;
        return (int) Db::val('SELECT GET_LOCK(?, 8)', [$name]) === 1 ? $name : null;
    }

    public static function unlock(?string $name): void
    {
        if ($name !== null) {
            Db::q('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    /** Kode berikutnya untuk $prefix pada bulan $date (Y-m-d). Panggil di bawah lock() agar aman dari tabrakan. */
    public static function next(string $table, string $prefix, string $date): string
    {
        $col = self::TABLES[$table] ?? null;
        if ($col === null) {
            throw new \InvalidArgumentException('Tabel tidak dikenal untuk kode bukti.');
        }
        $ts = strtotime($date) ?: time();
        $from = date('Y-m-01', $ts);
        $to = date('Y-m-t', $ts);
        $ym = date('y/m', $ts);
        $max = 0;
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . ' ' . $ym . '/%';
        foreach (Db::all("SELECT voucher_code FROM `$table` WHERE `$col` BETWEEN ? AND ? AND voucher_code LIKE ?", [$from, $to, $like]) as $r) {
            if (preg_match('/^' . preg_quote($prefix, '/') . ' ' . preg_quote($ym, '/') . '\/(\d+)$/', trim((string) $r['voucher_code']), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        return self::format($prefix, $date, $max + 1);
    }

    /** Rakit kode dari awalan, bulan pada $date, dan nomor urut: mis. ("BK", 2026-12-03, 10) → "BK 26/12/010". */
    public static function format(string $prefix, string $date, int $n): string
    {
        return $prefix . ' ' . date('y/m', strtotime($date) ?: time()) . '/' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    /** Pratinjau (tanpa kunci) untuk formulir: kode yang kemungkinan besar akan dipakai. */
    public static function preview(string $table, string $prefix, string $date): string
    {
        return self::next($table, $prefix, $date);
    }
}
