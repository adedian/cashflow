<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Hitungan cetak bukti bank (BK/BM), tampilan sama dengan Cashflow MRB. Dicatat di audit_logs (action 'bukti_print', satu
 * baris per transaksi per cetak), jadi tanpa tabel baru dan ikut tampil di riwayat Detail transaksi. Di sini satu transaksi
 * = satu lembar bukti (lihat ExportBuilder::buildBukti), sehingga hitungan juga per transaksi, bukan per nomor bukti.
 */
final class BuktiPrintService
{
    public const ACTION = 'bukti_print';
    private const MAX_IDS = 200;

    /** @return array<int,int> id transaksi => sudah dicetak berapa kali (yang belum pernah tidak ikut) */
    public static function counts(array $ids): array
    {
        $ids = self::clean($ids);
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all("SELECT entity_id, COUNT(*) AS n FROM audit_logs WHERE entity = 'transaction' AND action = ? AND entity_id IN ($in) GROUP BY entity_id", array_merge([self::ACTION], array_map('strval', $ids)));
        return array_map('intval', array_column($rows, 'n', 'entity_id'));
    }

    /**
     * Catat satu kali cetak untuk tiap transaksi (yang dibatalkan / tidak ada dilewati).
     * @return array<int,int> hitungan terbaru per id transaksi
     */
    public static function record(array $ids): array
    {
        $ids = self::clean($ids);
        if (!$ids) {
            return [];
        }
        return Db::tx(static function () use ($ids) {
            $n = self::counts($ids);
            $out = [];
            foreach (Db::all('SELECT id, voucher_code FROM transactions WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND voided_at IS NULL', $ids) as $t) {
                $id = (int) $t['id'];
                $out[$id] = ($n[$id] ?? 0) + 1;
                $code = trim((string) ($t['voucher_code'] ?? ''));
                Audit::log(self::ACTION, 'transaction', (string) $id, 'Cetak bukti bank ' . ($code !== '' ? $code : 'tanpa kode') . ' (cetakan ke-' . $out[$id] . ')');
            }
            return $out;
        });
    }

    /** @return list<int> */
    private static function clean(array $ids): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $v) => $v > 0))), 0, self::MAX_IDS);
    }
}
