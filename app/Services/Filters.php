<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Request;

/** Membaca & memvalidasi filter dari query string (semua nilai divalidasi sebelum dipakai di SQL terikat). */
final class Filters
{
    public const TUTUP_KEY = 'tutup_bulan';

    /** Status "Tutup bulan" (disimpan di app_settings, bukan cookie per-browser): saklar GLOBAL yang hanya diubah Super Admin. */
    public static function tutupAktif(): bool
    {
        return \App\Models\Setting::get(self::TUTUP_KEY, '0') === '1';
    }

    /** Apakah penutupan berlaku untuk pengguna saat ini: semua akun KECUALI Super Admin (Viewer, Accounting, dst. ikut tertutup). */
    public static function tutupBerlaku(): bool
    {
        return self::tutupAktif() && !is_admin();
    }

    /** Periode yang dipaksakan Tutup bulan: tanggal 1 bulan berjalan s.d. hari ini (zona waktu aplikasi). @return array{0:string,1:string} */
    public static function tutupPeriode(): array
    {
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
        if ($lock) {
            [$from, $to] = self::tutupPeriode();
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
            'q' => $q, 'flagged' => $r->str('flagged') === '1', 'tutup' => $tutup, 'tutupLock' => $lock,
            'status' => in_array($r->str('status'), ['komplit', 'belum'], true) ? $r->str('status') : '',   // status data: komplit | belum (belum komplit)
        ];
    }
}
