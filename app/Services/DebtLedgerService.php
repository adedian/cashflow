<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Rekap Hutang dan Kartu Hutang per bulan (per jenis hutang). HANYA membaca: hutang dari tabel debts, pembayaran dari debt_payments
 * (aturan "dihitung" sama dengan daftar Hutang: transaksinya tidak dibatalkan, atau baris lama impor tanpa transaksi).
 *   Saldo akhir = saldo awal + hutang baru − pembayaran − pembulatan.
 * Tanggal hutang = debt_date (bila kosong: tanggal dicatat); tanggal pembayaran = pay_date (bila kosong, data lama Excel: tanggal hutangnya).
 * Pembulatan = sisa di bawah Rp 500 yang dianggap lunas, sama dengan daftar Hutang.
 */
final class DebtLedgerService
{
    /** 'YYYY-MM' yang sah; selain itu bulan berjalan. */
    public static function cleanMonth(string $ym): string
    {
        return preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $ym) ? $ym : substr(ReminderService::today(), 0, 7);
    }

    /**
     * @return array{month:string,from:string,to:string,suppliers:list<string>,rows:list<array>,tot:array<string,string>}
     *         rows: supplier, opening, add, pay, round, closing, entries[{type:debt|pay|round, date, ref, desc, debt_id, tx_id, add, pay, round, balance}]
     */
    public static function month(string $category, string $ym, string $supplier = ''): array
    {
        $category = isset(DebtService::CATEGORIES[$category]) ? $category : 'usaha';
        $ym = self::cleanMonth($ym);
        $from = $ym . '-01';
        $to = date('Y-m-t', (int) strtotime($from));

        $debts = Db::all('SELECT id, supplier, ref_no, description, amount, debt_date, created_at FROM debts WHERE voided_at IS NULL AND category = ? ORDER BY id', [$category]);
        $pays = [];
        foreach (Db::all(
            'SELECT p.debt_id, p.pay_date, p.amount, t.id AS tx_id, t.voucher_code FROM debt_payments p
             JOIN debts d ON d.id = p.debt_id AND d.voided_at IS NULL AND d.category = ?
             LEFT JOIN transactions t ON t.id = p.transaction_id
             WHERE p.transaction_id IS NULL OR t.voided_at IS NULL ORDER BY p.pay_date, p.id',
            [$category]
        ) as $p) {
            $pays[(int) $p['debt_id']][] = $p;
        }

        $groups = [];   // supplier (huruf kecil) => [nama tampil, semua kejadian]
        foreach ($debts as $d) {
            $key = mb_strtolower(trim((string) $d['supplier']));
            $date = $d['debt_date'] ?: substr((string) $d['created_at'], 0, 10);
            $groups[$key] ??= ['name' => trim((string) $d['supplier']), 'entries' => []];
            $ref = (string) ($d['ref_no'] ?? '');
            $groups[$key]['entries'][] = self::entry('debt', $date, $ref, (string) ($d['description'] ?? ''), (int) $d['id'], null, (string) $d['amount']);
            $paid = '0.00';
            $last = null;
            foreach ($pays[(int) $d['id']] ?? [] as $p) {
                $pd = $p['pay_date'] ?: $date;
                $code = $p['tx_id'] !== null ? (trim((string) $p['voucher_code']) !== '' ? trim((string) $p['voucher_code']) : '#' . $p['tx_id']) : '';
                $note = 'Pembayaran' . ($ref !== '' ? ' ' . $ref : (($d['description'] ?? '') !== '' ? ' — ' . $d['description'] : ''));
                $groups[$key]['entries'][] = self::entry('pay', $pd, $code, $note, (int) $d['id'], $p['tx_id'] !== null ? (int) $p['tx_id'] : null, '0', (string) $p['amount']);
                $paid = bcadd($paid, (string) $p['amount'], 2);
                $last = $last === null || $pd > $last ? $pd : $last;
            }
            $rest = bcsub((string) $d['amount'], $paid, 2);
            if ($last !== null && bccomp($rest, '0', 2) > 0 && bccomp($rest, ForecastService::OPEN_MIN, 3) <= 0) {
                $groups[$key]['entries'][] = self::entry('round', max($last, $date), $ref, 'Sisa di bawah Rp 500 dianggap lunas', (int) $d['id'], null, '0', '0', $rest);
            }
        }
        uasort($groups, static fn($a, $b) => strcasecmp($a['name'], $b['name']));

        $only = mb_strtolower(trim($supplier));
        $names = [];
        $rows = [];
        $tot = ['opening' => '0.00', 'add' => '0.00', 'pay' => '0.00', 'round' => '0.00', 'closing' => '0.00'];
        $rank = ['debt' => 0, 'pay' => 1, 'round' => 2];
        foreach ($groups as $key => $g) {
            $names[] = $g['name'];
            if ($only !== '' && $only !== $key) {
                continue;
            }
            $open = $add = $pay = $round = '0.00';
            $in = [];
            foreach ($g['entries'] as $e) {
                if ($e['date'] < $from) {
                    $open = bcadd($open, bcsub($e['add'], bcadd($e['pay'], $e['round'], 2), 2), 2);
                } elseif ($e['date'] <= $to) {
                    $in[] = $e;
                    $add = bcadd($add, $e['add'], 2);
                    $pay = bcadd($pay, $e['pay'], 2);
                    $round = bcadd($round, $e['round'], 2);
                }
            }
            if (!$in && bccomp($open, '0', 2) === 0) {
                continue;   // tidak ada saldo maupun kejadian pada bulan ini
            }
            usort($in, static fn($a, $b) => [$a['date'], $rank[$a['type']], $a['debt_id']] <=> [$b['date'], $rank[$b['type']], $b['debt_id']]);
            $bal = $open;
            foreach ($in as &$e) {
                $bal = bcadd($bal, bcsub($e['add'], bcadd($e['pay'], $e['round'], 2), 2), 2);
                $e['balance'] = $bal;
            }
            unset($e);
            $row = ['supplier' => $g['name'], 'opening' => $open, 'add' => $add, 'pay' => $pay, 'round' => $round, 'closing' => $bal, 'entries' => $in];
            foreach ($tot as $k => $v) {
                $tot[$k] = bcadd($v, $row[$k], 2);
            }
            $rows[] = $row;
        }
        return ['month' => $ym, 'from' => $from, 'to' => $to, 'suppliers' => $names, 'rows' => $rows, 'tot' => $tot];
    }

    private static function entry(string $type, string $date, string $ref, string $desc, int $debtId, ?int $txId, string $add, string $pay = '0', string $round = '0'): array
    {
        return ['type' => $type, 'date' => $date, 'ref' => $ref, 'desc' => $desc, 'debt_id' => $debtId, 'tx_id' => $txId,
            'add' => bcadd($add, '0', 2), 'pay' => bcadd($pay, '0', 2), 'round' => bcadd($round, '0', 2)];
    }
}
