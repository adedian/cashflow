<?php
declare(strict_types=1);

namespace App\Export;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Services\Filters;
use App\Services\LedgerService;
use App\Services\ReportService;

/**
 * Menyusun dokumen cetak dari data aplikasi. Tata letak (judul, warna, urutan & lebar kolom, bulan berwarna kuning,
 * baris total biru muda, blok "DANA"/"SISA LIMIT") meniru buku Excel sumber (CASH FLOW HME).
 */
final class ExportBuilder
{
    public const DOCS = [
        'dashboard' => 'Ringkasan Dashboard',
        'transaksi' => 'Mutasi Bank',
        'kaskecil' => 'Kas Kecil',
        'rekening' => 'Rekening & Limit',
        'piutang' => 'Piutang',
        'kartu_piutang' => 'Kartu Piutang',
        'hutang' => 'Hutang',
        'rekap_hutang' => 'Rekap Hutang Bulanan',
        'kartu_hutang' => 'Kartu Hutang',
        'proyeksi' => 'Proyeksi Cashflow',
        'laporan' => 'Laporan',
        'jurnal_umum' => 'Jurnal Umum',
        'buku_besar' => 'Buku Besar',
        'neraca_saldo' => 'Neraca Saldo',
        'jurnal_memorial' => 'Jurnal Memorial',
        'bukti_memorial' => 'Bukti Memorial',
        'bukti' => 'Bukti Bank (BK/BM)',   // cetak detail transaksi terpilih; hanya PDF, dibangun oleh buildBukti()
    ];

    private const MAX_ROWS = 20000;
    private const HDR = 'FDEADA';     // header buku bank (aksen oranye muda)
    private const YELLOW = 'FFFF00';  // judul bulan
    private const CYAN = '66FFFF';    // total
    private const GREEN = '66FF33';   // saldo rekening
    private const ORANGE = 'FFC000';  // sisa limit
    private const PINK = 'FF99FF';    // judul laporan & penerimaan proyeksi

    /**
     * Bukti Bank Keluar/Masuk untuk transaksi terpilih (ids=1,2,3): satu bukti per halaman, urut tanggal.
     * Transaksi dibatalkan dilewati. @return array{0:Document,1:string} [dokumen, isi PDF]
     */
    public static function buildBukti(Request $req, array $user): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $req->str('ids'))), static fn(int $v) => $v > 0)));
        if (!$ids) {
            throw new HttpException('Pilih minimal satu transaksi untuk dicetak.', 422);
        }
        if (count($ids) > 200) {
            throw new HttpException('Maksimal 200 bukti sekali cetak.', 422);
        }
        $rows = Db::all('SELECT t.* FROM transactions t WHERE t.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND t.voided_at IS NULL ORDER BY t.tx_date, t.seq, t.id', $ids);
        if (!$rows) {
            throw new HttpException('Transaksi yang dipilih tidak ditemukan atau sudah dibatalkan.', 422);
        }
        $accName = array_column(Db::all('SELECT id, name FROM accounts'), 'name', 'id');
        $projName = array_column(Db::all('SELECT id, name FROM projects'), 'name', 'id');
        $catName = array_column(Db::all('SELECT id, name FROM categories'), 'name', 'id');
        $isAdmin = ($user['role'] ?? '') === 'super_admin';
        $vouchers = [];
        foreach ($rows as $t) {
            $lines = \App\Services\TransactionService::lines($t);
            // kolom URAIAN pada bukti memuat KETERANGAN tiap baris (baris-baris teratas), diikuti nama proyek baris itu: "uraian - proyek"
            // (tidak diulang bila keterangan sudah diakhiri nama proyek yang sama)
            foreach ($lines as &$l) {
                $l['category'] = ($l['category_id'] ?? null) !== null ? trim((string) ($catName[$l['category_id']] ?? '')) : '';   // kolom Perkiraan = kategori biaya baris ini
                $pn = ($l['project_id'] ?? null) !== null ? trim((string) ($projName[$l['project_id']] ?? '')) : '';
                $desc = rtrim((string) ($l['description'] ?? ''));
                if ($pn !== '' && mb_strtolower(mb_substr($desc, -mb_strlen($pn))) !== mb_strtolower($pn)) {
                    $l['description'] = $desc === '' ? $pn : $desc . ' - ' . $pn;
                }
            }
            unset($l);
            // No. Invoice / PO (kolom "No. Invoice" tiap baris; data lama: ref_no transaksi) -> dicetak di baris ke-4 dari bawah kotak URAIAN
            $refList = [];
            foreach ($lines as $l) {
                $rn = trim((string) ($l['ref_no'] ?? ''));
                if ($rn !== '' && !in_array($rn, $refList, true)) {
                    $refList[] = $rn;
                }
            }
            if (!$refList && trim((string) ($t['ref_no'] ?? '')) !== '') {
                $refList[] = trim((string) $t['ref_no']);
            }
            // kotak CATATAN: HANYA isi kolom Catatan (catatan tingkat transaksi data lama + kolom Catatan tiap baris); uraian/keterangan tidak ikut
            $noteParts = [];
            if (trim((string) ($t['note'] ?? '')) !== '') {
                $noteParts[] = trim((string) $t['note']);
            }
            foreach ($lines as $l) {
                $ln = trim((string) ($l['note'] ?? ''));
                if ($ln !== '' && !in_array($ln, $noteParts, true)) {
                    $noteParts[] = $ln;
                }
            }
            $net = bcsub((string) $t['debit'], (string) $t['credit'], 2);
            $total = '0.00';
            foreach ($lines as $l) {
                $total = bcadd($total, $l['amount'], 2);
            }
            $vouchers[] = [
                'kind' => bccomp($net, '0', 2) > 0 ? 'BM' : 'BK',
                'number' => (string) ($t['voucher_code'] ?? ''),
                'date' => self::longDate($t['tx_date']),
                'refs' => implode(', ', $refList),
                'account' => trim((string) ($accName[$t['account_id']] ?? '')),   // rekening perusahaan: dicetak di atas kotak (di luar kotak)
                // bukti memuat REKENING + PIHAK ("BCA 0886249823 - Gusti Ferdiansyah"); rekening hanya terlihat Super Admin, selain itu / bila kosong tetap nama pihak
                'party' => self::partyLine($isAdmin ? (string) ($t['counterparty_detail'] ?? '') : '', (string) ($t['counterparty'] ?? '')),
                'by' => (string) ($user['full_name'] ?? ''),   // "Dicetak oleh" = pengguna yang sedang mencetak (sama dengan Cashflow MRB)
                'lines' => $lines,
                'total' => $total,
                'note' => implode("\n", $noteParts),   // catatan tingkat transaksi (data lama) -> kotak CATATAN pada bukti (hanya bila ada)
            ];
        }
        $d = new Document(self::DOCS['bukti'], 'cashflow-bukti-bank', setting('company_name', 'PT Hexa Multi Energi'), (string) ($user['full_name'] ?? ''));
        return [$d, VoucherPdf::build($vouchers, $d, $req->str('paper'))];   // paper: legal (default) | folio | a4
    }

    /** "<bank + no. rekening> - <nama pihak>"; tanpa rekening = nama pihak saja; nama pihak yang sudah termuat di rekening tidak diulang. */
    private static function partyLine(string $detail, string $name): string
    {
        $name = trim($name);
        $acct = trim($detail) !== '' ? cp_label($detail) : '';
        if ($acct === '') {
            return $name;
        }
        if ($name === '' || mb_stripos($acct, $name) !== false) {
            return $acct;
        }
        return $acct . ' - ' . $name;
    }

    public static function build(string $doc, Request $req, array $user): Document
    {
        if (!isset(self::DOCS[$doc]) || $doc === 'bukti') {
            throw new HttpException('Jenis dokumen tidak dikenal.', 404);
        }
        $d = new Document(self::DOCS[$doc], 'cashflow-' . (['transaksi' => 'mutasi-bank', 'kaskecil' => 'kas-kecil', 'kartu_piutang' => 'kartu-piutang', 'jurnal_umum' => 'jurnal-umum', 'buku_besar' => 'buku-besar', 'neraca_saldo' => 'neraca-saldo', 'jurnal_memorial' => 'jurnal-memorial', 'bukti_memorial' => 'bukti-memorial'][$doc] ?? $doc), setting('company_name', 'PT Hexa Multi Energi'), (string) ($user['full_name'] ?? ''));
        $isAdmin = ($user['role'] ?? '') === 'super_admin';
        match ($doc) {
            'transaksi' => self::transactions($d, $req, $isAdmin),
            'kaskecil' => self::pettyCash($d, $req),
            'laporan' => self::report($d, $req),
            'rekening' => self::accounts($d),
            'piutang' => self::invoices($d, $req),
            'kartu_piutang' => self::kartuPiutang($d, $req),
            'hutang' => self::debts($d, $req),
            'rekap_hutang' => self::debtRecap($d, $req),
            'kartu_hutang' => self::debtCard($d, $req),
            'proyeksi' => self::forecast($d, $req),
            'jurnal_umum' => self::generalJournal($d, $req),
            'buku_besar' => self::generalLedger($d, $req),
            'neraca_saldo' => self::trialBalance($d, $req),
            'jurnal_memorial' => self::generalJournal($d, $req, true),
            'bukti_memorial' => self::memorialVoucher($d, $req),
            default => self::dashboard($d, $req),
        };
        if (!$d->sheets) {
            $s = $d->add(new Sheet('Tidak ada data'));
            $s->widths([60])->set(1, 1, 'Tidak ada data yang cocok dengan filter.', ['italic' => true]);
        }
        return $d;
    }

    /* ================= util ================= */
    private static function longDate(?string $ymd): string
    {
        $ts = $ymd ? strtotime($ymd) : false;
        return $ts ? (int) date('j', $ts) . ' ' . month_name((int) date('n', $ts)) . ' ' . date('Y', $ts) : '-';
    }

    private static function period(array $f): string
    {
        return !empty($f['from']) || !empty($f['to'])
            ? self::longDate($f['from'] ?? null) . ' s/d ' . self::longDate($f['to'] ?? null)
            : 'seluruh data';
    }

    private static function monthLabel(string $ym): string
    {
        [$y, $m] = explode('-', $ym);
        return month_name((int) $m) . ' ' . $y;
    }

    private static function hdr(array $o = []): array
    {
        return $o + ['font' => 'Comic Sans MS', 'size' => 12, 'bold' => true, 'fill' => self::HDR, 'border' => 'lrtb', 'h' => 'center', 'wrap' => true];
    }

    /** Judul dokumen: baris perusahaan, judul berwarna (gaya CASH FLOW), baris keterangan. Mengembalikan baris berikutnya. */
    private static function banner(Sheet $s, Document $doc, int $lastCol, string $title, string $sub, int $r = 1, int $firstCol = 1): int
    {
        $s->set($r, $firstCol, $doc->company, ['size' => 12, 'bold' => true])->merge($r, $firstCol, $r, $lastCol)->height($r, 18);
        $s->set($r + 1, $firstCol, $title, ['size' => 18, 'bold' => true, 'fill' => self::PINK, 'h' => 'left'])->paint($r + 1, $firstCol, $lastCol, ['fill' => self::PINK])->merge($r + 1, $firstCol, $r + 1, $lastCol)->height($r + 1, 24);
        $s->set($r + 2, $firstCol, $sub, ['size' => 12, 'bold' => true, 'italic' => true, 'h' => 'left'])->merge($r + 2, $firstCol, $r + 2, $lastCol)->height($r + 2, 18);
        return $r + 3;
    }

    private static function fetchRows(array $f): array
    {
        $rows = [];
        $page = 1;
        do {
            $r = LedgerService::listTransactions($f, $page, 1000, 'date_asc', false, $page === 1, false, true);   // satu baris per uraian, sama dengan daftar Transaksi
            foreach ($r['rows'] as $t) {
                $rows[] = $t;
            }
            if (count($rows) > self::MAX_ROWS) {
                throw new HttpException('Data terlalu banyak untuk dicetak sekaligus (lebih dari ' . number_format(self::MAX_ROWS, 0, ',', '.') . ' baris). Persempit filter tanggal atau rekening.', 422);
            }
            $page++;
        } while (count($r['rows']) === 1000);
        return $rows;
    }

    /* ================= BUKU KAS (transaksi) ================= */
    private static function transactions(Document $doc, Request $req, bool $isAdmin): void
    {
        set_time_limit(120);
        $f = Filters::transactions($req);
        $accounts = Db::all('SELECT * FROM accounts ORDER BY sort_order, id');
        foreach ($accounts as $a) {
            if (!empty($f['account']) && (int) $a['id'] !== (int) $f['account']) {
                continue;
            }
            if (empty($f['account']) && !$a['is_active']) {
                continue;
            }
            $rows = self::fetchRows(array_merge($f, ['account' => (int) $a['id']]));
            if (!$rows) {
                continue;
            }
            self::ledgerSheet($doc, $a, $rows, $f, $isAdmin);
        }
    }

    private static function ledgerSheet(Document $doc, array $a, array $rows, array $f, bool $isAdmin): void
    {
        $s = $doc->add(new Sheet(str_replace('-', ' ', (string) $a['code'])));
        $s->paper = 'legal';
        $s->widths([2.71, 12.57, 11.71, 40.29, 26.0, 44.71, 44.71, 21.71, 21.71, 21.71, 21.86, 24.29]);
        $s->set(1, 2, $doc->company . ' — Mutasi Bank', ['size' => 14, 'bold' => true])->merge(1, 2, 1, 12)->height(1, 21);
        $subset = !empty($f['party']) || !empty($f['category']) || !empty($f['project']) || !empty($f['kind']) || !empty($f['dir']) || !empty($f['q']) || !empty($f['flagged']) || !empty($f['status']);
        $extra = [];
        if (!empty($f['status'])) { $extra[] = $f['status'] === 'belum' ? 'hanya data belum komplit' : 'hanya data komplit'; }
        if (!empty($f['party'])) { $extra[] = 'rekening lawan "' . $f['party'] . '"'; }
        if (!empty($f['category'])) { $extra[] = 'kategori "' . (string) Db::val('SELECT name FROM categories WHERE id = ?', [(int) $f['category']]) . '"'; }
        if (!empty($f['project'])) { $extra[] = 'proyek "' . (string) Db::val('SELECT name FROM projects WHERE id = ?', [(int) $f['project']]) . '"'; }
        if (!empty($f['q'])) { $extra[] = 'pencarian "' . $f['q'] . '"'; }
        if (!empty($f['dir'])) { $extra[] = $f['dir'] === 'in' ? 'hanya Mutasi Masuk' : 'hanya Mutasi Keluar'; }
        if ($subset) { $extra[] = 'saldo dihitung dari data yang ditampilkan'; }
        $s->set(2, 2, $a['name'] . ' · Periode: ' . self::period($f) . ($extra ? ' · ' . implode(', ', $extra) : ''), ['size' => 10, 'italic' => true])->merge(2, 2, 2, 12)->height(2, 15);

        foreach (['TGL', 'KODE', 'Dari Rekening & Rekening Tujuan', 'Project', 'Kategori Biaya', 'Keterangan', 'Catatan', 'No. Invoice & No. PO', 'DEBIT', 'KREDIT', 'SALDO AKHIR'] as $i => $h) {
            $s->set(3, 2 + $i, $h, self::hdr());
        }
        $s->height(3, 26.25);
        $s->freezeRow = 3;
        $s->freezeCol = 3;
        $s->repeatRows = [3, 3];

        $liab = $a['balance_mode'] === 'liability';
        // Disaring menurut isi (rekening lawan, kategori, proyek, jenis, pencarian, perlu ditinjau): saldo asli rekening tidak lagi
        // bermakna, jadi Saldo Akhir dihitung hanya dari baris yang ditarik (mulai 0, urut tanggal). Rentang tanggal saja tetap memakai saldo asli.
        if ($subset) {
            $run = '0.00';
            foreach ($rows as &$rw) {
                $run = bcadd($run, bcsub((string) $rw['debit'], (string) $rw['credit'], 2), 2);   // saldo tampil: debit +, kredit − (pinjaman = −pemakaian)
                $rw['running'] = $run;
            }
            unset($rw);
        }
        $sumD = '0.00';
        $sumC = '0.00';
        $r = 4;
        $month = null;
        $monthRows = [];
        $lastDataRow = 3;
        $lastRun = null;
        $base = ['border' => 'lrtb'];
        foreach ($rows as $t) {
            $ym = substr((string) $t['tx_date'], 0, 7);
            if ($ym !== $month) {
                $month = $ym;
                $signed = bcsub((string) $t['debit'], (string) $t['credit'], 2);
                $open = $t['running'] !== null ? bcsub((string) $t['running'], $signed, 2) : null;
                $ts = strtotime($t['tx_date']);
                $title = 'Bulan ' . month_name((int) date('n', $ts)) . ' ' . date('Y', $ts);
                $ty = ['font' => 'Comic Sans MS', 'size' => 14, 'bold' => true, 'fill' => self::YELLOW, 'border' => 'lrtb', 'h' => 'left'];
                $s->set($r, 4, $title, $ty)->set($r, 5, null, $ty);
                $s->paint($r, 2, 12, $base);
                $s->num($r, 12, $open, $base + ['fmt' => 'bal2']);
                $s->height($r, 22.5)->keep($r);
                $monthRows[$r] = true;
                $r++;
            }
            $party = \App\Services\PettyCashService::partyName($t);
            if ($isAdmin && !empty($t['counterparty_detail'])) {
                $party .= ($party !== '' ? ' - ' : '') . cp_label($t['counterparty_detail']);
            }
            // baris uraian punya kategori sendiri; teks kategori impor (category_raw) hanya untuk transaksi tanpa rincian
            $cat = (int) ($t['line_no'] ?? 0) === 0 && trim((string) ($t['category_raw'] ?? '')) !== '' ? $t['category_raw'] : (string) ($t['category_name'] ?? '');
            if (trim((string) $cat) === '' && !empty($t['project_name'])) {
                $cat = $t['project_name'];
            }
            $debit = bccomp((string) $t['debit'], '0', 2) !== 0 ? (string) $t['debit'] : null;
            $credit = bccomp((string) $t['credit'], '0', 2) !== 0 ? (string) $t['credit'] : null;
            $s->date($r, 2, $t['tx_date'], $base + ['h' => 'center']);
            $s->set($r, 3, $t['voucher_code'] ?? '', $base + ['h' => 'left']);
            $s->set($r, 4, $party, $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 5, $t['project_name'] ?? '', $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 6, $cat, $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 7, $t['description'] ?? '', $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 8, $t['note'] ?? '', $base + ['wrap' => true, 'h' => 'left']);   // dibungkus agar catatan panjang tidak terpotong
            $s->set($r, 9, $t['ref_no'] ?? '', $base + ['wrap' => true, 'h' => 'center']);
            $s->num($r, 10, $debit, $base + ['fmt' => 'acc2']);
            $s->num($r, 11, $credit, $base + ['fmt' => 'acc2']);
            $s->num($r, 12, $t['running'], $base + ['fmt' => 'bal2']);
            if ($debit !== null) { $sumD = bcadd($sumD, $debit, 2); }
            if ($credit !== null) { $sumC = bcadd($sumC, $credit, 2); }
            if ($t['running'] !== null) { $lastRun = (string) $t['running']; }
            $lastDataRow = $r;
            $r++;
        }
        // lebar kolom mengikuti isi terpanjang (tidak pernah menyempit dari lebar Excel) agar kode, nama pihak, dan angka tidak terpotong;
        // halaman PDF otomatis diskalakan ke lebar kertas. Baris judul bulan dilewati (teksnya sengaja melebar ke kolom sebelah).
        if ($lastDataRow > 3) {
            foreach ([2 => 14, 3 => 24, 4 => 52, 5 => 32, 6 => 46, 7 => 80, 8 => 44, 9 => 26, 10 => 26, 11 => 26, 12 => 28] as $c => $max) {
                $s->fit($c, 4, $lastDataRow, $max, $monthRows);
            }
        }
        // total
        $r++;
        $tot = ['font' => 'Calibri', 'size' => 12, 'bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
        $s->set($r, 7, $liab ? 'TOTAL (debit = pembayaran, kredit = penarikan)' : 'TOTAL', ['size' => 12, 'bold' => true, 'h' => 'right'])->merge($r, 7, $r, 9);
        $s->num($r, 10, $sumD, $tot, 'SUM(J4:J' . $lastDataRow . ')');
        $s->num($r, 11, $sumC, $tot, 'SUM(K4:K' . $lastDataRow . ')');
        $s->num($r, 12, $lastRun, ['size' => 14, 'bold' => true, 'border' => 'lrtb', 'fmt' => 'bal2'], $lastRun !== null ? 'L' . $lastDataRow : null);
        $s->height($r, 21);
        $s->set($r + 1, 12, 'saldo akhir', ['size' => 9, 'italic' => true, 'h' => 'right']);
    }

    /* ================= KAS KECIL ================= */
    /**
     * Buku Kas Kecil dengan tata letak sama seperti Mutasi Bank (judul bulan kuning + saldo awal bulan, satu baris per uraian, DEBIT = masuk,
     * KREDIT = keluar, SALDO AKHIR berjalan, baris TOTAL biru muda). Kolom disesuaikan isi Kas Kecil: tanpa No. Invoice & No. PO;
     * kolom pihak memuat penerima/pengambil (dari bank: penerima + rekening sumber). Catatan yang dibatalkan tidak dicetak.
     */
    private static function pettyCash(Document $doc, Request $req): void
    {
        $f = \App\Services\PettyCashService::filters($req, false);
        $book = \App\Services\PettyCashService::book($f['from'], $f['to'], $f['kind'], $f['q'], false, $f['status']);
        if (!$book['rows']) {
            return;
        }
        $s = $doc->add(new Sheet('Kas Kecil'));
        $s->paper = 'legal';
        $s->widths([2.71, 12.57, 11.71, 40.29, 26.0, 44.71, 44.71, 21.71, 21.71, 21.86, 24.29]);
        $s->set(1, 2, $doc->company . ' — Kas Kecil', ['size' => 14, 'bold' => true])->merge(1, 2, 1, 11)->height(1, 21);
        $extra = [];
        if ($f['kind'] !== '') { $extra[] = 'jenis "' . \App\Services\PettyCashService::KINDS[$f['kind']] . '"'; }
        if ($f['q'] !== '') { $extra[] = 'pencarian "' . $f['q'] . '"'; }
        if ($f['status'] !== '') { $extra[] = $f['status'] === 'belum' ? 'hanya data belum komplit' : 'hanya data komplit'; }
        $s->set(2, 2, 'Kas Kecil · Periode: ' . self::period(['from' => $f['from'], 'to' => $f['to']]) . ($extra ? ' · ' . implode(', ', $extra) : ''), ['size' => 10, 'italic' => true])->merge(2, 2, 2, 11)->height(2, 15);

        foreach (['TGL', 'KODE', 'Penerima / Pengambil & Rekening Sumber', 'Project', 'Kategori Biaya', 'Keterangan', 'Catatan', 'DEBIT', 'KREDIT', 'SALDO AKHIR'] as $i => $h) {
            $s->set(3, 2 + $i, $h, self::hdr());
        }
        $s->height(3, 26.25);
        $s->freezeRow = 3;
        $s->freezeCol = 3;
        $s->repeatRows = [3, 3];

        $sumD = '0.00';
        $sumC = '0.00';
        $r = 4;
        $month = null;
        $monthRows = [];
        $lastDataRow = 3;
        $lastRun = null;
        $base = ['border' => 'lrtb'];
        foreach ($book['rows'] as $t) {
            $in = $t['is_in'];
            $ym = substr((string) $t['entry_date'], 0, 7);
            if ($ym !== $month) {
                $month = $ym;
                // saldo awal bulan = saldo setelah baris pertama bulan itu dikembalikan
                $open = $in ? bcsub((string) $t['bal'], (string) $t['amount'], 2) : bcadd((string) $t['bal'], (string) $t['amount'], 2);
                $ts = strtotime($t['entry_date']);
                $title = 'Bulan ' . month_name((int) date('n', $ts)) . ' ' . date('Y', $ts);
                $ty = ['font' => 'Comic Sans MS', 'size' => 14, 'bold' => true, 'fill' => self::YELLOW, 'border' => 'lrtb', 'h' => 'left'];
                $s->set($r, 4, $title, $ty)->set($r, 5, null, $ty);
                $s->paint($r, 2, 11, $base);
                $s->num($r, 11, $open, $base + ['fmt' => 'bal2']);
                $s->height($r, 22.5)->keep($r);
                $monthRows[$r] = true;
                $r++;
            }
            $party = (string) ($t['counterparty'] ?? '');
            if ($t['from_bank']) {
                $src = ($in ? 'Dari ' : 'Setor ke ') . (string) ($t['source_name'] ?? '');
                $party = $party !== '' ? $party . ' (' . $src . ')' : $src;
            }
            $amt = (string) $t['amount'];
            $s->date($r, 2, $t['entry_date'], $base + ['h' => 'center']);
            $s->set($r, 3, $t['voucher_code'] ?? '', $base + ['h' => 'left']);
            $s->set($r, 4, $party, $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 5, $t['project_name'] ?? '', $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 6, $t['category_name'] ?? '', $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 7, $t['description'] ?? '', $base + ['wrap' => true, 'h' => 'left']);
            $s->set($r, 8, (int) $t['line_no'] === 1 ? (string) ($t['note'] ?? '') : '', $base + ['wrap' => true, 'h' => 'left']);   // catatan catatan = baris pertama saja
            $s->num($r, 9, $in ? $amt : null, $base + ['fmt' => 'acc2']);
            $s->num($r, 10, $in ? null : $amt, $base + ['fmt' => 'acc2']);
            $s->num($r, 11, $t['bal'], $base + ['fmt' => 'bal2']);
            $in ? ($sumD = bcadd($sumD, $amt, 2)) : ($sumC = bcadd($sumC, $amt, 2));
            $lastRun = (string) $t['bal'];
            $lastDataRow = $r;
            $r++;
        }
        // lebar kolom mengikuti isi terpanjang (tidak pernah menyempit dari lebar Mutasi Bank); baris judul bulan dilewati
        foreach ([2 => 14, 3 => 24, 4 => 52, 5 => 32, 6 => 46, 7 => 80, 8 => 44, 9 => 26, 10 => 26, 11 => 28] as $c => $max) {
            $s->fit($c, 4, $lastDataRow, $max, $monthRows);
        }
        $r++;
        $tot = ['font' => 'Calibri', 'size' => 12, 'bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
        $s->set($r, 7, 'TOTAL', ['size' => 12, 'bold' => true, 'h' => 'right'])->merge($r, 7, $r, 8);
        $s->num($r, 9, $sumD, $tot, 'SUM(I4:I' . $lastDataRow . ')');
        $s->num($r, 10, $sumC, $tot, 'SUM(J4:J' . $lastDataRow . ')');
        $s->num($r, 11, $lastRun, ['size' => 14, 'bold' => true, 'border' => 'lrtb', 'fmt' => 'bal2'], $lastRun !== null ? 'K' . $lastDataRow : null);
        $s->height($r, 21);
        $s->set($r + 1, 11, 'saldo kas kecil akhir', ['size' => 9, 'italic' => true, 'h' => 'right']);
    }

    /* ================= LAPORAN ================= */
    private static function report(Document $doc, Request $req): void
    {
        [$type, $f] = ReportService::params($req);
        $rep = ReportService::build($type, $f);
        $doc->title = $rep['title'];
        $doc->slug = 'laporan-' . $type;
        $cols = array_values($rep['columns']);
        $keys = array_keys($rep['columns']);
        $n = count($cols);
        $s = $doc->add(new Sheet($rep['title']));
        $s->paper = 'legal';
        $w = [2.71];
        foreach ($cols as $i => [$label, $kind]) {
            $w[] = $i === 0 ? 36 : ($kind === 'money' ? 24 : ($kind === 'int' ? 12 : 18));
        }
        $s->widths($w);
        $accName = '';
        if (!empty($f['account'])) {
            $accName = (string) Db::val('SELECT name FROM accounts WHERE id = ?', [(int) $f['account']]);
        }
        $r = self::banner($s, $doc, $n + 1, strtoupper($rep['title']) . ' ' . strtoupper($doc->company), 'PERIODE: ' . (!empty($f['from']) ? strtoupper(self::longDate($f['from']) . ' SD ' . self::longDate($f['to'])) : 'SELURUH DATA') . ($accName !== '' ? ' · REKENING: ' . strtoupper($accName) : ''), 1, 2);
        $r++;
        $hr = $r;
        foreach ($cols as $i => [$label, $kind]) {
            $s->set($r, 2 + $i, $label, self::hdr(['font' => 'Calibri']));
        }
        $s->height($r, 24);
        $s->repeatRows = [$hr, $hr];
        $s->freezeRow = $hr;
        $r++;
        $first = $r;
        $base = ['border' => 'lrtb'];
        foreach ($rep['rows'] as $row) {
            foreach ($keys as $i => $k) {
                $kind = $cols[$i][1];
                $v = $row[$k] ?? null;
                if ($kind === 'money') {
                    $s->num($r, 2 + $i, $v === null || $v === '' ? null : bcadd((string) $v, '0', 2), $base + ['fmt' => 'acc2']);
                } elseif ($kind === 'int') {
                    $s->num($r, 2 + $i, $v === null ? null : (string) (int) $v, $base + ['fmt' => 'int', 'h' => 'center']);
                } elseif ($kind === 'date') {
                    $s->date($r, 2 + $i, (string) $v, $base + ['h' => 'center']);
                } else {
                    $s->set($r, 2 + $i, (string) ($v ?? ''), $base + ['wrap' => true]);
                }
            }
            $r++;
        }
        if (!empty($rep['totals']) && $rep['rows']) {
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb'];
            foreach ($keys as $i => $k) {
                $kind = $cols[$i][1];
                $col = self::colLetter(2 + $i);
                if ($i === 0) {
                    $s->set($r, 2, 'TOTAL', $tot);
                } elseif (isset($rep['totals'][$k]) && in_array($kind, ['money', 'int'], true)) {
                    $isSum = $k !== 'closing' && $first < $r;
                    $s->num($r, 2 + $i, $kind === 'int' ? (string) (int) $rep['totals'][$k] : bcadd((string) $rep['totals'][$k], '0', 2), $tot + ['fmt' => $kind === 'int' ? 'int' : 'acc2', 'h' => $kind === 'int' ? 'center' : null], $isSum ? 'SUM(' . $col . $first . ':' . $col . ($r - 1) . ')' : null);
                } else {
                    $s->set($r, 2 + $i, null, $tot);
                }
            }
            $s->height($r, 21);
            $r++;
        }
        if (!empty($rep['note'])) {
            $r++;
            $s->set($r, 2, 'Catatan: ' . $rep['note'], ['size' => 10, 'italic' => true, 'wrap' => true, 'v' => 'top'])->merge($r, 2, $r, $n + 1)->height($r, 30);
        }
    }

    private static function colLetter(int $c): string
    {
        $s = '';
        while ($c > 0) {
            $m = ($c - 1) % 26;
            $s = chr(65 + $m) . $s;
            $c = intdiv($c - 1, 26);
        }
        return $s;
    }

    /* ================= REKENING & LIMIT ================= */
    /** Blok "DANA / SISA LIMIT" seperti sheet CASH FLOW: saldo bank hijau, sisa limit oranye berhuruf merah. */
    private static function fundBlock(Sheet $s, int $r, int $c1, int $cLabelEnd, int $cVal, array $accounts): int
    {
        $s->set($r, $c1, 'DANA', ['size' => 20, 'bold' => true, 'fill' => self::GREEN, 'border' => 'lrtb'])->paint($r, $c1, $cVal, ['fill' => self::GREEN, 'border' => 'lrtb'])->merge($r, $c1, $r, $cVal)->height($r, 28);
        $r++;
        foreach ($accounts as $a) {
            if (!$a['is_active']) {
                continue;
            }
            $bank = $a['balance_mode'] === 'asset' && $a['kind'] === 'bank';
            if ($bank) {
                $label = 'REKENING ' . strtoupper($a['name']);
                $st = ['size' => 14, 'bold' => true, 'fill' => self::GREEN, 'border' => 'lrtb'];
                $val = $a['balance'];
            } elseif ($a['credit_limit'] !== null) {
                $label = 'SISA LIMIT ' . strtoupper($a['name']) . ' ( FULL LIMIT ' . money($a['credit_limit'], false) . ' )';
                $st = ['size' => 14, 'bold' => true, 'color' => 'FF0000', 'fill' => self::ORANGE, 'border' => 'lrtb'];
                $val = $a['remaining'];
            } else {
                continue;
            }
            $s->set($r, $c1, $label, $st)->paint($r, $c1, $cLabelEnd, $st)->merge($r, $c1, $r, $cLabelEnd);
            $s->num($r, $cVal, $val, $st + ['fmt' => 'bal2']);
            $s->height($r, 21);
            $r++;
        }
        return $r;
    }

    private static function accounts(Document $doc): void
    {
        $s = $doc->add(new Sheet('Rekening & Limit'));
        $s->paper = 'legal';
        $s->widths([2.71, 46, 26, 26, 28]);
        $acc = LedgerService::accounts(null, false);
        $last = LedgerService::lastTxDate();
        $r = self::banner($s, $doc, 5, 'REKENING & LIMIT FASILITAS', 'POSISI PER ' . strtoupper(self::longDate($last ?: date('Y-m-d'))), 1, 2);
        $r++;
        $r = self::fundBlock($s, $r, 2, 4, 5, $acc);
        $base = ['border' => 'lrtb'];
        foreach ($acc as $a) {
            $r += 1;
            $liab = $a['balance_mode'] === 'liability';
            $kind = $liab ? 'Pinjaman' : ($a['kind'] === 'facility' ? 'Fasilitas' : 'Bank');
            $ty = ['font' => 'Comic Sans MS', 'size' => 14, 'bold' => true, 'fill' => self::YELLOW, 'border' => 'lrtb'];
            $s->set($r, 2, strtoupper($a['name']) . ' (' . $kind . ')', $ty)->paint($r, 2, 5, $ty)->merge($r, 2, $r, 5)->height($r, 22.5)->keep($r);
            $r++;
            $s->set($r, 2, 'Saldo awal ' . self::longDate($a['opening_date']), $base + ['italic' => true]);
            $s->paint($r, 3, 4, $base)->num($r, 5, $liab ? bcmul((string) $a['opening_balance'], '-1', 2) : (string) $a['opening_balance'], $base + ['fmt' => 'bal2', 'italic' => true]);
            $r++;
            foreach (['BULAN', $liab ? 'PEMBAYARAN (DEBIT)' : 'MASUK (DEBIT)', $liab ? 'PENARIKAN (KREDIT)' : 'KELUAR (KREDIT)', 'SALDO AKHIR BULAN'] as $i => $h) {
                $s->set($r, 2 + $i, $h, self::hdr(['font' => 'Calibri']));
            }
            $s->height($r, 24)->keep($r);
            $r++;
            $first = $r;
            $sd = '0.00';
            $sc = '0.00';
            $close = $liab ? bcmul((string) $a['opening_balance'], '-1', 2) : (string) $a['opening_balance'];
            foreach (LedgerService::monthEndBalances((int) $a['id']) as $m) {
                $s->set($r, 2, self::monthLabel($m['ym']), $base);
                $s->num($r, 3, $m['debit'], $base + ['fmt' => 'acc2']);
                $s->num($r, 4, $m['credit'], $base + ['fmt' => 'acc2']);
                $mc = $liab ? bcmul((string) $m['closing'], '-1', 2) : (string) $m['closing'];   // pinjaman: saldo = −pemakaian
                $s->num($r, 5, $mc, $base + ['fmt' => 'bal2']);
                $sd = bcadd($sd, $m['debit'], 2);
                $sc = bcadd($sc, $m['credit'], 2);
                $close = $mc;
                $r++;
            }
            if ($r > $first) {
                $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
                $s->set($r, 2, 'TOTAL', $tot);
                $s->num($r, 3, $sd, $tot, 'SUM(C' . $first . ':C' . ($r - 1) . ')');
                $s->num($r, 4, $sc, $tot, 'SUM(D' . $first . ':D' . ($r - 1) . ')');
                $s->num($r, 5, $close, $tot + ['fmt' => 'bal2'], 'E' . ($r - 1));
                $s->height($r, 21);
                $r++;
            }
        }
    }

    /* ================= PIUTANG PROYEK ================= */
    private static function invoices(Document $doc, Request $req): void
    {
        $q = mb_substr($req->str('q'), 0, 100);
        $status = in_array($req->str('status'), ['open', 'paid', 'unknown', 'late'], true) ? $req->str('status') : '';
        $kind = in_array($req->str('kind'), ['lampu', 'lain'], true) ? $req->str('kind') : 'proyek';
        $w = ['kind = ?', "issue_status = 'terbit'"];   // invoice belum terbit bukan piutang: tidak ikut cetak
        $p = [$kind];
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $w[] = '(customer LIKE ? OR project_name LIKE ? OR invoice_no LIKE ? OR description LIKE ? OR note LIKE ? OR pay_ref LIKE ? OR items LIKE ? OR proforma_no LIKE ? OR tax_no LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }
        if ($status === 'open') { $w[] = 'paid_known = 1 AND amount - paid > 499.99'; }
        if ($status === 'paid') { $w[] = 'paid_known = 1 AND amount - paid <= 499.99'; }
        if ($status === 'unknown') { $w[] = 'paid_known = 0'; }
        if ($status === 'late') { $w[] = 'paid_known = 1 AND amount - paid > 499.99 AND due_date IS NOT NULL AND due_date < ?'; $p[] = date('Y-m-d'); }
        $rows = Db::all('SELECT * FROM invoices' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ($kind === 'lampu' ? ' ORDER BY (invoice_date IS NULL), invoice_date, id' : ' ORDER BY customer, (invoice_date IS NULL), invoice_date, id'), $p);   // Piutang Lampu: urut tanggal nota

        if ($kind === 'lampu') {
            self::lampuSheet($doc, $rows, $q, $status);
            return;
        }
        $lain = $kind === 'lain';
        $s = $doc->add(new Sheet($lain ? 'Piutang Lain-lain' : 'Piutang Proyek'));
        $s->paper = 'legal';
        $s->widths([4.71, 27.43, 52.29, 14, 27.43, 19.57, 19.71, 18.14, 35, 16]);
        $s->set(1, 1, ($lain ? 'REKAP PIUTANG LAIN-LAIN ' : 'REKAP PIUTANG PROYEK ') . strtoupper($doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, 10)->height(1, 23.25);
        $note = ['Per ' . self::longDate(date('Y-m-d'))];
        if ($q !== '') { $note[] = 'pencarian "' . $q . '"'; }
        if ($status !== '') { $note[] = $status === 'open' ? 'masih ada sisa' : 'lunas'; }
        $s->set(2, 1, implode(' · ', $note), ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, 10);
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'fill' => self::HDR, 'wrap' => true];
        // header dua tingkat seperti sheet "Tagihan PLTS - Fee"
        $top = [1 => 'No', 2 => 'Customer', 3 => $lain ? 'Uraian' : 'Nama Project / Uraian', 4 => 'TAGIHAN', 7 => 'Pembayaran', 8 => 'Kurang Bayar', 9 => 'Keterangan', 10 => 'Status'];
        foreach ($top as $c => $t) {
            $s->set(4, $c, $t, $h);
        }
        $s->paint(4, 5, 6, $h);
        $s->merge(4, 4, 4, 6);
        foreach ([4 => 'Tgl.', 5 => 'No. Invoice', 6 => 'Nominal'] as $c => $t) {
            $s->set(5, $c, $t, $h);
        }
        foreach ([1, 2, 3, 7, 8, 9, 10] as $c) {
            $s->paint(5, $c, $c, $h);
            $s->merge(4, $c, 5, $c);
        }
        $s->height(4, 15)->height(5, 15);
        $s->repeatRows = [4, 5];
        $s->freezeRow = 5;
        $r = 6;
        $first = $r;
        $sumA = '0.00';
        $sumP = '0.00';
        $sumR = '0.00';
        $base = ['border' => 'lrtb'];
        foreach ($rows as $i => $t) {
            $rem = \App\Services\ForecastService::dropTiny(bcsub((string) $t['amount'], (string) $t['paid'], 2));
            $paid = bccomp((string) $t['paid'], '0', 2) > 0;
            $stat = bccomp($rem, '0', 2) <= 0 ? 'Lunas' : ($paid ? 'Sebagian' : 'Belum dibayar');
            $s->set($r, 1, (string) ($i + 1), $base + ['h' => 'center']);
            $s->set($r, 2, $t['customer'], $base + ['wrap' => true]);
            $desc = trim(($t['project_name'] ?? '') . (($t['description'] ?? '') !== '' ? ' — ' . $t['description'] : ''), ' —');
            $s->set($r, 3, $desc, $base + ['wrap' => true]);
            $s->date($r, 4, $t['invoice_date'], $base + ['h' => 'center']);
            $s->set($r, 5, $t['invoice_no'] ?: ($t['proforma_no'] ?? ''), $base + ['wrap' => true]);
            $s->num($r, 6, (string) $t['amount'], $base + ['fmt' => 'acc2']);
            $s->num($r, 7, (string) $t['paid'], $base + ['fmt' => 'acc2']);
            $s->num($r, 8, $rem, $base + ['fmt' => 'acc2']);
            $s->set($r, 9, $t['note'] ?? '', $base + ['wrap' => true]);
            $s->set($r, 10, $stat, $base + ['h' => 'center', 'bold' => $stat !== 'Lunas', 'color' => $stat === 'Lunas' ? '000000' : 'C00000']);
            $sumA = bcadd($sumA, (string) $t['amount'], 2);
            $sumP = bcadd($sumP, (string) $t['paid'], 2);
            $sumR = bcadd($sumR, $rem, 2);
            $r++;
        }
        if ($rows) {
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL', $tot + ['h' => 'center', 'fmt' => 'text'])->paint($r, 2, 5, $tot + ['fmt' => 'text'])->merge($r, 1, $r, 5);
            $s->num($r, 6, $sumA, $tot, 'SUM(F' . $first . ':F' . ($r - 1) . ')');
            $s->num($r, 7, $sumP, $tot, 'SUM(G' . $first . ':G' . ($r - 1) . ')');
            $s->num($r, 8, $sumR, $tot, 'SUM(H' . $first . ':H' . ($r - 1) . ')');
            $s->paint($r, 9, 10, $tot + ['fmt' => 'text']);
            $s->height($r, 21);
        }
    }

    /* ================= KARTU PIUTANG ================= */
    /** Persen dibulatkan 1 desimal tanpa nol di belakang: "50", "7", "12,5". */
    private static function pct(string $part, string $whole): string
    {
        if (bccomp($whole, '0', 2) <= 0) {
            return '0';
        }
        $v = round((float) bcdiv(bcmul($part, '100', 6), $whole, 6), 1);
        return rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    }

    /**
     * Kartu Piutang: satu blok per Customer/Project dengan nilai kontrak (jumlah Invoice Belum Terbit project itu bila ada), lalu tiap invoice
     * beserta pembayarannya (tanggal, kode bukti BM, nominal) dan potongan PPh yang dicatat pada transaksi pembayaran itu (negatif),
     * persentase dibayar/kurang, dan sisa piutang. Data dibaca dari Piutang + Transaksi (tidak ada data baru); filter sama dengan menu Piutang.
     */
    private static function kartuPiutang(Document $doc, Request $req): void
    {
        $q = mb_substr($req->str('q'), 0, 100);
        $status = in_array($req->str('status'), ['open', 'paid', 'unknown', 'late'], true) ? $req->str('status') : '';
        $kind = in_array($req->str('kind'), ['lampu', 'lain'], true) ? $req->str('kind') : 'proyek';
        $w = ['kind = ?', "issue_status = 'terbit'"];
        $p = [$kind];
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $w[] = '(customer LIKE ? OR project_name LIKE ? OR invoice_no LIKE ? OR description LIKE ? OR note LIKE ? OR pay_ref LIKE ? OR items LIKE ? OR proforma_no LIKE ? OR tax_no LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }
        if ($status === 'open') { $w[] = 'paid_known = 1 AND amount - paid > 499.99'; }
        if ($status === 'paid') { $w[] = 'paid_known = 1 AND amount - paid <= 499.99'; }
        if ($status === 'unknown') { $w[] = 'paid_known = 0'; }
        if ($status === 'late') { $w[] = 'paid_known = 1 AND amount - paid > 499.99 AND due_date IS NOT NULL AND due_date < ?'; $p[] = date('Y-m-d'); }
        $inv = Db::all('SELECT i.*, COALESCE(pr.name, i.project_name) AS project FROM invoices i LEFT JOIN projects pr ON pr.id = i.project_id WHERE ' . implode(' AND ', $w)
            . ' ORDER BY i.customer, COALESCE(pr.name, i.project_name), (i.invoice_date IS NULL), i.invoice_date, i.id', $p);
        $lampu = $kind === 'lampu';

        // pembayaran lewat Transaksi + potongan PPh pada transaksi yang sama (dibagi sebanding bila satu transaksi melunasi beberapa invoice)
        $pays = [];
        $pph = [];
        if ($inv) {
            $ids = array_map(static fn($i) => (int) $i['id'], $inv);
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::all("SELECT p.invoice_id, p.transaction_id, COALESCE(p.pay_date, t.tx_date) AS d, t.voucher_code AS code, p.amount,
                    (SELECT SUM(x.amount) FROM invoice_payments x WHERE x.transaction_id = p.transaction_id) AS tx_linked
                 FROM invoice_payments p JOIN transactions t ON t.id = p.transaction_id AND t.voided_at IS NULL
                 WHERE p.invoice_id IN ($in) ORDER BY COALESCE(p.pay_date, t.tx_date), p.id", $ids) as $r) {
                $pays[(int) $r['invoice_id']][] = $r;
            }
            $txs = array_values(array_unique(array_map(static fn($r) => (int) $r['transaction_id'], array_merge([], ...array_values($pays)))));
            if ($txs) {
                $tin = implode(',', array_fill(0, count($txs), '?'));
                foreach (Db::all("SELECT transaction_id, SUM(amount) AS cut, MAX(pph_pct) AS pct FROM transaction_items WHERE pph_pct IS NOT NULL AND transaction_id IN ($tin) GROUP BY transaction_id", $txs) as $r) {
                    $pph[(int) $r['transaction_id']] = ['cut' => (string) $r['cut'], 'pct' => (string) $r['pct']];
                }
            }
        }
        // nilai kontrak per project = Σ nominal awal Invoice Belum Terbit (sumber) project itu
        $contract = [];
        foreach (Db::all("SELECT project_id, SUM(amount) AS a FROM invoices WHERE kind = 'proyek' AND issue_status IN ('belum_terbit','selesai') AND project_id IS NOT NULL GROUP BY project_id") as $r) {
            $contract[(int) $r['project_id']] = (string) $r['a'];
        }

        $groups = [];
        foreach ($inv as $i) {
            $groups[$i['customer'] . "\x1f" . (string) ($i['project'] ?? '')][] = $i;
        }

        $s = $doc->add(new Sheet('Kartu Piutang'));
        $s->paper = 'legal';
        $s->widths([30, 21, 12, 27, 19, 12, 12, 19, 19, 26, 24]);
        $s->set(1, 1, 'KARTU PIUTANG ' . ($kind === 'lampu' ? 'PENJUALAN LAMPU ' : ($kind === 'lain' ? 'LAIN-LAIN ' : 'PROYEK ')) . strtoupper($doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, 11)->height(1, 23.25);
        $note = ['Per ' . self::longDate(date('Y-m-d'))];
        if ($q !== '') { $note[] = 'pencarian "' . $q . '"'; }
        if ($status !== '') { $note[] = ['open' => 'masih ada sisa', 'paid' => 'lunas', 'unknown' => 'perlu konfirmasi', 'late' => 'lewat jatuh tempo'][$status] ?? ''; }
        $s->set(2, 1, implode(' · ', $note), ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, 11);
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR, 'wrap' => true];
        foreach (['Customer / Project', 'Nilai Kontrak', $lampu ? 'Tgl. Nota' : 'Tgl. Invoice', $lampu ? 'No. Surat Jalan' : 'No. Invoice', $lampu ? 'Total Piutang' : 'Nilai Invoice', 'Tgl. Bayar', 'Kode Bukti', 'Pembayaran', 'Sisa Piutang', 'Keterangan', 'Status'] as $c => $t) {
            $s->set(4, $c + 1, $t, $h);
        }
        $s->height(4, 30);
        $s->repeatRows = [4, 4];
        $s->freezeRow = 4;
        $r = 5;
        $gAll = ['inv' => '0.00', 'pay' => '0.00', 'cut' => '0.00', 'rem' => '0.00'];
        $plain = ['border' => 'lrtb'];
        foreach ($groups as $list) {
            $r0 = $r;
            $tot = ['inv' => '0.00', 'pay' => '0.00', 'cut' => '0.00', 'rem' => '0.00'];
            foreach ($list as $t) {
                $iid = (int) $t['id'];
                $known = (int) $t['paid_known'] === 1;
                // baris pembayaran: [tgl, kode, nominal, pph(≤0)|null, persen pph]
                $lines = [];
                $sumVia = '0.00';
                foreach ($pays[$iid] ?? [] as $pm) {
                    $cutTx = $pph[(int) $pm['transaction_id']] ?? null;
                    $cut = null;
                    if ($cutTx && bccomp((string) $pm['tx_linked'], '0', 2) > 0) {
                        $cut = bcdiv(bcmul($cutTx['cut'], (string) $pm['amount'], 6), (string) $pm['tx_linked'], 2);   // bagian PPh untuk invoice ini
                        if (bccomp($cut, '0', 2) === 0) { $cut = null; }
                    }
                    $lines[] = ['d' => $pm['d'], 'code' => (string) $pm['code'], 'amt' => (string) $pm['amount'], 'cut' => $cut, 'pct' => $cutTx['pct'] ?? ''];
                    $sumVia = bcadd($sumVia, (string) $pm['amount'], 2);
                }
                $other = bcsub((string) $t['paid'], $sumVia, 2);   // pembayaran lama (Excel / isian manual) di luar Transaksi
                $ref = trim((string) ($t['pay_ref'] ?? ''));
                if ($known && (bccomp($other, '0.004', 3) > 0 || ($ref !== '' && !in_array($ref, array_column($lines, 'code'), true)))) {
                    $lines[] = ['d' => $t['paid_date'] ?: null, 'code' => $ref, 'amt' => bccomp($other, '0', 2) > 0 ? $other : '0.00', 'cut' => null, 'pct' => ''];
                }
                usort($lines, static fn($a, $b) => [$a['d'] === null ? 1 : 0, (string) $a['d']] <=> [$b['d'] === null ? 1 : 0, (string) $b['d']]);

                $amount = (string) $t['amount'];
                $paid = $known ? (string) $t['paid'] : '0.00';
                $rem = $known ? bcsub($amount, $paid, 2) : null;
                if ($rem !== null && bccomp($rem, \App\Services\ForecastService::OPEN_MIN, 2) <= 0) { $rem = '0.00'; }
                if (!$known) { $sumTxt = 'Perlu konfirmasi'; }
                elseif (bccomp($rem, '0', 2) <= 0) { $sumTxt = 'Lunas'; }
                elseif (bccomp($paid, '0', 2) > 0) { $sumTxt = 'dibayar ' . self::pct($paid, $amount) . '%, kurang ' . self::pct($rem, $amount) . '%'; }
                else { $sumTxt = 'belum dibayar'; }
                $desc = trim((string) ($lampu ? ($t['note'] ?? '') : ($t['description'] ?? '')));

                $first = $r;
                $out = [];   // baris tampilan: [payment-col value, tgl, kode, ket, status, isPph]
                foreach ($lines as $k => $ln) {
                    $pctTxt = bccomp($ln['amt'], '0', 2) > 0 ? self::pct($ln['amt'], $amount) : '0';
                    $out[] = ['d' => $ln['d'], 'code' => $ln['code'], 'v' => bccomp($ln['amt'], '0', 2) > 0 ? $ln['amt'] : null, 'ket' => '', 'st' => $k === 0 ? '' : 'dibayar ' . $pctTxt . '%', 'neg' => false];
                    if ($ln['cut'] !== null) {
                        $out[] = ['d' => null, 'code' => '', 'v' => $ln['cut'], 'ket' => $ln['pct'] !== '' ? 'PPh ' . rtrim(rtrim(number_format((float) $ln['pct'], 3, ',', ''), '0'), ',') . '%' : 'Potongan PPh', 'st' => '', 'neg' => true];
                    }
                }
                if (!$out) {
                    $out[] = ['d' => null, 'code' => '', 'v' => null, 'ket' => '', 'st' => '', 'neg' => false];
                }
                foreach ($out as $k => $o) {
                    $first0 = $k === 0;
                    $last = $k === count($out) - 1;
                    $s->date($r, 3, $first0 ? $t['invoice_date'] : null, $plain + ['h' => 'center']);
                    $s->set($r, 4, $first0 ? (string) ($t['invoice_no'] ?: ($t['proforma_no'] ?? '')) : '', $plain + ['wrap' => true]);
                    $s->num($r, 5, $first0 ? $amount : null, $plain + ['fmt' => 'acc2']);
                    $s->date($r, 6, $o['d'], $plain + ['h' => 'center']);
                    $s->set($r, 7, $o['code'], $plain + ['h' => 'center']);
                    $s->num($r, 8, $o['v'], $plain + ['fmt' => 'min2']);
                    $s->num($r, 9, $last && $rem !== null ? $rem : null, $plain + ['fmt' => 'acc2', 'bold' => true]);
                    $kt = $first0 ? $desc : '';
                    if ($o['ket'] !== '') { $kt = $o['ket']; }
                    $s->set($r, 10, $kt, $plain + ['wrap' => true]);
                    $s->set($r, 11, $first0 ? $sumTxt : $o['st'], $plain + ['wrap' => true, 'bold' => $first0 && $sumTxt !== 'Lunas']);
                    $r++;
                }
                $tot['inv'] = bcadd($tot['inv'], $amount, 2);
                $tot['pay'] = bcadd($tot['pay'], $paid, 2);
                foreach ($lines as $ln) { if ($ln['cut'] !== null) { $tot['cut'] = bcadd($tot['cut'], $ln['cut'], 2); } }
                if ($rem !== null) { $tot['rem'] = bcadd($tot['rem'], $rem, 2); }
            }
            // kolom Customer/Project & Nilai Kontrak: satu sel tinggi per blok
            $pid = (int) ($list[0]['project_id'] ?? 0);
            $label = $list[0]['customer'] . (($list[0]['project'] ?? '') !== '' ? "\n" . $list[0]['project'] : '');
            $s->set($r0, 1, $label, $plain + ['bold' => true, 'wrap' => true, 'v' => 'top']);
            $s->num($r0, 2, !$lampu && isset($contract[$pid]) ? $contract[$pid] : null, $plain + ['fmt' => 'acc2', 'v' => 'top']);
            for ($x = $r0 + 1; $x < $r; $x++) {
                $s->set($x, 1, null, $plain)->set($x, 2, null, $plain);
            }
            if ($r - 1 > $r0) {
                $s->merge($r0, 1, $r - 1, 1)->merge($r0, 2, $r - 1, 2);
            }
            // total blok
            $tt = ['bold' => true, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 11];
            $s->set($r, 1, 'TOTAL ' . (($list[0]['project'] ?? '') !== '' ? $list[0]['project'] : $list[0]['customer']), $tt + ['fmt' => 'text', 'h' => 'right'])->paint($r, 2, 4, $tt + ['fmt' => 'text'])->merge($r, 1, $r, 4);
            $s->num($r, 5, $tot['inv'], $tt);
            $s->paint($r, 6, 7, $tt + ['fmt' => 'text']);
            $s->num($r, 8, $tot['pay'], $tt);
            $s->num($r, 9, $tot['rem'], $tt);
            $s->paint($r, 10, 11, $tt + ['fmt' => 'text']);
            $r++;
            if (bccomp($tot['cut'], '0', 2) !== 0) {
                $s->set($r, 1, 'Potongan PPh yang sudah dipotong', ['italic' => true, 'h' => 'right', 'border' => 'lrtb'])->paint($r, 2, 7, ['border' => 'lrtb'])->merge($r, 1, $r, 7);
                $s->num($r, 8, $tot['cut'], ['border' => 'lrtb', 'fmt' => 'min2', 'italic' => true]);
                $s->paint($r, 9, 11, ['border' => 'lrtb']);
                $r++;
            }
            $r++;   // jarak antar blok
            foreach ($tot as $k => $v) { $gAll[$k] = bcadd($gAll[$k], $v, 2); }
        }
        if ($groups) {
            $tt = ['bold' => true, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL SEMUA', $tt + ['fmt' => 'text', 'h' => 'right'])->paint($r, 2, 4, $tt + ['fmt' => 'text'])->merge($r, 1, $r, 4);
            $s->num($r, 5, $gAll['inv'], $tt);
            $s->paint($r, 6, 7, $tt + ['fmt' => 'text']);
            $s->num($r, 8, $gAll['pay'], $tt);
            $s->num($r, 9, $gAll['rem'], $tt);
            $s->paint($r, 10, 11, $tt + ['fmt' => 'text']);
            $s->height($r, 21);
            $r++;
            $s->set($r + 1, 1, 'Pembayaran = nominal invoice yang dilunasi (sebelum potongan PPh); baris bernilai minus = potongan PPh pada transaksi pembayaran itu. Sisa Piutang = nilai invoice dikurangi pembayaran.', ['size' => 9, 'italic' => true])->merge($r + 1, 1, $r + 1, 11);
        }
    }

    /**
     * Rekap piutang penjualan lampu, layout A–P: No, Tgl., No. Surat Jalan, Customer, Uraian (Nama Barang | Qty | Harga Satuan),
     * Total Piutang (= Σ Qty × Harga), Jatuh Tempo (hari), Tgl. Jatuh Tempo, Tgl. Bayar, Kode Bukti, Dibayar, Sisa, Status, Keterangan.
     * Satu surat jalan dengan beberapa barang = beberapa baris; data surat jalan hanya di baris pertamanya.
     * Baris yang pembayarannya tak terbaca (paid_known = 0) tidak dihitung dalam total dibayar/sisa.
     */
    private static function lampuSheet(Document $doc, array $rows, string $q, string $status): void
    {
        $s = $doc->add(new Sheet('Piutang Lampu'));
        $s->paper = 'legal';
        $s->widths([4.71, 11, 15, 32, 26, 7, 14, 16, 12, 11, 11, 11, 16, 16, 15, 28]);
        $s->set(1, 1, 'REKAP PIUTANG PENJUALAN LAMPU ' . strtoupper($doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, 16)->height(1, 23.25);
        $note = ['Per ' . self::longDate(date('Y-m-d'))];
        if ($q !== '') { $note[] = 'pencarian "' . $q . '"'; }
        if ($status !== '') { $note[] = ['open' => 'masih ada sisa', 'paid' => 'lunas', 'unknown' => 'perlu konfirmasi', 'late' => 'lewat jatuh tempo'][$status] ?? ''; }
        $s->set(2, 1, implode(' · ', $note), ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, 16);
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR, 'wrap' => true];
        // header dua tingkat: "Uraian" membawahi Nama Barang / Qty / Harga Satuan
        $top = [1 => 'No', 2 => 'Tgl.', 3 => 'No. Surat Jalan', 4 => 'Customer', 5 => 'Uraian', 8 => 'Total Piutang', 9 => 'Jatuh Tempo (hari)', 10 => 'Tgl. Jatuh Tempo',
            11 => 'Tgl. Bayar', 12 => 'Kode Bukti', 13 => 'Dibayar', 14 => 'Sisa', 15 => 'Status', 16 => 'Keterangan'];
        foreach ($top as $c => $t) {
            $s->set(4, $c, $t, $h);
        }
        $s->paint(4, 6, 7, $h)->merge(4, 5, 4, 7);
        foreach ([5 => 'Nama Barang', 6 => 'Qty', 7 => 'Harga Satuan'] as $c => $t) {
            $s->set(5, $c, $t, $h);
        }
        foreach (array_keys($top) as $c) {
            if ($c !== 5) {
                $s->paint(5, $c, $c, $h);
                $s->merge(4, $c, 5, $c);
            }
        }
        $s->height(4, 15)->height(5, 15);
        $s->repeatRows = [4, 5];
        $s->freezeRow = 5;
        $r = 6;
        $first = $r;
        $sumA = $sumP = $sumR = '0.00';
        $unk = 0;
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $today = date('Y-m-d');
        $payList = \App\Services\TxLinkService::invoicePayments(array_column($rows, 'id'));
        foreach ($rows as $i => $t) {
            $known = (int) $t['paid_known'] === 1;
            $rem = \App\Services\ForecastService::dropTiny(bcsub((string) $t['amount'], (string) $t['paid'], 2));
            $open = bccomp($rem, '0', 2) > 0;
            $stat = !$known ? 'Perlu konfirmasi' : (!$open ? 'Lunas' : (bccomp((string) $t['paid'], '0', 2) > 0 ? 'Sebagian' : 'Belum dibayar'));
            if ($known && $open && $t['due_date'] && $t['due_date'] < $today) { $stat .= ' · lewat tempo'; }
            $items = \App\Controllers\InvoiceController::itemsOf($t);
            $pays = self::lampuPays($t, $payList[(int) $t['id']] ?? []);
            $n = max(1, count($items), count($pays));
            $last = $r + $n - 1;

            $s->set($r, 1, (string) ($i + 1), $base + ['h' => 'center']);
            $s->date($r, 2, $t['invoice_date'], $base + ['h' => 'center']);
            $s->set($r, 3, $t['invoice_no'] ?? '', $base + ['wrap' => true]);
            $s->set($r, 4, $t['customer'], $base + ['wrap' => true]);
            if ($items) {
                $anyDisc = false;
                foreach ($items as $k => $it) {
                    $whole = bccomp((string) $it['qty'], bcadd((string) $it['qty'], '0', 0), 2) === 0;
                    $dl = \App\Controllers\InvoiceController::discountLabel($it);
                    if ($dl !== '') { $anyDisc = true; }
                    // kolom Excel tetap A–P: diskon ditulis di samping nama barang
                    $s->set($r + $k, 5, $it['name'] . ($dl !== '' ? ' (diskon ' . $dl . ')' : ''), $base + ['wrap' => true]);
                    $s->num($r + $k, 6, $it['qty'], $base + ['fmt' => $whole ? 'int' : 'acc2', 'h' => 'center']);
                    $s->num($r + $k, 7, $it['price'], $base + ['fmt' => 'acc2']);
                }
                $iLast = $r + count($items) - 1;
                // tanpa diskon: total = Σ Qty × Harga (rumus Excel); dengan diskon: nilai tetap dari sistem
                $s->num($r, 8, (string) $t['amount'], $base + ['fmt' => 'acc2'], $anyDisc ? null : 'SUMPRODUCT(ROUND(F' . $r . ':F' . $iLast . '*G' . $r . ':G' . $iLast . ',2))');
            } else {
                $s->set($r, 5, (string) ($t['description'] ?? ''), $base + ['wrap' => true]);
                $s->paint($r, 6, 7, $base);
                $s->num($r, 8, (string) $t['amount'], $base + ['fmt' => 'acc2']);
            }
            if ($t['due_days'] !== null) { $s->num($r, 9, (string) $t['due_days'], $base + ['fmt' => 'int', 'h' => 'center']); } else { $s->set($r, 9, (string) ($t['due_note'] ?? ''), $base + ['h' => 'center']); }
            $s->date($r, 10, $t['due_date'], $base + ['h' => 'center']);
            // satu pembayaran = satu baris: tgl. bayar, kode bukti, dan nominalnya sendiri
            foreach ($pays as $k => $p) {
                $s->date($r + $k, 11, $p['date'], $base + ['h' => 'center']);
                $s->set($r + $k, 12, $p['code'], $base + ['h' => 'center', 'wrap' => true]);
                if ($known) {
                    $s->num($r + $k, 13, $p['amount'], $base + ['fmt' => 'acc2']);
                } else {
                    $s->set($r + $k, 13, $k === 0 ? '?' : '', $base + ['h' => 'center']);
                }
            }
            if (!$pays) {
                $s->paint($r, 11, 12, $base);
                $known ? $s->num($r, 13, (string) $t['paid'], $base + ['fmt' => 'acc2']) : $s->set($r, 13, '?', $base + ['h' => 'center']);
            }
            // sisa & status = keadaan setelah pembayaran terakhir, jadi ditulis di baris pembayaran terakhir
            $rp = $r + max(0, count($pays) - 1);
            if ($known) {
                $s->num($rp, 14, $open ? $rem : '0.00', $base + ['fmt' => 'acc2']);
                $sumP = bcadd($sumP, (string) $t['paid'], 2);
                $sumR = bcadd($sumR, $open ? $rem : '0.00', 2);
            } else {
                $s->set($rp, 14, '?', $base + ['h' => 'center']);
                $unk++;
            }
            $s->set($rp, 15, $stat, $base + ['h' => 'center', 'wrap' => true, 'bold' => $stat !== 'Lunas', 'color' => $stat === 'Lunas' ? '000000' : 'C00000']);
            $s->set($r, 16, $t['note'] ?? '', $base + ['wrap' => true]);
            // baris lanjutan (barang/pembayaran berikutnya): sel yang tak terisi tetap berbingkai
            for ($k = $r + 1; $k <= $last; $k++) {
                $s->paint($k, 1, 4, $base)->paint($k, 8, 10, $base)->paint($k, 14, 16, $base);
                if ($k - $r >= max(1, count($items))) { $s->paint($k, 5, 7, $base); }
                if ($k - $r >= count($pays)) { $s->paint($k, 11, 13, $base); }
            }
            for ($k = $r; $k < $last; $k++) { $s->keep($k); }
            $sumA = bcadd($sumA, (string) $t['amount'], 2);
            $r = $last + 1;
        }
        if ($rows) {
            // kolom tidak menyempit: lebar mengikuti isi terpanjang agar tanggal, nomor, dan kode tidak turun baris
            foreach ([2 => 14, 3 => 24, 4 => 46, 5 => 40, 6 => 10, 7 => 18, 8 => 18, 9 => 12, 10 => 14, 11 => 14, 12 => 28, 13 => 18, 14 => 18, 15 => 24, 16 => 40] as $c => $max) {
                $s->fit($c, $first, $r - 1, $max);
            }
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL', $tot + ['h' => 'center', 'fmt' => 'text'])->paint($r, 2, 7, $tot + ['fmt' => 'text'])->merge($r, 1, $r, 7);
            $s->num($r, 8, $sumA, $tot, 'SUM(H' . $first . ':H' . ($r - 1) . ')');
            $s->paint($r, 9, 12, $tot + ['fmt' => 'text']);
            $s->num($r, 13, $sumP, $tot, 'SUM(M' . $first . ':M' . ($r - 1) . ')');
            $s->num($r, 14, $sumR, $tot, 'SUM(N' . $first . ':N' . ($r - 1) . ')');
            $s->paint($r, 15, 16, $tot + ['fmt' => 'text']);
            $s->height($r, 21);
            if ($unk > 0) {
                $s->set($r + 2, 1, $unk . ' baris berstatus "Perlu konfirmasi" (pembayaran di Excel tidak terbaca, #REF!) tidak dihitung dalam total Dibayar dan Sisa.', ['size' => 10, 'italic' => true])->merge($r + 2, 1, $r + 2, 16);
            }
        }
    }

    /**
     * Rincian pembayaran satu piutang lampu, urut tanggal: penerimaan lewat menu Transaksi (invoice_payments) ditambah
     * sisa nilai "Dibayar" di luar itu (tautan langsung pay_tx_id / kode lama Excel / isian manual) dengan pay_ref & paid_date.
     * @param list<array{date:?string,code:string,amount:string}> $via
     * @return list<array{date:?string,code:string,amount:string}>
     */
    private static function lampuPays(array $t, array $via): array
    {
        $sumVia = '0.00';
        foreach ($via as $p) {
            $sumVia = bcadd($sumVia, $p['amount'], 2);
        }
        $other = bcsub((string) $t['paid'], $sumVia, 2);
        $ref = trim((string) ($t['pay_ref'] ?? ''));
        $refNew = $ref !== '' && !in_array($ref, array_column($via, 'code'), true);
        if (bccomp($other, '0.004', 3) > 0 || $refNew) {
            $via[] = ['date' => $t['paid_date'] ?: null, 'code' => $refNew ? $ref : '', 'amount' => bccomp($other, '0', 2) > 0 ? $other : '0.00'];
        }
        $idx = array_keys($via);
        usort($idx, static fn($a, $b) => [$via[$a]['date'] === null ? 0 : 1, (string) $via[$a]['date'], $a] <=> [$via[$b]['date'] === null ? 0 : 1, (string) $via[$b]['date'], $b]);
        return array_map(static fn($k) => $via[$k], $idx);
    }

    /* ================= HUTANG ================= */
    /**
     * Rekap satu jenis hutang (Usaha / Direksi / Lain-lain) sesuai tab & filter menu Hutang, layout A–N: No, Tgl., No. Ref, Supplier,
     * Keterangan, Rekening Sumber, Nominal, Jatuh Tempo, Tgl. Bayar, Kode Bukti, Dibayar, Sisa, Status, Catatan.
     * Hutang Direksi: F = Rekening Penerima, H = Lama Pinjaman ("N hari" sejak tanggal setoran sampai hari ini / pelunasan).
     * Satu pembayaran = satu baris (dicatat lewat menu Transaksi); sisa & status ditulis di baris pembayaran terakhir.
     */
    private static function debts(Document $doc, Request $req): void
    {
        $f = \App\Controllers\DebtController::filtersFrom($req);
        $rows = \App\Services\DebtService::listAll($f, self::MAX_ROWS);
        if (count($rows) > self::MAX_ROWS) {
            throw new HttpException('Data terlalu banyak untuk dicetak sekaligus. Persempit filter.', 422);
        }
        $cat = \App\Services\DebtService::CATEGORIES[$f['category']];
        $doc->title = $cat;
        $doc->slug = 'cashflow-' . str_replace(' ', '-', strtolower($cat));
        $who = ['usaha' => 'Supplier', 'direksi' => 'Direksi', 'lain' => 'Pihak'][$f['category']];
        $loan = \App\Services\DebtService::isLoan($f['category']);

        $s = $doc->add(new Sheet($cat));
        $s->paper = 'legal';
        $s->widths([4.71, 11, 14, 26, 32, 16, 16, 11, 11, 14, 16, 16, 14, 24]);
        $s->set(1, 1, 'REKAP ' . strtoupper($cat) . ' ' . strtoupper($doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, 14)->height(1, 23.25);
        $note = ['Per ' . self::longDate(\App\Services\ReminderService::today())];
        if ($f['q'] !== '') { $note[] = 'pencarian "' . $f['q'] . '"'; }
        if ($f['status'] !== '') {
            $note[] = ['open' => 'belum lunas', 'belum' => 'belum dibayar', 'sebagian' => 'dibayar sebagian', 'lunas' => 'lunas', 'terlambat' => 'terlambat', 'batal' => 'dibatalkan'][$f['status']];
        }
        if ($f['due_from'] !== '' || $f['due_to'] !== '') { $note[] = 'jatuh tempo ' . self::period(['from' => $f['due_from'], 'to' => $f['due_to']]); }
        if ($f['date_from'] !== '' || $f['date_to'] !== '') { $note[] = 'tanggal hutang ' . self::period(['from' => $f['date_from'], 'to' => $f['date_to']]); }
        $s->set(2, 1, implode(' · ', $note), ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, 14);
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR, 'wrap' => true];
        foreach (['No', 'Tgl.', 'No. Ref', $who, 'Keterangan', $loan ? 'Rekening Penerima' : 'Rekening Sumber', 'Nominal', $loan ? 'Lama Pinjaman' : 'Jatuh Tempo', 'Tgl. Bayar', 'Kode Bukti', 'Dibayar', 'Sisa', 'Status', 'Catatan'] as $i => $t) {
            $s->set(4, $i + 1, $t, $h);
        }
        $s->height(4, 30);
        $s->repeatRows = [4, 4];
        $s->freezeRow = 4;
        $r = 5;
        $first = $r;
        $sumA = $sumP = $sumR = '0.00';
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $payList = self::debtPays(array_map(static fn($t) => (int) $t['id'], $rows));
        foreach ($rows as $i => $t) {
            $void = $t['voided_at'] !== null;
            $stat = $void ? 'Dibatalkan' : ['lunas' => 'Lunas', 'sebagian' => 'Sebagian', 'belum' => 'Belum dibayar'][$t['status']];
            if (!$void && !$loan && $t['due'] && $t['due']['status'] === 'late') { $stat .= ' · lewat tempo'; }
            $pays = $payList[(int) $t['id']] ?? [];
            $last = $r + max(1, count($pays)) - 1;

            $s->set($r, 1, (string) ($i + 1), $base + ['h' => 'center']);
            $s->date($r, 2, $t['debt_date'], $base + ['h' => 'center']);
            $s->set($r, 3, $t['ref_no'] ?? '', $base + ['wrap' => true]);
            $s->set($r, 4, $t['supplier'], $base + ['wrap' => true]);
            $s->set($r, 5, $t['description'] ?? '', $base + ['wrap' => true]);
            $s->set($r, 6, $t['source_account'] ?? '', $base + ['wrap' => true]);
            $s->num($r, 7, (string) $t['amount'], $base + ['fmt' => 'acc2']);
            if ($loan) {
                $s->set($r, 8, $t['loan_days'] !== null ? $t['loan_days'] . ' hari' : '', $base + ['h' => 'center']);
            } else {
                $s->date($r, 8, $t['due_date'], $base + ['h' => 'center']);
            }
            foreach ($pays as $k => $p) {
                $s->date($r + $k, 9, $p['date'], $base + ['h' => 'center']);
                $s->set($r + $k, 10, $p['code'], $base + ['h' => 'center', 'wrap' => true]);
                $s->num($r + $k, 11, $p['amount'], $base + ['fmt' => 'acc2']);
            }
            if (!$pays) {
                $s->paint($r, 9, 10, $base);
                $s->num($r, 11, $t['paid'], $base + ['fmt' => 'acc2']);
            }
            // sisa & status = keadaan setelah pembayaran terakhir
            $s->num($last, 12, $t['remaining'], $base + ['fmt' => 'acc2']);
            $s->set($last, 13, $stat, $base + ['h' => 'center', 'wrap' => true, 'bold' => $stat !== 'Lunas', 'color' => $stat === 'Lunas' ? '000000' : 'C00000']);
            $s->set($r, 14, $t['note'] ?? '', $base + ['wrap' => true]);
            for ($k = $r + 1; $k <= $last; $k++) {
                $s->paint($k, 1, 8, $base)->paint($k, 12, 14, $base);
            }
            for ($k = $r; $k < $last; $k++) { $s->keep($k); }
            $sumA = bcadd($sumA, (string) $t['amount'], 2);
            $sumP = bcadd($sumP, $t['paid'], 2);
            $sumR = bcadd($sumR, $t['remaining'], 2);
            $r = $last + 1;
        }
        if ($rows) {
            foreach ([2 => 14, 3 => 24, 4 => 40, 5 => 46, 6 => 24, 7 => 18, 8 => 14, 9 => 14, 10 => 28, 11 => 18, 12 => 18, 13 => 32, 14 => 40] as $c => $max) {
                $s->fit($c, $first, $r - 1, $max);
            }
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL', $tot + ['h' => 'center', 'fmt' => 'text'])->paint($r, 2, 6, $tot + ['fmt' => 'text'])->merge($r, 1, $r, 6);
            $s->num($r, 7, $sumA, $tot, 'SUM(G' . $first . ':G' . ($r - 1) . ')');
            $s->paint($r, 8, 10, $tot + ['fmt' => 'text']);
            $s->num($r, 11, $sumP, $tot, 'SUM(K' . $first . ':K' . ($r - 1) . ')');
            $s->num($r, 12, $sumR, $tot, 'SUM(L' . $first . ':L' . ($r - 1) . ')');
            $s->paint($r, 13, 14, $tot + ['fmt' => 'text']);
            $s->height($r, 21);
        }
    }

    /** Kepala Rekap/Kartu Hutang: judul + keterangan jenis & bulan. @return array{0:Sheet,1:array,2:array} [lembar, data, gaya judul kolom] */
    private static function debtMonthSheet(Document $doc, Request $req, string $title, array $widths, array $cols): array
    {
        $f = \App\Controllers\DebtController::filtersFrom($req);
        $data = \App\Services\DebtLedgerService::month($f['category'], $req->str('month'), mb_substr($req->str('supplier'), 0, 160));
        $cat = \App\Services\DebtService::CATEGORIES[$f['category']];
        $label = self::monthLabel($data['month']);
        $doc->title = $title . ' ' . $cat . ' ' . $label;
        $doc->slug = 'cashflow-' . str_replace(' ', '-', strtolower($title)) . '-' . $data['month'];
        $n = count($cols);
        $s = $doc->add(new Sheet($title));
        $s->paper = 'legal';
        $s->widths($widths);
        $s->set(1, 1, strtoupper($title . ' ' . preg_replace('/^Hutang /', '', $cat) . ' ' . $doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, $n)->height(1, 23.25);
        $s->set(2, 1, 'Bulan ' . $label, ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, $n);
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR, 'wrap' => true];
        foreach ($cols as $i => $t) {
            $s->set(4, $i + 1, $t, $h);
        }
        $s->height(4, 30);
        $s->repeatRows = [4, 4];
        $s->freezeRow = 4;
        return [$s, $data, $h];
    }

    private static function debtRecap(Document $doc, Request $req): void
    {
        [$s, $data] = self::debtMonthSheet($doc, $req, 'Rekap Hutang', [5, 40, 20, 20, 20, 14, 20], ['No', 'Supplier / Pihak', 'Saldo Awal', 'Hutang Baru', 'Pembayaran', 'Pembulatan', 'Saldo Akhir']);
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $num = $base + ['fmt' => 'acc2'];
        $r = 5;
        foreach ($data['rows'] as $i => $row) {
            $s->set($r, 1, (string) ($i + 1), $base + ['h' => 'center']);
            $s->set($r, 2, $row['supplier'], $base + ['wrap' => true]);
            foreach ([3 => 'opening', 4 => 'add', 5 => 'pay', 6 => 'round', 7 => 'closing'] as $c => $k) {
                $s->num($r, $c, $row[$k], $num);
            }
            $r++;
        }
        if ($data['rows']) {
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL', $tot + ['h' => 'center', 'fmt' => 'text'])->paint($r, 2, 2, $tot + ['fmt' => 'text'])->merge($r, 1, $r, 2);
            foreach ([3 => ['opening', 'C'], 4 => ['add', 'D'], 5 => ['pay', 'E'], 6 => ['round', 'F'], 7 => ['closing', 'G']] as $c => [$k, $col]) {
                $s->num($r, $c, $data['tot'][$k], $tot, 'SUM(' . $col . '5:' . $col . ($r - 1) . ')');
            }
            $s->height($r, 21);
        } else {
            $s->set(5, 1, 'Tidak ada hutang pada bulan ini.', ['italic' => true])->merge(5, 1, 5, 7);
        }
    }

    private static function debtCard(Document $doc, Request $req): void
    {
        [$s, $data] = self::debtMonthSheet($doc, $req, 'Kartu Hutang', [13, 22, 46, 20, 20, 20], ['Tanggal', 'No. Ref / Kode Bukti', 'Keterangan', 'Hutang', 'Pembayaran', 'Saldo']);
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $num = $base + ['fmt' => 'acc2'];
        $bold = ['bold' => true, 'border' => 'lrtb'];
        $r = 5;
        foreach ($data['rows'] as $row) {
            $s->set($r, 1, $row['supplier'], $bold + ['fill' => self::HDR])->paint($r, 2, 6, $bold + ['fill' => self::HDR])->merge($r, 1, $r, 6);
            $s->keep($r);
            $r++;
            $s->set($r, 1, 'Saldo awal', $bold + ['h' => 'right'])->paint($r, 2, 5, $bold)->merge($r, 1, $r, 5);
            $s->num($r, 6, $row['opening'], $bold + ['fmt' => 'acc2']);
            $s->keep($r);
            $r++;
            foreach ($row['entries'] as $e) {
                $s->date($r, 1, $e['date'], $base + ['h' => 'center']);
                $s->set($r, 2, $e['ref'], $base + ['wrap' => true]);
                $s->set($r, 3, $e['desc'], $base + ['wrap' => true]);
                $s->num($r, 4, $e['type'] === 'debt' ? $e['add'] : null, $num);
                $s->num($r, 5, $e['type'] === 'debt' ? null : ($e['type'] === 'pay' ? $e['pay'] : $e['round']), $num);
                $s->num($r, 6, $e['balance'], $num);
                $r++;
            }
            $tt = $bold + ['fmt' => 'acc2', 'fill' => self::CYAN];
            $s->set($r, 1, 'Saldo akhir ' . $row['supplier'], $tt + ['fmt' => 'text', 'h' => 'right'])->paint($r, 2, 3, $tt + ['fmt' => 'text'])->merge($r, 1, $r, 3);
            $s->num($r, 4, $row['add'], $tt);
            $s->num($r, 5, bcadd($row['pay'], $row['round'], 2), $tt);
            $s->num($r, 6, $row['closing'], $tt);
            $r += 2;
        }
        if (!$data['rows']) {
            $s->set(5, 1, 'Tidak ada hutang pada bulan ini.', ['italic' => true])->merge(5, 1, 5, 6);
        }
    }

    /**
     * Pembayaran per hutang, urut tanggal: baris debt_payments yang dihitung dalam "Dibayar" (transaksinya tidak dibatalkan,
     * atau baris lama hasil impor tanpa transaksi). Kode bukti = kode voucher transaksi pembayarannya.
     * @return array<int, list<array{date:?string,code:string,amount:string}>>
     */
    private static function debtPays(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = Db::all(
                'SELECT p.debt_id, p.pay_date, p.amount, t.id AS tx_id, t.voucher_code FROM debt_payments p LEFT JOIN transactions t ON t.id = p.transaction_id
                 WHERE p.debt_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND (p.transaction_id IS NULL OR t.voided_at IS NULL)
                 ORDER BY (p.pay_date IS NULL), p.pay_date, p.id',
                $chunk
            );
            foreach ($rows as $p) {
                $code = $p['tx_id'] !== null ? ((string) $p['voucher_code'] !== '' ? (string) $p['voucher_code'] : '#' . $p['tx_id']) : '';
                $out[(int) $p['debt_id']][] = ['date' => $p['pay_date'], 'code' => $code, 'amount' => (string) $p['amount']];
            }
        }
        return $out;
    }

    /* ================= PROYEKSI ================= */
    private static function forecast(Document $doc, Request $req): void
    {
        $bank = '0.00';
        $asOf = LedgerService::lastTxDate();
        $acc = LedgerService::accounts(null, true);
        foreach ($acc as $a) {
            if ($a['kind'] === 'bank' && $a['balance_mode'] === 'asset') {
                $bank = bcadd($bank, $a['balance'], 2);
            }
        }
        $items = \App\Services\TxLinkService::forecastItems();
        if ($req->str('riwayat') !== '1') {
            // item selesai (lunas/diterima/diakhiri, nilai 0) tidak tampil di daftar/cetak, begitu pula bulannya; "Tampilkan riwayat" mencetaknya
            $items = array_values(array_filter($items, static fn($i) => !\App\Services\ForecastService::isDone($i)));
        }
        // "Tutup bulan" Proyeksi: akun selain Super Admin hanya mencetak item dalam rentang yang dikunci. Saldo proyeksi tetap berantai dari SEMUA item
        // (sama dengan layar), hanya baris di luar rentang yang tidak dicetak.
        $lockFrom = $lockTo = null;
        if (Filters::tutupBerlaku(Filters::TUTUP_PROYEKSI_KEY)) {
            [$lockFrom, $lockTo] = Filters::tutupPeriode(Filters::TUTUP_PROYEKSI_KEY);
        }
        $inLock = static fn($i) => $lockFrom === null || \App\Services\ForecastService::inPeriod($i, $lockFrom, $lockTo);
        $s = $doc->add(new Sheet('Proyeksi Cashflow'));
        $s->paper = 'legal';
        $s->widths([16, 78, 30, 24, 24, 28]);
        $dates = [];
        foreach (array_filter($items, $inLock) as $it) {
            $dates[] = $it['expected_date'] ?: $it['period_month'] . '-01';
        }
        sort($dates);
        $sub = $dates ? 'TGL. ' . strtoupper(self::longDate($dates[0])) . ' SD ' . strtoupper(self::longDate(date('Y-m-t', strtotime((string) end($dates))))) : 'BELUM ADA ITEM PROYEKSI';
        $r = self::banner($s, $doc, 6, 'ESTIMASI PENGELUARAN DAN DANA', $sub, 1, 1);
        $h = self::hdr(['font' => 'Calibri']);
        foreach (['Tanggal', 'KETERANGAN', 'REKENING PENDEBETAN', 'PENERIMAAN', 'PENGELUARAN', 'SALDO PROYEKSI'] as $i => $t) {
            $s->set($r, 1 + $i, $t, $h);
        }
        $s->height($r, 24);
        $s->repeatRows = [$r, $r];
        $s->freezeRow = $r;
        $r++;
        $r = self::fundBlock($s, $r, 1, 5, 6, $acc);
        if ($asOf) {
            $s->set($r, 1, 'Saldo bank per ' . self::longDate($asOf) . ' menjadi saldo awal proyeksi. Item di bawah adalah estimasi, bukan transaksi aktual.', ['size' => 10, 'italic' => true])->merge($r, 1, $r, 6);
            $r++;
        }
        $months = [];
        foreach ($items as $it) {
            $months[$it['period_month']][] = $it;
        }
        ksort($months);
        $bal = $bank;
        $base = ['border' => 'lrtb'];
        foreach ($months as $ym => $list) {
            $cin = '0.00';
            $cout = '0.00';
            foreach ($list as $it) {   // saldo berantai: seluruh item yang ikut dihitung bulan ini (aktif, tidak dicentang), juga yang tidak dicetak
                if (\App\Services\ForecastService::counts($it)) {
                    if ($it['direction'] === 'in') { $cin = bcadd($cin, (string) $it['eff'], 2); } else { $cout = bcadd($cout, (string) $it['eff'], 2); }
                }
            }
            $list = array_values(array_filter($list, $inLock));
            if (!$list) {
                $bal = bcadd(bcsub($bal, $cout, 2), $cin, 2);
                continue;
            }
            $r++;
            $ty = ['size' => 16, 'bold' => true, 'fill' => self::YELLOW, 'border' => 'lrtb'];
            $s->set($r, 2, strtoupper(self::monthLabel($ym)), $ty)->paint($r, 1, 6, $ty)->height($r, 21)->keep($r);
            $r++;
            $first = $r;
            $in = '0.00';
            $out = '0.00';
            foreach ($list as $it) {
                $isIn = $it['direction'] === 'in';
                $act = \App\Services\ForecastService::counts($it);   // aktif dan tidak dicentang "tidak ikut dihitung"
                $off = (int) ($it['calc_off'] ?? 0) === 1;
                $fill = $isIn ? self::PINK : null;
                $st = $base + ['fill' => $fill];
                $s->date($r, 1, $it['expected_date'], $st + ['h' => 'center']);
                $real = bccomp((string) $it['realized'], '0', 2) > 0 || ($it['status'] ?? '') === 'diakhiri'
                    ? ' (estimasi ' . money($it['amount']) . ', ' . ($isIn ? 'diterima ' : 'dibayar ') . money($it['realized']) . ', sisa ' . money($it['left'] ?? '0') . (($it['status'] ?? '') === 'diakhiri' ? ' — Selesai, Sisa Diakhiri ' . fmt_date($it['closed_at']) : '') . ')' : '';
                $s->set($r, 2, $it['description'] . $real . ($act ? '' : ($off ? ' (tidak ikut dihitung)' : ' (nonaktif — tidak dihitung)')), $st + ['wrap' => true, 'italic' => !$act]);
                $s->set($r, 3, $it['account_hint'] ?? '', $st + ['h' => 'center', 'wrap' => true]);
                $s->num($r, 4, $isIn ? (string) $it['eff'] : null, $st + ['fmt' => 'acc2']);
                $s->num($r, 5, !$isIn ? (string) $it['eff'] : null, $st + ['fmt' => 'acc2']);
                $s->set($r, 6, null, $st);
                if ($act) {
                    if ($isIn) { $in = bcadd($in, (string) $it['eff'], 2); } else { $out = bcadd($out, (string) $it['eff'], 2); }
                }
                $r++;
            }
            $bal = bcadd(bcsub($bal, $cout, 2), $cin, 2);
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2', 'size' => 12];
            $s->set($r, 1, 'TOTAL ' . strtoupper(self::monthLabel($ym)), $tot + ['fmt' => 'text', 'h' => 'right'])->paint($r, 2, 3, $tot + ['fmt' => 'text'])->merge($r, 1, $r, 3);
            $s->num($r, 4, $in, $tot, 'SUM(D' . $first . ':D' . ($r - 1) . ')');
            $s->num($r, 5, $out, $tot, 'SUM(E' . $first . ':E' . ($r - 1) . ')');
            $s->num($r, 6, $bal, $tot + ['fmt' => 'bal2']);
            $s->height($r, 21);
            $r++;
        }
    }

    /* ================= DASHBOARD ================= */
    private static function dashboard(Document $doc, Request $req): void
    {
        $f = Filters::dashboard($req);
        $b = LedgerService::dashboardBundle($f, 8);
        $sum = $b['summary'];
        $s = $doc->add(new Sheet('Ringkasan'));
        $s->paper = 'legal';
        $s->widths([2.71, 46, 24, 24, 24, 26, 26]);
        $accName = !empty($f['account']) ? (string) Db::val('SELECT name FROM accounts WHERE id = ?', [(int) $f['account']]) : '';
        $r = self::banner($s, $doc, 7, 'RINGKASAN CASHFLOW ' . strtoupper($doc->company), 'PERIODE: ' . (!empty($f['from']) ? strtoupper(self::longDate($f['from']) . ' SD ' . self::longDate($f['to'])) : 'SELURUH DATA') . ($accName !== '' ? ' · REKENING: ' . strtoupper($accName) : ''), 1, 2);
        $base = ['border' => 'lrtb'];
        $hdr = self::hdr(['font' => 'Calibri']);
        $title = static function (Sheet $s, int $r, string $t): void {
            $ty = ['font' => 'Comic Sans MS', 'size' => 14, 'bold' => true, 'fill' => self::YELLOW, 'border' => 'lrtb'];
            $s->set($r, 2, $t, $ty)->paint($r, 2, 7, $ty)->merge($r, 2, $r, 7)->height($r, 22.5)->keep($r);
        };

        // 1. posisi rekening
        $r++;
        $title($s, $r++, 'POSISI REKENING (per ' . (!empty($f['to']) ? self::longDate($f['to']) : 'transaksi terakhir') . ')');
        foreach (['Rekening', 'Jenis', 'Saldo', 'Limit', 'Sisa limit'] as $i => $t) {
            $s->set($r, 2 + $i, $t, $hdr);
        }
        $s->height($r, 24)->keep($r);
        $r++;
        foreach (LedgerService::accounts($f['to'] ?? null, true) as $a) {
            if (!empty($f['account']) && (int) $a['id'] !== (int) $f['account']) {
                continue;
            }
            $s->set($r, 2, $a['name'], $base);
            $s->set($r, 3, $a['balance_mode'] === 'liability' ? 'Pinjaman' : ($a['kind'] === 'facility' ? 'Fasilitas' : 'Bank'), $base + ['h' => 'center']);
            $s->num($r, 4, $a['balance_mode'] === 'liability' ? bcmul((string) $a['balance'], '-1', 2) : $a['balance'], $base + ['fmt' => 'bal2']);   // pinjaman: minus = masih berutang
            $s->num($r, 5, $a['credit_limit'] !== null ? (string) $a['credit_limit'] : null, $base + ['fmt' => 'acc2']);
            $s->num($r, 6, $a['remaining'] ?? null, $base + ['fmt' => 'bal2']);
            $r++;
        }

        // 2. rekonsiliasi
        $r++;
        $title($s, $r++, 'REKONSILIASI PERIODE');
        $recon = [
            ['Saldo awal periode', $sum['opening'], false],
            ['(+) Mutasi masuk usaha', $sum['ops_in'], false],
            ['(−) Mutasi keluar usaha', $sum['ops_out'], false],
            ['(=) Arus kas bersih usaha', $sum['ops_net'], true],
            ['(+/−) Pembiayaan & transfer (neto)', bcadd($sum['fin_net'], $sum['transfer_net'], 2), false],
            ['(=) SALDO AKHIR', $sum['closing'], true],
        ];
        foreach ($recon as [$label, $val, $bold]) {
            $st = $base + ['bold' => $bold, 'fill' => $bold ? self::CYAN : null];
            $s->set($r, 2, $label, $st)->paint($r, 3, 3, $st);
            $s->num($r, 4, $val, $st + ['fmt' => 'bal2']);
            $r++;
        }
        $s->set($r, 2, 'Pembiayaan (pinjaman/hutang bank) dan pindah dana antar rekening tidak dihitung sebagai mutasi masuk/keluar usaha agar tidak terhitung ganda.', ['size' => 10, 'italic' => true])->merge($r, 2, $r, 7);
        $r++;

        // 3. bulanan
        if ($b['monthly']) {
            $r++;
            $title($s, $r++, 'MUTASI MASUK vs MUTASI KELUAR PER BULAN');
            foreach (['Bulan', 'Mutasi masuk usaha', 'Mutasi keluar usaha', 'Arus kas bersih', 'Pembiayaan & transfer', 'Saldo akhir'] as $i => $t) {
                $s->set($r, 2 + $i, $t, $hdr);
            }
            $s->height($r, 24)->keep($r);
            $r++;
            $first = $r;
            $ti = $to = $tn = $tf = '0.00';
            foreach ($b['monthly'] as $m) {
                $s->set($r, 2, self::monthLabel($m['ym']), $base);
                $s->num($r, 3, $m['ops_in'], $base + ['fmt' => 'acc2']);
                $s->num($r, 4, $m['ops_out'], $base + ['fmt' => 'acc2']);
                $s->num($r, 5, $m['ops_net'], $base + ['fmt' => 'bal2']);
                $s->num($r, 6, $m['fin_net'], $base + ['fmt' => 'bal2']);
                $s->num($r, 7, $m['closing'], $base + ['fmt' => 'bal2']);
                $ti = bcadd($ti, $m['ops_in'], 2);
                $to = bcadd($to, $m['ops_out'], 2);
                $tn = bcadd($tn, $m['ops_net'], 2);
                $tf = bcadd($tf, $m['fin_net'], 2);
                $r++;
            }
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
            $s->set($r, 2, 'TOTAL', $tot);
            $s->num($r, 3, $ti, $tot, 'SUM(C' . $first . ':C' . ($r - 1) . ')');
            $s->num($r, 4, $to, $tot, 'SUM(D' . $first . ':D' . ($r - 1) . ')');
            $s->num($r, 5, $tn, $tot + ['fmt' => 'bal2'], 'SUM(E' . $first . ':E' . ($r - 1) . ')');
            $s->num($r, 6, $tf, $tot + ['fmt' => 'bal2'], 'SUM(F' . $first . ':F' . ($r - 1) . ')');
            $s->num($r, 7, $sum['closing'], $tot + ['fmt' => 'bal2']);
            $s->height($r, 21);
            $r++;
        }

        // 4. komposisi pengeluaran
        if ($b['breakdown']) {
            $r++;
            $title($s, $r++, 'KOMPOSISI PENGELUARAN USAHA (per kategori)');
            foreach (['Kategori', 'Total mutasi keluar', '% dari total'] as $i => $t) {
                $s->set($r, 2 + $i, $t, $hdr);
            }
            $s->height($r, 24)->keep($r);
            $r++;
            $grand = '0.00';
            foreach ($b['breakdown'] as $x) {
                $grand = bcadd($grand, $x['total'], 2);
            }
            foreach ($b['breakdown'] as $x) {
                $pct = bccomp($grand, '0', 2) > 0 ? bcmul(bcdiv($x['total'], $grand, 6), '100', 2) : '0.00';
                $s->set($r, 2, $x['label'], $base);
                $s->num($r, 3, $x['total'], $base + ['fmt' => 'acc2']);
                $s->num($r, 4, $pct, $base + ['fmt' => 'acc2']);
                $r++;
            }
        }
    }

    /* ================= JURNAL: Jurnal Umum, Buku Besar, Neraca Saldo ================= */
    private static function jrHead(Sheet $s, Document $doc, array $cols, string $title, string $sub, array $pending): int
    {
        $n = count($cols);
        $s->paper = 'legal';
        $s->set(1, 1, strtoupper($title) . ' ' . strtoupper($doc->company), ['size' => 14, 'bold' => true, 'h' => 'center'])->merge(1, 1, 1, $n)->height(1, 23.25);
        $s->set(2, 1, $sub, ['size' => 10, 'italic' => true, 'h' => 'center'])->merge(2, 1, 2, $n);
        // angka belum lengkap selama masih ada catatan tanpa akun: tulis di kertasnya, bukan hanya di layar
        if ($pending['n'] > 0) {
            $s->set(3, 1, 'Belum lengkap: ' . $pending['n'] . ' catatan belum dijurnal karena akunnya belum dipetakan (masuk ' . money($pending['in']) . ', keluar ' . money($pending['out']) . ').', ['size' => 10, 'bold' => true, 'color' => 'C00000', 'h' => 'center'])->merge(3, 1, 3, $n);
        }
        $h = ['font' => 'Calibri', 'size' => 10, 'bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR, 'wrap' => true];
        foreach ($cols as $i => $t) {
            $s->set(4, $i + 1, $t, $h);
        }
        $s->height(4, 20);
        $s->repeatRows = [4, 4];
        $s->freezeRow = 4;
        return 5;
    }

    private static function generalJournal(Document $doc, Request $req, bool $memorial = false): void
    {
        set_time_limit(120);
        [$from, $to] = \App\Controllers\JournalController::periodFrom($req);
        $src = $req->str('src');
        $src = isset(\App\Services\JournalService::SRC_LABEL[$src]) ? $src : '';
        $q = mb_substr($req->str('q'), 0, 100);
        $src = $memorial ? 'manual' : $src;
        $title = $memorial ? 'Jurnal Memorial' : 'Jurnal Umum';
        $list = \App\Services\JournalService::listing($from, $to, $src, $q);
        if (!$list['rows']) {
            return;
        }
        if (count($list['rows']) > self::MAX_ROWS / 3) {
            throw new HttpException('Data terlalu banyak untuk dicetak sekaligus. Persempit periode.', 422);
        }
        $coa = \App\Services\JournalService::coa();
        $note = ['Periode ' . self::period(['from' => $from, 'to' => $to])];
        if ($src !== '' && !$memorial) { $note[] = 'sumber ' . \App\Services\JournalService::SRC_LABEL[$src]; }
        if ($q !== '') { $note[] = 'pencarian "' . $q . '"'; }
        $s = $doc->add(new Sheet($title));
        $s->widths([12, 15, 10, 36, 40, 20, 20]);
        $r = self::jrHead($s, $doc, ['Tanggal', 'No. Bukti', 'Kode Akun', 'Nama Akun', 'Keterangan', 'Debit', 'Kredit'], $title, implode(' · ', $note), $memorial ? ['n' => 0] : $list['pending']);
        $first = $r;
        $base = ['border' => 'lrtb', 'v' => 'top'];
        foreach ($list['rows'] as $e) {
            $start = $r;
            foreach ($e['lines'] as $k => $l) {
                $c = $coa[$l['coa']] ?? null;
                $cr = bccomp($l['c'], '0', 2) > 0;
                $s->date($r, 1, $k === 0 ? $e['date'] : null, $base + ['h' => 'center']);
                $s->set($r, 2, $k === 0 ? (string) $e['code'] : '', $base);
                $s->set($r, 3, $c['code'] ?? '?', $base + ['h' => 'center']);
                // akun kredit dijorokkan, seperti penulisan jurnal pada umumnya
                $s->set($r, 4, ($cr ? '      ' : '') . ($c['name'] ?? '(akun dihapus)'), $base + ['wrap' => true]);
                $memo = (string) ($l['memo'] ?? '');
                $s->set($r, 5, $k === 0 ? (string) $e['desc'] : ($memo !== $e['desc'] ? $memo : ''), $base + ['wrap' => true]);
                $s->num($r, 6, bccomp($l['d'], '0', 2) > 0 ? $l['d'] : null, $base + ['fmt' => 'acc2']);
                $s->num($r, 7, $cr ? $l['c'] : null, $base + ['fmt' => 'acc2']);
                $r++;
            }
            for ($k = $start; $k < $r - 1; $k++) { $s->keep($k); }
        }
        $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
        $s->set($r, 1, 'TOTAL (' . count($list['rows']) . ' jurnal)', ['h' => 'center', 'fmt' => 'text'] + $tot)->paint($r, 2, 5, ['fmt' => 'text'] + $tot)->merge($r, 1, $r, 5);
        $s->num($r, 6, $list['debit'], $tot, 'SUM(F' . $first . ':F' . ($r - 1) . ')');
        $s->num($r, 7, $list['credit'], $tot, 'SUM(G' . $first . ':G' . ($r - 1) . ')');
        $s->orient = 'landscape';
    }

    /** Bukti memorial satu jurnal: kepala, baris akun debit/kredit, terbilang, dan kolom tanda tangan. */
    private static function memorialVoucher(Document $doc, Request $req): void
    {
        $e = Db::one('SELECT e.*, u.full_name AS created_name FROM journal_entries e LEFT JOIN users u ON u.id = e.created_by WHERE e.id = ?', [$req->int('id')]);
        if (!$e) {
            throw new HttpException('Jurnal tidak ditemukan.', 404);
        }
        $lines = Db::all('SELECT l.*, c.code AS coa_code, c.name AS coa_name FROM journal_lines l LEFT JOIN coa_accounts c ON c.id = l.coa_id WHERE l.entry_id = ? ORDER BY l.line_no', [(int) $e['id']]);
        $s = $doc->add(new Sheet('Bukti Memorial'));
        $s->widths([11, 30, 26, 17, 17]);
        $s->orient = 'portrait';
        $s->set(1, 1, strtoupper($doc->company), ['size' => 12, 'bold' => true])->merge(1, 1, 1, 5);
        $s->set(2, 1, 'BUKTI MEMORIAL' . ($e['voided_at'] !== null ? ' (DIBATALKAN)' : ''), ['size' => 16, 'bold' => true, 'h' => 'center'])->merge(2, 1, 2, 5)->height(2, 26);
        $s->set(3, 1, 'Nomor', ['bold' => true])->set(3, 2, (string) $e['voucher_code'])->set(3, 4, 'Tanggal', ['bold' => true, 'h' => 'right'])->set(3, 5, self::longDate($e['entry_date']), ['h' => 'right']);
        $s->set(4, 1, 'Keterangan', ['bold' => true, 'v' => 'top'])->set(4, 2, (string) $e['description'], ['wrap' => true, 'v' => 'top'])->merge(4, 2, 4, 5);
        $s->height(4, max(18.0, 15.0 * ceil(mb_strlen((string) $e['description']) / 85)));
        $h = ['bold' => true, 'border' => 'lrtb', 'h' => 'center', 'v' => 'center', 'fill' => self::HDR];
        foreach (['Kode Akun', 'Nama Akun', 'Memo', 'Debit', 'Kredit'] as $i => $t) {
            $s->set(6, $i + 1, $t, $h);
        }
        $r = 7;
        $td = '0.00';
        $tc = '0.00';
        $base = ['border' => 'lrtb', 'v' => 'top'];
        foreach ($lines as $l) {
            $cr = bccomp((string) $l['credit'], '0', 2) > 0;
            $s->set($r, 1, (string) ($l['coa_code'] ?? '?'), $base + ['h' => 'center']);
            $s->set($r, 2, ($cr ? '      ' : '') . ($l['coa_name'] ?? '(akun dihapus)'), $base + ['wrap' => true]);
            $s->set($r, 3, (string) ($l['memo'] ?? ''), $base + ['wrap' => true]);
            $s->num($r, 4, bccomp((string) $l['debit'], '0', 2) > 0 ? $l['debit'] : null, $base + ['fmt' => 'acc2']);
            $s->num($r, 5, $cr ? $l['credit'] : null, $base + ['fmt' => 'acc2']);
            $td = bcadd($td, (string) $l['debit'], 2);
            $tc = bcadd($tc, (string) $l['credit'], 2);
            $r++;
        }
        $tot = ['bold' => true, 'border' => 'lrtb', 'fill' => self::CYAN, 'fmt' => 'acc2'];
        $s->set($r, 1, 'TOTAL', ['h' => 'right', 'fmt' => 'text'] + $tot)->paint($r, 2, 3, ['fmt' => 'text'] + $tot)->merge($r, 1, $r, 3);
        $s->num($r, 4, $td, $tot)->num($r, 5, $tc, $tot);
        $r++;
        $s->set($r, 1, 'Terbilang: ' . terbilang($td), ['italic' => true, 'wrap' => true, 'v' => 'top'])->merge($r, 1, $r, 5)->height($r, 30);
        // tanda tangan: Dibuat (pencatat) · Diperiksa · Disetujui
        $r += 2;
        $sign = ['h' => 'center', 'border' => 'lrtb'];
        foreach ([[1, 2, 'Dibuat oleh', (string) ($e['created_name'] ?? '')], [3, 3, 'Diperiksa oleh', ''], [4, 5, 'Disetujui oleh', '']] as [$c1, $c2, $label, $name]) {
            $s->set($r, $c1, $label, $sign + ['bold' => true])->paint($r, $c1, $c2, $sign)->merge($r, $c1, $r, $c2);
            $s->set($r + 1, $c1, null, $sign)->paint($r + 1, $c1, $c2, $sign)->merge($r + 1, $c1, $r + 1, $c2);
            $s->set($r + 2, $c1, $name, $sign)->paint($r + 2, $c1, $c2, $sign)->merge($r + 2, $c1, $r + 2, $c2);
        }
        $s->keep($r)->keep($r + 1)->height($r + 1, 55);
    }

    private static function generalLedger(Document $doc, Request $req): void
    {
        set_time_limit(120);
        [$from, $to] = \App\Controllers\JournalController::periodFrom($req);
        $coa = \App\Services\JournalService::coa();
        $all = $req->str('coa') === 'semua';
        $sel = $req->int('coa');
        if (!$all && !isset($coa[$sel])) {
            $sel = \App\Services\JournalService::pettyId();
        }
        $blocks = \App\Services\JournalService::ledgers($all ? 0 : (int) $sel, $from, $to);
        if (!$blocks) {
            return;
        }
        if (array_sum(array_map(static fn($b) => count($b['rows']), $blocks)) > self::MAX_ROWS) {
            throw new HttpException('Data terlalu banyak untuk dicetak sekaligus. Persempit periode.', 422);
        }
        $s = $doc->add(new Sheet('Buku Besar'));
        $s->widths([12, 15, 40, 30, 20, 20, 21]);
        $r = self::jrHead($s, $doc, ['Tanggal', 'No. Bukti', 'Keterangan', 'Akun Lawan', 'Debit', 'Kredit', 'Saldo'], 'Buku Besar', 'Periode ' . self::period(['from' => $from, 'to' => $to]), $blocks[0]['pending']);
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $grp = ['bold' => true, 'size' => 12, 'fill' => self::YELLOW, 'border' => 'lrtb'];
        foreach ($blocks as $b) {
            $c = $b['coa'];
            $s->set($r, 1, $c['code'] . ' — ' . $c['name'] . '  (saldo normal ' . (\App\Services\JournalService::normalDebit($c) ? 'debit' : 'kredit') . ')', $grp)->paint($r, 2, 7, $grp)->merge($r, 1, $r, 7)->height($r, 18)->keep($r);
            $r++;
            $s->set($r, 1, 'Saldo awal', $base + ['italic' => true])->paint($r, 2, 6, $base)->merge($r, 1, $r, 6)->keep($r);
            $s->num($r, 7, $b['opening'], $base + ['fmt' => 'bal2']);
            $r++;
            $first = $r;
            foreach ($b['rows'] as $row) {
                $s->date($r, 1, $row['date'], $base + ['h' => 'center']);
                $s->set($r, 2, (string) $row['code'], $base);
                $s->set($r, 3, $row['desc'], $base + ['wrap' => true]);
                $s->set($r, 4, $row['contra'], $base + ['wrap' => true]);
                $s->num($r, 5, bccomp($row['d'], '0', 2) > 0 ? $row['d'] : null, $base + ['fmt' => 'acc2']);
                $s->num($r, 6, bccomp($row['c'], '0', 2) > 0 ? $row['c'] : null, $base + ['fmt' => 'acc2']);
                $s->num($r, 7, $row['bal'], $base + ['fmt' => 'bal2']);
                $r++;
            }
            $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
            $s->set($r, 1, 'Total mutasi / saldo akhir', ['h' => 'right', 'fmt' => 'text'] + $tot)->paint($r, 2, 4, ['fmt' => 'text'] + $tot)->merge($r, 1, $r, 4);
            $s->num($r, 5, $b['debit'], $tot, $b['rows'] ? 'SUM(E' . $first . ':E' . ($r - 1) . ')' : null);
            $s->num($r, 6, $b['credit'], $tot, $b['rows'] ? 'SUM(F' . $first . ':F' . ($r - 1) . ')' : null);
            $s->num($r, 7, $b['closing'], ['fmt' => 'bal2'] + $tot);
            $r += 2;
        }
        $s->orient = 'landscape';
    }

    private static function trialBalance(Document $doc, Request $req): void
    {
        set_time_limit(120);
        [$from, $to] = \App\Controllers\JournalController::periodFrom($req);
        $t = \App\Services\JournalService::trial($from, $to);
        if (!$t['rows']) {
            return;
        }
        $s = $doc->add(new Sheet('Neraca Saldo'));
        $s->widths([9, 34, 12, 20, 20, 20, 20, 20, 20]);
        $r = self::jrHead($s, $doc, ['Kode', 'Nama Akun', 'Kelompok', 'Saldo Awal Debit', 'Saldo Awal Kredit', 'Mutasi Debit', 'Mutasi Kredit', 'Saldo Akhir Debit', 'Saldo Akhir Kredit'], 'Neraca Saldo', 'Periode ' . self::period(['from' => $from, 'to' => $to]), $t['pending']);
        $s->height(4, 30);
        $first = $r;
        $base = ['border' => 'lrtb', 'v' => 'top'];
        $cols = ['od', 'oc', 'd', 'c', 'ed', 'ec'];
        foreach ($t['rows'] as $row) {
            $s->set($r, 1, $row['code'], $base + ['h' => 'center']);
            $s->set($r, 2, $row['name'], $base + ['wrap' => true]);
            $s->set($r, 3, \App\Services\JournalService::TYPES[$row['type']] ?? $row['type'], $base);
            foreach ($cols as $i => $k) {
                $s->num($r, 4 + $i, bccomp($row[$k], '0', 2) === 0 ? null : $row[$k], $base + ['fmt' => 'acc2']);
            }
            $r++;
        }
        $tot = ['bold' => true, 'fill' => self::CYAN, 'border' => 'lrtb', 'fmt' => 'acc2'];
        $s->set($r, 1, 'TOTAL', ['h' => 'center', 'fmt' => 'text'] + $tot)->paint($r, 2, 3, ['fmt' => 'text'] + $tot)->merge($r, 1, $r, 3);
        foreach ($cols as $i => $k) {
            $l = chr(ord('D') + $i);
            $s->num($r, 4 + $i, $t['sum'][$k], $tot, 'SUM(' . $l . $first . ':' . $l . ($r - 1) . ')');
        }
        $s->set($r + 1, 1, $t['balanced'] ? 'Neraca saldo seimbang: total debit = total kredit.' : 'PERHATIAN: neraca saldo TIDAK seimbang.', ['size' => 10, 'italic' => true])->merge($r + 1, 1, $r + 1, 9);
        $s->orient = 'landscape';
    }
}
