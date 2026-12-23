<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Request;

/** Membaca & memvalidasi filter dari query string (semua nilai divalidasi sebelum dipakai di SQL terikat). */
final class Filters
{
    public const TUTUP_KEY = 'tutup_bulan';
    /** Saklar Tutup bulan khusus menu Proyeksi (terpisah dari Transaksi/Kas Kecil/Jurnal, seperti cookie terpisah per menu di Cashflow MRB). */
    public const TUTUP_PROYEKSI_KEY = 'tutup_proyeksi';
    /** "Tutup bulan" Piutang Proyek (seperti Piutang Usaha Cashflow MRB): cookie di browser Super Admin, bulan terpilih "YYYY-MM,YYYY-MM,...". */
    public const TUTUP_PIUTANG_COOKIE = 'cf_tutup_piutang_hme';

    /** @return string[]|null bulan yang ditutup menurut cookie, urut naik; null bila tidak aktif / isinya tidak sah. */
    public static function tutupMonths(string $cookie): ?array
    {
        $v = (string) ($_COOKIE[$cookie] ?? '');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])(,\d{4}-(0[1-9]|1[0-2])){0,59}$/', $v)) {
            return null;
        }
        $m = array_values(array_unique(explode(',', $v)));
        sort($m);
        return $m;
    }

    /** Nilai mentah "Tutup bulan" di app_settings: '0'/'' = mati; 'YYYY-MM-DD..YYYY-MM-DD' = rentang pilihan Super Admin; '1' = nilai lama (bulan berjalan s.d. hari ini). */
    private static function tutupNilai(string $key = self::TUTUP_KEY): string
    {
        return (string) \App\Models\Setting::get($key, '0');
    }

    /** Status "Tutup bulan" (disimpan di app_settings, bukan cookie per-browser): saklar GLOBAL yang hanya diubah Super Admin. */
    public static function tutupAktif(string $key = self::TUTUP_KEY): bool
    {
        $v = self::tutupNilai($key);
        return $v !== '' && $v !== '0';
    }

    /** Rentang tanggal untuk disimpan: "YYYY-MM-DD..YYYY-MM-DD" (urut naik), atau null bila salah satu tanggal tidak sah. */
    public static function tutupSusun(?string $from, ?string $to): ?string
    {
        $a = self::date($from);
        $b = self::date($to);
        if ($a === null || $b === null) {
            return null;
        }
        return $a <= $b ? $a . '..' . $b : $b . '..' . $a;
    }

    /** Apakah penutupan berlaku untuk pengguna saat ini: semua akun KECUALI Super Admin (Viewer, Accounting, dst. ikut tertutup). */
    public static function tutupBerlaku(string $key = self::TUTUP_KEY): bool
    {
        return self::tutupAktif($key) && !is_admin();
    }

    /** Periode yang dipaksakan Tutup bulan: rentang yang dipilih Super Admin; bila nilai lama ('1'), tanggal 1 bulan berjalan s.d. hari ini. @return array{0:string,1:string} */
    public static function tutupPeriode(string $key = self::TUTUP_KEY): array
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2})$/', self::tutupNilai($key), $m)) {
            $a = self::date($m[1]);
            $b = self::date($m[2]);
            if ($a !== null && $b !== null) {
                return $a <= $b ? [$a, $b] : [$b, $a];
            }
        }
        return [date('Y-m-01'), date('Y-m-d')];
    }

    public static function date(?string $v): ?string
    {
        $v = trim((string) $v);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $v;
    }

    /** Periode bawaan: tahun dari transaksi terakhir (atau tahun berjalan bila belum ada data). */
    public static function defaultPeriod(): array
    {
        $last = LedgerService::lastTxDate();
        $y = $last ? (int) substr($last, 0, 4) : (int) date('Y');
        return [sprintf('%04d-01-01', $y), sprintf('%04d-12-31', $y)];
    }

    public static function dashboard(Request $r): array
    {
        [$df, $dt] = self::defaultPeriod();
        $all = $r->str('period') === 'all';
        $from = $all ? null : (self::date($r->str('from')) ?? $df);
        $to = $all ? null : (self::date($r->str('to')) ?? $dt);
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $acc = $r->int('account');
        return ['from' => $from, 'to' => $to, 'account' => $acc > 0 ? $acc : null, 'period' => $all ? 'all' : ''];
    }

    public static function transactions(Request $r): array
    {
        $from = self::date($r->str('from'));
        $to = self::date($r->str('to'));
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        // "Tutup bulan": pengaturan GLOBAL (app_settings.tutup_bulan), hanya Super Admin yang dapat mengubahnya lewat kotak centang di daftar
        // Transaksi. Bila aktif, semua akun KECUALI Super Admin (Viewer, Accounting) dipaksa melihat periode tanggal 1 bulan berjalan s.d. hari ini.
        // Super Admin tidak dibatasi (kotak centangnya tetap tampil sesuai status global).
        $tutup = self::tutupAktif();
        $lock = self::tutupBerlaku();
        [$tFrom, $tTo] = $tutup ? self::tutupPeriode() : [null, null];
        if ($lock) {
            [$from, $to] = [$tFrom, $tTo];
        }
        $dir = $r->str('dir');
        $kind = $r->str('kind');
        $q = mb_substr($r->str('q'), 0, 100);
        return [
            'from' => $from, 'to' => $to,
            'account' => $r->int('account') ?: null, 'category' => $r->int('category') ?: null, 'project' => $r->int('project') ?: null,
            'dir' => in_array($dir, ['in', 'out'], true) ? $dir : '',
            'kind' => in_array($kind, ['pendapatan', 'biaya', 'pajak', 'pembiayaan', 'transfer', 'lainnya'], true) ? $kind : '',
            'party' => mb_substr(trim($r->str('party')), 0, 190),
            'q' => $q, 'flagged' => $r->str('flagged') === '1', 'tutup' => $tutup, 'tutupLock' => $lock, 'tutup_from' => $tFrom, 'tutup_to' => $tTo,
            'status' => in_array($r->str('status'), ['komplit', 'belum'], true) ? $r->str('status') : '',   // status data: komplit | belum (belum komplit)
        ];
    }
}
