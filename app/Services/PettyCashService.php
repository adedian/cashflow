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
        $cat = (int) ($in['category_id'] ?? 0);
        $proj = (int) ($in['project_id'] ?? 0);
        if ($kind === 'topup') {
            $cat = 0;   // kategori isi ulang ditetapkan sistem
            $proj = 0;
        }
        if ($cat > 0 && !Db::one('SELECT id FROM categories WHERE id = ? AND is_active = 1', [$cat])) {
            $err['category_id'] = 'Kategori tidak valid.';
        }
        if ($proj > 0 && !Db::one('SELECT id FROM projects WHERE id = ? AND is_active = 1', [$proj])) {
            $err['project_id'] = 'Proyek tidak valid.';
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
        ];
        return [$d, $err];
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
                $id = Db::insert('petty_cash_entries', $d + ['voucher_code' => $code, 'transaction_id' => $txId, 'created_by' => $userId]);
                Audit::log('petty_create', 'petty_cash', (string) $id, $code . ' ' . $d['kind'] . ' ' . $d['amount'] . ' — ' . mb_substr($d['description'], 0, 120), null, $d + ['voucher_code' => $code, 'transaction_id' => $txId]);
                Version::bump('transactions');
                return $id;
            });
        } finally {
            VoucherCode::unlock($lock);
        }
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
            $set = array_intersect_key($d, array_flip(['entry_date', 'amount', 'description', 'counterparty', 'category_id', 'project_id', 'note'])) + ['updated_by' => $userId];
            Db::update('petty_cash_entries', $id, $set);
            Audit::log('petty_update', 'petty_cash', (string) $id, 'Ubah ' . $old['voucher_code'] . ': ' . mb_substr($d['description'], 0, 120),
                array_intersect_key($old, $set), $set);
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

    /**
     * Buku kas kecil periode $from..$to: saldo awal periode, baris dengan saldo berjalan, total masuk/keluar.
     * Baris yang dibatalkan hanya tampil bila $includeVoid (tidak memengaruhi saldo).
     * @return array{opening:string,rows:array,in:string,out:string,closing:string}
     */
    public static function book(string $from, string $to, string $kind = '', string $q = '', bool $includeVoid = false): array
    {
        $opening = self::balance(date('Y-m-d', strtotime($from . ' -1 day')));
        $rows = Db::all(
            'SELECT e.*, c.name AS category_name, p.name AS project_name, a.name AS source_name FROM petty_cash_entries e
             LEFT JOIN categories c ON c.id = e.category_id LEFT JOIN projects p ON p.id = e.project_id LEFT JOIN accounts a ON a.id = e.source_account_id
             WHERE e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.id',
            [$from, $to]
        );
        $run = $opening;
        $in = '0.00';
        $out = '0.00';
        $res = [];
        $q = mb_strtolower($q);
        foreach ($rows as $r) {
            $void = $r['voided_at'] !== null;
            if (!$void) {
                if (self::isIn($r['kind'])) {
                    $run = bcadd($run, $r['amount'], 2);
                    $in = bcadd($in, $r['amount'], 2);
                } else {
                    $run = bcsub($run, $r['amount'], 2);
                    $out = bcadd($out, $r['amount'], 2);
                }
            }
            if (($void && !$includeVoid) || ($kind !== '' && $r['kind'] !== $kind)) {
                continue;
            }
            if ($q !== '' && mb_strpos(mb_strtolower(implode(' ', [$r['voucher_code'], $r['description'], $r['counterparty'], $r['category_name'], $r['project_name'], $r['note']])), $q) === false) {
                continue;
            }
            $r['bal'] = $run;
            $res[] = $r;
        }
        return ['opening' => $opening, 'rows' => $res, 'in' => $in, 'out' => $out, 'closing' => $run];
    }
}
