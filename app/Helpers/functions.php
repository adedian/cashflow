<?php
declare(strict_types=1);

use App\Core\Env;

function env(string $key, $default = null)
{
    return Env::get($key, $default);
}

/** Escape untuk HTML. */
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Label rekening pihak untuk tampilan/cetak: tanpa akhiran " a.n. <nama pemilik>" (nilai tersimpan tetap label lengkap). */
function cp_label($label): string
{
    $s = trim((string) ($label ?? ''));
    $t = trim((string) preg_replace('/\s+a\.n\.\s.*$/iu', '', $s));
    return $t !== '' ? $t : $s;
}

function base_path(): string
{
    return rtrim((string) env('APP_BASE', ''), '/');
}

function url(string $path = ''): string
{
    return base_path() . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = APP_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string) filemtime($file) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

/**
 * Format Rupiah dari string desimal (tidak memakai float).
 * Selalu 2 angka di belakang koma. Contoh: "1250000" -> "Rp 1.250.000,00"; "-14798.51" -> "-Rp 14.798,51".
 */
function money($value, bool $prefix = true): string
{
    if ($value === null || $value === '') {
        $value = '0';
    }
    $v = bcadd((string) $value, '0', 2);
    $neg = $v[0] === '-';
    if ($neg) {
        $v = substr($v, 1);
    }
    [$int, $dec] = explode('.', $v);
    $int = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $int);
    $out = $int . ',' . $dec;   // selalu 2 angka di belakang koma: 100.000 -> 100.000,00
    if ($neg && (float) $v == 0.0) {
        $neg = false;
    }
    return ($neg ? '-' : '') . ($prefix ? 'Rp ' : '') . $out;
}

function fmt_date(?string $date, string $format = 'd/m/Y'): string
{
    if (!$date) {
        return '-';
    }
    $ts = strtotime($date);
    return $ts ? date($format, $ts) : '-';
}

function month_name(int $m): string
{
    static $n = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $n[$m] ?? '';
}

/** Kelompokkan baris per bulan (kunci YYYY-MM dari kolom tanggal; tanpa tanggal = kunci ''). Urutan kemunculan dipertahankan. */
function group_by_month(array $rows, string $field): array
{
    $g = [];
    foreach ($rows as $r) {
        $d = (string) ($r[$field] ?? '');
        $g[preg_match('/^\d{4}-\d{2}/', $d) ? substr($d, 0, 7) : ''][] = $r;
    }
    return $g;
}

function month_label(string $ym): string
{
    return $ym === '' ? 'Tanpa tanggal' : month_name((int) substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4);
}

/** Validasi nominal desimal (maks 16 digit bulat, 2 desimal). Mengembalikan string normal atau null. */
function parse_amount($raw, bool $allowNegative = false): ?string
{
    $s = trim((string) $raw);
    if ($s === '') {
        return null;
    }
    $s = str_replace(['Rp', 'rp', ' '], '', $s);
    // format Indonesia 1.250.000,50 atau format biasa 1250000.50
    if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $s)) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (preg_match('/^-?\d+,\d{1,2}$/', $s)) {
        $s = str_replace(',', '.', $s);
    }
    $re = $allowNegative ? '/^-?\d{1,16}(\.\d{1,2})?$/' : '/^\d{1,16}(\.\d{1,2})?$/';
    if (!preg_match($re, $s)) {
        return null;
    }
    return bcadd($s, '0', 2);
}

/** Terbilang bilangan bulat (>= 0) dalam bahasa Indonesia, huruf kecil: 3600000 → "tiga juta enam ratus ribu". */
function terbilang_int(int $n): string
{
    static $s = ['nol', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    if ($n < 12) {
        return $s[$n];
    }
    if ($n < 20) {
        return $s[$n - 10] . ' belas';
    }
    if ($n < 100) {
        return $s[intdiv($n, 10)] . ' puluh' . ($n % 10 ? ' ' . terbilang_int($n % 10) : '');
    }
    if ($n < 200) {
        return 'seratus' . ($n > 100 ? ' ' . terbilang_int($n - 100) : '');
    }
    if ($n < 1000) {
        return $s[intdiv($n, 100)] . ' ratus' . ($n % 100 ? ' ' . terbilang_int($n % 100) : '');
    }
    if ($n < 2000) {
        return 'seribu' . ($n > 1000 ? ' ' . terbilang_int($n - 1000) : '');
    }
    foreach ([[1000000000000, 'triliun'], [1000000000, 'miliar'], [1000000, 'juta'], [1000, 'ribu']] as [$unit, $name]) {
        if ($n >= $unit) {
            return terbilang_int(intdiv($n, $unit)) . ' ' . $name . ($n % $unit ? ' ' . terbilang_int($n % $unit) : '');
        }
    }
    return (string) $n;
}

/** Terbilang nominal rupiah: "Tiga juta enam ratus ribu rupiah"; sen dibaca "… koma enam puluh empat rupiah"; negatif diawali "minus". */
function terbilang(string $amount): string
{
    $v = bcadd($amount, '0', 2);
    $neg = $v[0] === '-';
    [$int, $dec] = explode('.', ltrim($v, '-'));
    $w = terbilang_int((int) $int);
    if ($dec !== '00') {
        $w .= ' koma ' . ($dec[0] === '0' ? 'nol ' : '') . terbilang_int((int) $dec);
    }
    return ucfirst(($neg ? 'minus ' : '') . $w . ' rupiah');
}

function csrf_token(): string
{
    return \App\Core\Csrf::token();
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function current_user(): ?array
{
    return \App\Core\Auth::user();
}

function is_admin(): bool
{
    $u = \App\Core\Auth::user();
    return $u !== null && $u['role'] === 'super_admin';
}

/** Hak akses pengguna saat ini untuk "modul.aksi" (bawaan peran + penyesuaian per pengguna; Super Admin selalu boleh). */
function can(string $key): bool
{
    return \App\Core\Permissions::can(\App\Core\Auth::user(), $key);
}

/** Boleh salah satu dari beberapa hak akses. */
function can_any(array $keys): bool
{
    return \App\Core\Permissions::canAny(\App\Core\Auth::user(), $keys);
}

function role_label(string $role): string
{
    return \App\Core\Permissions::roleLabel($role);
}

/**
 * Nomor rekening lengkap yang BOLEH dilihat pengguna saat ini, atau null (kosong / Viewer tanpa izin).
 * Satu-satunya pintu keluar nomor lengkap ke dashboard, halaman Rekening, dan API; Super Admin selalu boleh.
 */
function account_number_visible(array $a): ?string
{
    $no = trim((string) ($a['account_no'] ?? ''));
    if ($no === '') {
        return null;
    }
    return (is_admin() || !empty($a['viewer_can_see_no'])) ? $no : null;
}

/** Kelompokkan digit per 4 agar mudah dibaca: 1234567890 -> "1234 5678 90". */
function format_account_no(string $no): string
{
    return trim(chunk_split($no, 4, ' '));
}

function setting(string $key, string $default = ''): string
{
    return \App\Models\Setting::get($key, $default);
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

function app_log(string $message, string $file = 'app.log'): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL;
    @file_put_contents(APP_ROOT . '/storage/logs/' . $file, $line, FILE_APPEND | LOCK_EX);
}

/** Gabungkan parameter query: nilai null/'' menghapus kunci. */
function qs_merge(array $base, array $over = []): string
{
    $q = array_merge($base, $over);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '' && $v !== false);
    return http_build_query($q);
}

/**
 * Pil kode bukti bank (BM = Mutasi Masuk, BK = Mutasi Keluar) untuk kolom "Terhubung".
 * Satu pil per kode bukti; kode yang dipakai >1 transaksi (atau tanpa kode) menaut ke $moreHref.
 * @param ?array{list:array,sum:string} $proof
 */
function bank_pills(?array $proof, string $moreHref, string $kind = 'Mutasi Masuk'): string
{
    if (!$proof || empty($proof['list'])) {
        return '';
    }
    $groups = [];
    foreach ($proof['list'] as $t) {
        $code = trim((string) ($t['voucher_code'] ?? ''));
        $groups[$code !== '' ? mb_strtolower($code) : ''][] = $t;
    }
    $o = '';
    foreach ($groups as $g) {
        $t0 = $g[0];
        $label = trim((string) ($t0['voucher_code'] ?? '')) ?: 'Bank';
        $sum = '0';
        foreach ($g as $t) {
            $sum = bcadd($sum, (string) $t['amt'], 2);
        }
        if (count($g) === 1) {
            $title = 'Bukti bank: ' . $kind . ' #' . (int) $t0['id'] . ' · ' . fmt_date($t0['tx_date']) . ' · ' . money($t0['amt']);
            $href = url('/transactions/' . (int) $t0['id']);
        } else {
            $title = count($g) . ' transaksi ' . $kind . ' · total ' . money($sum);
            $href = $moreHref;
        }
        $o .= '<a class="pill pill-green" href="' . e($href) . '" title="' . e($title) . '">' . e($label) . '</a> ';
    }
    return $o;
}

/** Boleh mencetak/mengunduh? Super Admin selalu; Viewer mengikuti pengaturan "viewer_can_export". */
function can_export(): bool
{
    return is_admin() || setting('viewer_can_export', '1') === '1';
}

/**
 * Tombol "Cetak": membuka dialog pratinjau (PDF / Excel) untuk dokumen $doc dengan filter $query.
 * $live = true memakai query string halaman saat ini (dashboard, filter diperbarui lewat JS).
 */
function export_button(string $doc, array $query = [], string $class = 'btn btn-ghost btn-sm', string $label = 'Cetak', bool $live = false): string
{
    if (!can_export()) {
        return '';
    }
    $title = \App\Export\ExportBuilder::DOCS[$doc] ?? 'Dokumen';
    return '<button type="button" class="' . e($class) . '" data-export="' . e($doc) . '" data-export-title="' . e($title) . '" data-export-query="' . e(qs_merge($query)) . '"'
        . ($live ? ' data-export-live="1"' : '') . '><svg class="i i-sm"><use href="#i-print"/></svg>' . e($label) . '</button>';
}
