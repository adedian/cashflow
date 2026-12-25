<?php
declare(strict_types=1);

namespace App\Export;

/**
 * Bukti Bank Keluar (BK, merah) dan Bukti Bank Masuk (BM, hijau): satu bukti per halaman.
 *
 * Aturan cetak SAMA dengan Sistem Stok (hexastok, bank/voucher_preview.php + _voucher.php):
 *  - halaman POTRET; kertas Legal (215,9 x 355,6 mm; default, kertas yang dipakai pengguna), Folio (215 x 330 mm,
 *    dasar desain stok) atau A4 (pilihan);
 *  - margin kanan/kiri 10 mm; voucher berpadding kiri 14 mm (kanan 0) => kotak voucher mulai 24 mm dari tepi kiri,
 *    lebar = kertas - 34 mm. Baris nama rekening perusahaan (miring, di LUAR kotak, seperti lembar Excel) mulai 5 mm dari tepi atas
 *    (TOP_MM, atas permintaan pengguna; stok memakai 3 mm yang membuat garis atas terpotong di printer pengguna, 10 mm dinilai
 *    terlalu turun); kotak voucher turun TITLE_MM (4,5 mm) di bawahnya => kotak mulai 9,5 mm dari tepi atas;
 *  - kolom URAIAN memuat KETERANGAN tiap baris (baris teratas), kotak CATATAN memuat kolom Catatan, No. Invoice di baris ke-4 dari bawah;
 *  - voucher mengisi SETENGAH bagian ATAS kertas (tinggi kotak ±138 mm dari y = 5 mm; kaki ±6 mm di bawahnya;
 *    berhenti > 1 cm sebelum garis tengah kertas Folio 165 mm supaya aman dipotong), sisanya kosong;
 *  - font isi 12 px (9 pt), judul 18 px (13,5 pt) tebal, spasi huruf judul kolom 2 px, "KEPERLUAN INTERN" 3 px;
 *  - kolom grid 2,5% (KEPERLUAN INTERN, menempel di tepi kiri; kolom kosong lama 10,7% dihapus) | 21% Perkiraan (dilebarkan atas permintaan pengguna 30 Nov 2026) | 59,4% Uraian | 17,1% Jumlah;
 *  - kepala: "Dibayarkan Kepada :" dan baris Nomor tebal; di bawahnya "Rekening - Pihak" (dibungkus 2 baris bila panjang);
 *    header 29,25% | 42% | 28,75%; bawah: CATATAN 29,25% + 4 kolom tanda tangan sama lebar;
 *  - 14 baris isi + baris "Ch/G.B. No. | TOTAL"; baris bertambah bila uraian lebih banyak;
 *  - warna: keluar #FF0000 / isian #EDE1E0, masuk #00A651 / isian #E2EFDA;
 *  - CATATAN: isi catatan transaksi dibungkus di kotak CATATAN (hanya bila terisi). Catatan panjang: font mengecil bertahap (8 → 6 pt), lalu kotak
 *    bawah (CATATAN + tanda tangan) dipertinggi selama masih aman di atas garis tengah kertas; bila tetap tidak muat, dipotong dengan "...".
 *  - kaki: "Dicetak oleh: <pengguna yang mencetak> · <tanggal jam> WIB" (abu-abu, 10 px, rata kanan);
 *  - ukuran halaman PDF = kertas dikurangi tepi 3 mm (PRINT_MARGIN_MM) supaya tercetak pas pada skala 100% (sama dengan Cashflow MRB).
 * Digambar langsung (bukan lewat model Sheet) dengan font Helvetica bawaan PDF, sama seperti PdfWriter.
 *
 * Koordinat: titik PDF, sumbu-y ke bawah (halaman dibalik dengan matriks cm, seperti PdfWriter).
 */
final class VoucherPdf
{
    private const MM = 2.834645669;   // titik PDF per milimeter
    public const PAPER = ['legal' => [215.9, 355.6], 'folio' => [215.0, 330.0], 'a4' => [210.0, 297.0]];   // lebar x tinggi, mm
    public const PAPER_LABEL = ['legal' => 'Legal (215,9 × 355,6 mm)', 'folio' => 'Folio (215 × 330 mm)', 'a4' => 'A4 (210 × 297 mm)'];
    public const DEFAULT_PAPER = 'legal';
    private const MIN_ROWS = 14;
    private const TOP_MM = 5.0;       // jarak tepi atas kertas ke baris teks di atas kotak (permintaan pengguna: 0,5 cm lebih naik dari 10 mm)
    private const TITLE_MM = 4.5;     // tinggi baris "nama rekening perusahaan" di atas kotak (di luar kotak, seperti lembar Excel)
    private const PRINT_MARGIN_MM = 3.0;   // tepi kertas yang tidak bisa dicetak printer; halaman PDF dikecilkan sebesar ini agar skala 100%
    private const KIND = [
        'BK' => ['accent' => 'FF0000', 'fill' => 'EDE1E0', 'title' => 'BUKTI BANK KELUAR', 'who' => 'Dibayarkan Kepada :', 'last' => 'Penerima'],
        'BM' => ['accent' => '00A651', 'fill' => 'E2EFDA', 'title' => 'BUKTI BANK MASUK', 'who' => 'Diterima dari :', 'last' => 'Penyetor'],
    ];

    private string $o = '';

    /**
     * @param array<int,array{kind:string,number:string,date:string,party:string,by:string,lines:array<int,array{description:string,amount:string}>,total:string,note?:string}> $vouchers
     */
    public static function build(array $vouchers, Document $doc, string $paper = self::DEFAULT_PAPER): string
    {
        $paper = isset(self::PAPER[$paper]) ? $paper : self::DEFAULT_PAPER;
        $pages = [];
        foreach ($vouchers as $v) {
            $pages[] = (new self())->page($v, $doc, $paper);
        }
        if (!$pages) {
            $pages[] = (new self())->page(['kind' => 'BK', 'number' => '', 'date' => '', 'party' => '', 'by' => '', 'lines' => [], 'total' => '0.00'], $doc, $paper);
        }
        return PdfWriter::fromPages($pages, $doc);
    }

    /* ---------- format ---------- */
    /** 3600000 → "3,600,000.00" (koma ribuan, titik desimal, seperti stok). */
    private static function num(string $v): string
    {
        $v = bcadd($v, '0', 2);
        $neg = $v[0] === '-';
        [$i, $d] = explode('.', ltrim($v, '-'));
        return ($neg ? '-' : '') . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $i) . '.' . $d;
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(sprintf('%.2f', $v), '0'), '.') ?: '0';
    }

    private static function rgb(string $hex): string
    {
        return sprintf('%.3f %.3f %.3f', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    /* ---------- primitif gambar ---------- */
    private function fill(float $x, float $y, float $w, float $h, string $hex): void
    {
        $this->o .= self::rgb($hex) . ' rg ' . self::n($x) . ' ' . self::n($y) . ' ' . self::n($w) . ' ' . self::n($h) . " re f\n";
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $hex, float $w = 0.75): void
    {
        $this->o .= self::rgb($hex) . ' RG ' . self::n($w) . ' w ' . self::n($x1) . ' ' . self::n($y1) . ' m ' . self::n($x2) . ' ' . self::n($y2) . " l S\n";
    }

    private function box(float $x, float $y, float $w, float $h, string $hex): void
    {
        $this->line($x, $y, $x + $w, $y, $hex);
        $this->line($x, $y + $h, $x + $w, $y + $h, $hex);
        $this->line($x, $y, $x, $y + $h, $hex);
        $this->line($x + $w, $y, $x + $w, $y + $h, $hex);
    }

    private static function tw(string $s, bool $bold, float $size, float $tc = 0.0): float
    {
        return PdfWriter::textWidth($s, $bold, $size) + $tc * max(0, mb_strlen($s));
    }

    /**
     * Teks. $font: r | b | i | bi. $align: l (x = tepi kiri) | r (x = tepi kanan) | c (x = tengah). $rot: terbaca dari bawah ke atas
     * ($x = pusat vertikal, $base = posisi-x garis dasar).
     */
    private function text(float $x, float $base, string $s, float $size, string $font, string $hex, string $align = 'l', float $tc = 0.0, bool $rot = false): void
    {
        if ($s === '') {
            return;
        }
        $bold = $font === 'b' || $font === 'bi';
        $w = self::tw($s, $bold, $size, $tc);
        $res = ['r' => 'F1', 'b' => 'F2', 'i' => 'F3', 'bi' => 'F4'][$font];
        if ($rot) {
            $tm = '0 -1 -1 0 ' . self::n($base) . ' ' . self::n($x + $w / 2) . ' Tm';
        } else {
            $tx = $align === 'r' ? $x - $w : ($align === 'c' ? $x - $w / 2 : $x);
            $tm = '1 0 0 -1 ' . self::n($tx) . ' ' . self::n($base) . ' Tm';
        }
        // Tc (jarak huruf) menempel antar blok teks -> selalu dikirim
        $this->o .= 'BT ' . self::rgb($hex) . ' rg /' . $res . ' ' . self::n($size) . ' Tf ' . self::n($tc) . ' Tc ' . $tm . ' (' . PdfWriter::escapeText($s) . ") Tj ET\n";
    }

    /** Garis dasar agar teks tampak berada di tengah tinggi sel. */
    private static function mid(float $top, float $h, float $size): float
    {
        return $top + $h / 2 + $size * 0.34;
    }

    /** Ukuran terbesar (maks ke min) yang membuat teks muat satu baris selebar $width; null bila pada ukuran min pun tidak muat. */
    private static function fitSize(string $s, bool $bold, float $max, float $min, float $width): ?float
    {
        for ($z = $max; $z >= $min - 0.001; $z -= 0.2) {
            if (self::tw($s, $bold, $z) <= $width) {
                return round($z, 1);
            }
        }
        return null;
    }

    /** @return string[] */
    private static function wrap(string $text, float $size, float $width): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $para) {
            $cur = '';
            foreach (preg_split('/\s+/u', $para, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $try = $cur === '' ? $word : $cur . ' ' . $word;
                if (self::tw($try, false, $size) <= $width) {
                    $cur = $try;
                    continue;
                }
                if ($cur !== '') {
                    $out[] = $cur;
                    $cur = '';
                }
                while (self::tw($word, false, $size) > $width && mb_strlen($word) > 1) {   // kata lebih panjang dari kolom
                    $cut = mb_strlen($word);
                    while ($cut > 1 && self::tw(mb_substr($word, 0, $cut), false, $size) > $width) {
                        $cut--;
                    }
                    $out[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $cur = $word;
            }
            $out[] = $cur;
        }
        return $out ?: [''];
    }

    /* ---------- satu halaman bukti ---------- */
    private function page(array $v, Document $doc, string $paper): array
    {
        $K = self::KIND[$v['kind']] ?? self::KIND['BK'];
        $acc = $K['accent'];
        $fillC = $K['fill'];
        $mm = self::MM;
        [$pwMm, $phMm] = self::PAPER[$paper];
        $m = self::PRINT_MARGIN_MM;
        $pw = ($pwMm - 2 * $m) * $mm;        // halaman = daerah cetak; ox/oy dikurangi $m agar posisi di kertas tidak berubah
        $ph = ($phMm - 2 * $m) * $mm;
        $ox = (10 + 14 - $m) * $mm;          // margin kiri @page 10 mm + padding kiri voucher 14 mm
        $oy = (self::TOP_MM + self::TITLE_MM - $m) * $mm;   // kotak turun setinggi baris judul perusahaan (di luar kotak); teks mulai ±TOP_MM dari tepi atas
        $W = ($pwMm - 10 - 14 - 10) * $mm;   // kanan: margin @page 10 mm, padding kanan 0
        $p = static fn(float $pct): float => $W * $pct / 100;

        // tinggi (mm -> pt): total kotak ±138 mm (dipadatkan dari 145 mm supaya voucher yang digeser turun 10 mm
        // dari atas tetap berhenti jauh sebelum garis tengah kertas)
        $hdrH = 13.2 * $mm;
        $headH = 5.6 * $mm;
        $rowH = 5.6 * $mm;
        $lastH = 10.0 * $mm;
        $terbH = 6.6 * $mm;
        $sigBand = 6.8 * $mm;
        $sigH = 17.0 * $mm;

        // ukuran teks (12 px = 9 pt)
        $fs = 9.0;
        $pad = 7 * 0.75;                     // padding sel grid 7 px
        // kolom kosong di kiri dihapus (permintaan pengguna): KEPERLUAN INTERN menempel di tepi kiri, Perkiraan & Uraian lebih lebar
        $col = [0.0, 0.0, $p(2.5), $p(23.5), $p(82.9), $W];   // (kosong) | label | perkiraan | uraian | jumlah | tepi kanan
        $termX = $p(10.7);                   // pembatas label "Terbilang :" | isi terbilang

        // baris isi: uraian yang tidak muat satu baris dibungkus (baris bertambah); baris pertama tiap uraian memuat jumlahnya
        $rows = [];
        $uw = ($col[4] - $col[3]) - 2 * $pad;
        foreach ($v['lines'] as $ln) {
            $z = self::fitSize($ln['description'], false, $fs, 7.6, $uw);   // boleh mengecil sedikit; kalau tetap tidak muat -> bungkus
            $wrapped = $z !== null ? [$ln['description']] : self::wrap($ln['description'], $fs, $uw);
            foreach ($wrapped as $i => $t) {
                $rows[] = ['t' => $t, 'a' => $i === 0 ? $ln['amount'] : null, 'z' => $z ?? $fs, 'c' => $i === 0 ? trim((string) ($ln['category'] ?? '')) : ''];
            }
        }
        $sizes = array_filter(array_column($rows, 'z'), static fn($z) => $z < $fs);
        if ($sizes) {
            $uni = min($sizes);              // ukuran seragam antar baris yang dikecilkan
            foreach ($rows as $i => $r) {
                if ($r['z'] < $fs) {
                    $rows[$i]['z'] = $uni;
                }
            }
        }
        // No. Invoice / PO: italic di baris ke-4 dari bawah kotak URAIAN (baris ke-(nRows-4)); bila panjang, font mengecil lalu dibungkus
        // ke baris di bawahnya (maks. 3 baris, tetap menyisakan satu baris kosong di dasar). Baris bertambah bila isi sudah memenuhi kotak.
        $refText = trim((string) ($v['refs'] ?? ''));
        $refLines = [];
        $refZ = $fs;
        if ($refText !== '') {
            $z = self::fitSize($refText, false, $fs, 6.5, $uw);
            if ($z !== null) {
                $refZ = $z;
                $refLines = [$refText];
            } else {
                $refZ = 6.5;
                $refLines = array_slice(self::wrap($refText, $refZ, $uw), 0, 3);
            }
        }
        $nRows = max(self::MIN_ROWS, count($rows) + ($refLines ? 4 : 0));
        $bodyTop = $hdrH + $headH;
        $lastTop = $bodyTop + $nRows * $rowH;
        $terbTop = $lastTop + $lastH;
        $botTop = $terbTop + $terbH;
        // Catatan transaksi: muat di kotak CATATAN (lebar 29,25%); bila panjang, font mengecil lalu kotak dipertinggi (batas aman: di atas garis tengah kertas)
        $cx = 7 * 0.75;
        $noteTop = 5 * 0.75 + $fs * 0.9 + 4.0;                       // jarak dari botTop ke baris catatan pertama (di bawah judul CATATAN)
        $noteW = $p(29.25) - 2 * $cx;
        $noteLines = [];
        $noteSz = 8.0;
        $noteText = trim((string) preg_replace('/\n{3,}/', "\n\n", str_replace(["\r\n", "\r"], "\n", (string) ($v['note'] ?? ''))));
        if ($noteText !== '') {
            $baseH = $botTop + $sigBand + $sigH;
            $maxH = max($baseH, ($phMm / 2 - $m - 14) * $mm - $oy);           // batas bawah kotak: 14 mm di atas garis tengah kertas (ruang kaki + pemotongan)
            $room = $maxH - $botTop - 3.0 - $noteTop;                  // tinggi tersedia untuk baris catatan
            $fit = false;
            for ($noteSz = 8.0; $noteSz >= 6.0 - 0.001; $noteSz -= 0.5) {
                $noteLines = self::wrap($noteText, $noteSz, $noteW);
                if (count($noteLines) * $noteSz * 1.2 <= $room) { $fit = true; break; }
            }
            if (!$fit) {
                $noteSz = 6.0;
                $cap = max(1, (int) floor($room / ($noteSz * 1.2)));
                $noteLines = array_slice(self::wrap($noteText, $noteSz, $noteW), 0, $cap);
                $last = rtrim(end($noteLines)) . '...';
                while (self::tw($last, false, $noteSz) > $noteW && mb_strlen($last) > 4) {
                    $last = rtrim(mb_substr($last, 0, -4)) . '...';
                }
                $noteLines[count($noteLines) - 1] = $last;
            }
            $needSigH = $noteTop + count($noteLines) * $noteSz * 1.2 + 3.0 - $sigBand;   // kotak tanda tangan ikut meninggi bila perlu
            $sigH = max($sigH, $needSigH);
        }
        $H = $botTop + $sigBand + $sigH;

        $this->o = "q\n1 0 0 -1 0 " . self::n($ph) . " cm\n1 0 0 1 " . self::n($ox) . ' ' . self::n($oy) . " cm\n";

        // --- isian berwarna (di bawah garis)
        $this->fill($col[2], $bodyTop, $col[3] - $col[2], $nRows * $rowH, $fillC);      // Perkiraan
        $this->fill($col[4], $bodyTop, $col[5] - $col[4], $nRows * $rowH, $fillC);      // Jumlah
        $this->fill($col[2], $hdrH, $W - $col[2], $headH, $acc);                        // judul kolom
        $this->fill(0, $terbTop, $W, $terbH, $fillC);                                   // Terbilang (seluruh baris)
        $this->fill($p(29.25), $botTop, $W - $p(29.25), $sigBand, $acc);                // judul tanda tangan
        $this->fill($p(29.25), $botTop + $sigBand, $W - $p(29.25), $sigH, $fillC);      // kotak tanda tangan

        // --- garis
        $this->box(0, 0, $W, $hdrH, $acc);                                              // header
        $this->line($p(29.25), 0, $p(29.25), $hdrH, $acc);
        $this->line($p(71.25), 0, $p(71.25), $hdrH, $acc);
        $this->line(0, $hdrH / 2, $p(29.25), $hdrH / 2, $acc);
        $this->line($p(71.25), $hdrH / 2, $W, $hdrH / 2, $acc);
        $this->box(0, $hdrH, $W, $terbTop - $hdrH, $acc);                               // grid
        foreach ([1, 2, 3, 4] as $c) {
            $this->line($col[$c], $hdrH, $col[$c], $terbTop, $acc);
        }
        $this->line($col[2], $bodyTop, $W, $bodyTop, $acc);
        for ($i = 1; $i <= $nRows; $i++) {
            $this->line($col[2], $bodyTop + $i * $rowH, $W, $bodyTop + $i * $rowH, $acc);
        }
        $this->box(0, $terbTop, $W, $terbH, $acc);                                      // Terbilang
        $this->line($termX, $terbTop, $termX, $terbTop + $terbH, $acc);
        $this->box(0, $botTop, $W, $H - $botTop, $acc);                                 // CATATAN + tanda tangan
        for ($c = 0; $c < 4; $c++) {
            $this->line($p(29.25 + 17.6875 * $c), $botTop, $p(29.25 + 17.6875 * $c), $H, $acc);
        }
        $this->line($p(29.25), $botTop + $sigBand, $W, $botTop + $sigBand, $acc);

        // --- kepala: identitas | perusahaan + judul | nomor + tanggal
        $half = $hdrH / 2;
        $hp = 8 * 0.75;                      // padding sel header 8 px
        $this->text($hp, self::mid(0, $half, $fs), $K['who'], $fs, 'b', '1A1A1A');   // "Dibayarkan Kepada :" tebal
        $pw1 = $p(29.25) - 2 * $hp;
        // "Rekening - Pihak" bisa panjang: satu baris sampai 6.8 pt; bila tetap tidak muat, dibungkus jadi dua baris (7.6 -> 4.6 pt);
        // terakhir dipotong dengan "..."
        $partyLines = [(string) $v['party']];
        $pz = self::fitSize($v['party'], false, $fs, 6.8, $pw1);
        if ($pz === null) {
            for ($z = 7.6; $z >= 4.6 - 0.001; $z -= 0.2) {
                $w2 = self::wrap((string) $v['party'], $z, $pw1);
                if (count($w2) <= 2) {
                    $partyLines = $w2;
                    $pz = round($z, 1);
                    break;
                }
            }
        }
        if ($pz === null) {
            $pz = 4.6;
            $party = (string) $v['party'];
            // potong dari teks asli (bukan dari hasil potongan sebelumnya, yang dulu justru memanjang dan membuat loop tak berujung)
            for ($cut = mb_strlen($party); self::tw($party, false, $pz) > $pw1 && $cut > 4;) {
                $cut -= 2;
                $party = rtrim(mb_substr((string) $v['party'], 0, $cut)) . '...';
            }
            $partyLines = [$party];
        }
        if (count($partyLines) === 1) {
            $this->text($hp, self::mid($half, $half, $pz), $partyLines[0], $pz, 'r', '1A1A1A');
        } else {
            $lh = $pz * 1.2;
            $y0 = $half + ($half - count($partyLines) * $lh) / 2;
            foreach ($partyLines as $i => $pl) {
                $this->text($hp, $y0 + $i * $lh + $pz * 0.95, $pl, $pz, 'r', '1A1A1A');
            }
        }
        $midX = $p(29.25 + 21);
        // nama rekening perusahaan (mis. "PT. Hexa Multi Energi - BCA Loan"): miring, warna aksen, di LUAR kotak tepat di atas garis atas
        $co = trim((string) ($v['account'] ?? '')) !== '' ? trim((string) $v['account']) : (string) $doc->company;
        $cz = self::fitSize($co, false, $fs, 5.0, $p(42) - 2 * $hp) ?? 5.0;
        $this->text($midX, -3.0, $co, $cz, 'i', $acc, 'c');
        $this->text($midX, self::mid(0, $hdrH, 13.5), $K['title'], 13.5, 'b', $acc, 'c', 0.75);   // judul di tengah sel header
        $rx = $p(71.25);
        $vw = $W - ($rx + $hp + 56 * 0.75 + 14 * 0.75) - $hp;
        foreach ([[0.0, 'Nomor', $v['number'], 'b'], [$half, 'Tanggal', $v['date'], 'r']] as [$top, $lbl, $val, $ft]) {   // baris Nomor tebal
            $vz = self::fitSize($val, $ft === 'b', $fs, 5.8, $vw) ?? 5.8;
            $this->text($rx + $hp, self::mid($top, $half, $fs), $lbl, $fs, $ft, '1A1A1A');
            $this->text($rx + $hp + 56 * 0.75, self::mid($top, $half, $fs), ':', $fs, $ft, '1A1A1A');
            $this->text($rx + $hp + 56 * 0.75 + 14 * 0.75, self::mid($top, $half, $vz), $val, $vz, $ft, '1A1A1A');
        }

        // --- judul kolom (tebal, spasi huruf 2 px)
        $tc = 2 * 0.75;
        $this->text(($col[2] + $col[3]) / 2, self::mid($hdrH, $headH, $fs), 'Perkiraan', $fs, 'b', 'FFFFFF', 'c', $tc);
        $this->text(($col[3] + $col[4]) / 2, self::mid($hdrH, $headH, $fs), 'U R A I A N', $fs, 'b', 'FFFFFF', 'c', $tc);
        $this->text(($col[4] + $col[5]) / 2, self::mid($hdrH, $headH, $fs), 'J u m l a h', $fs, 'b', 'FFFFFF', 'c', $tc);

        // --- "KEPERLUAN INTERN" vertikal di kolom label (terbaca dari bawah ke atas), berpusat pada tinggi grid
        $this->text(($hdrH + $terbTop) / 2, ($col[1] + $col[2]) / 2 + $fs * 0.34, 'KEPERLUAN INTERN', $fs, 'r', $acc, 'c', 3 * 0.75, true);

        // --- isi: kategori biaya (kolom Perkiraan), uraian & jumlah ("Rp" kiri, angka kanan)
        $cw = ($col[3] - $col[2]) - 2 * $pad;
        foreach ($rows as $i => $r) {
            $top = $bodyTop + $i * $rowH;
            if (($r['c'] ?? '') !== '') {   // kategori baris uraian ini, sebaris dengan uraiannya; mengecil lalu dipotong "..." bila tak muat
                $cz = self::fitSize($r['c'], false, $fs, 6.5, $cw);
                $ct = $r['c'];
                if ($cz === null) {
                    $cz = 6.5;
                    while (self::tw($ct . '...', false, $cz) > $cw && mb_strlen($ct) > 1) {
                        $ct = mb_substr($ct, 0, -1);
                    }
                    $ct = rtrim($ct) . '...';
                }
                $this->text($col[2] + $pad, self::mid($top, $rowH, $cz), $ct, $cz, 'r', '1A1A1A');
            }
            $this->text($col[3] + $pad, self::mid($top, $rowH, $r['z']), $r['t'], $r['z'], 'r', '1A1A1A');
            if ($r['a'] !== null) {
                $neg = bccomp($r['a'], '0', 2) < 0;
                $n = self::num($r['a']);
                $az = self::fitSize($n, false, $fs, 5.5, $col[5] - $col[4] - 2 * $pad - 14) ?? 5.5;
                $this->text($col[4] + $pad, self::mid($top, $rowH, $az), 'Rp', $az, 'r', '1A1A1A');
                $this->text($col[5] - $pad, self::mid($top, $rowH, $az), $n, $az, 'r', $neg ? 'B00020' : '1A1A1A', 'r');
            }
        }

        foreach ($refLines as $i => $rl) {
            $this->text($col[3] + $pad, self::mid($bodyTop + ($nRows - 4 + $i) * $rowH, $rowH, $refZ), $rl, $refZ, 'i', '1A1A1A');
        }

        // --- Ch/G.B. No. (kolom Perkiraan kini cukup lebar: satu baris) + TOTAL
        $this->text($col[2] + $pad, self::mid($lastTop, $lastH, $fs), 'Ch/G.B. No. :', $fs, 'b', '1A1A1A');
        $tot = self::num($v['total']);
        $tz = self::fitSize($tot, true, $fs, 5.5, $col[5] - $col[4] - 2 * $pad - 14) ?? 5.5;
        $this->text($col[4] - $pad, self::mid($lastTop, $lastH, $fs), 'TOTAL :', $fs, 'b', '1A1A1A', 'r');
        $this->text($col[4] + $pad, self::mid($lastTop, $lastH, $tz), 'Rp', $tz, 'b', '1A1A1A');
        $this->text($col[5] - $pad, self::mid($lastTop, $lastH, $tz), $tot, $tz, 'b', '1A1A1A', 'r');

        // --- Terbilang
        $this->text(4 * 0.75 + 3, self::mid($terbTop, $terbH, $fs), 'Terbilang :', $fs, 'b', '1A1A1A');
        $words = $v['lines'] ? terbilang($v['total']) : '';
        $maxW = $W - $termX - 2 * $pad;
        $ts = self::fitSize($words, false, $fs, 5.0, $maxW) ?? 5.0;   // terbilang panjang: kecilkan agar muat satu baris
        $this->text($termX + $pad,self::mid($terbTop, $terbH, $ts), $words, $ts, 'i', '1A1A1A');

        // --- CATATAN + tanda tangan
        $this->text($cx, $botTop + 5 * 0.75 + $fs * 0.9, 'CATATAN :', $fs, 'b', $acc);
        $this->line($cx, $botTop + 5 * 0.75 + $fs * 0.9 + 1.4, $cx + self::tw('CATATAN :', true, $fs), $botTop + 5 * 0.75 + $fs * 0.9 + 1.4, $acc, 0.7);
        foreach ($noteLines as $i => $nl) {
            $this->text($cx, $botTop + $noteTop + ($i + 1) * $noteSz * 1.2 - $noteSz * 0.25, $nl, $noteSz, 'r', '1A1A1A');
        }
        foreach (['Pembukuan', 'Mengetahui', 'Kasir', $K['last']] as $i => $lbl) {
            $this->text($p(29.25 + 17.6875 * ($i + 0.5)), self::mid($botTop, $sigBand, $fs), $lbl, $fs, 'b', 'FFFFFF', 'c');
        }

        // --- kaki (di dalam alur voucher, rata kanan): pencetak + waktu cetak
        $by = trim((string) ($v['by'] ?? '')) !== '' ? $v['by'] : '-';
        $this->text($W, $H + 8 * 0.75 + 7.5 * 0.85, 'Dicetak oleh: ' . $by . '  ·  ' . date('d-m-Y H:i') . ' WIB', 7.5, 'r', '999999', 'r');

        $this->o .= "Q\n";
        return ['ops' => $this->o, 'w' => $pw, 'h' => $ph, 'sheet' => $v['number'], 'mL' => $ox, 'mB' => 0.0];
    }
}
