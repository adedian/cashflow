<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Page;
use App\Core\Response;
use App\Services\Audit;
use App\Services\Filters;
use App\Services\JournalService;
use App\Services\VoucherCode;
use App\Services\Version;
use RuntimeException;

/**
 * Menu Jurnal: Jurnal Umum (otomatis dari Transaksi/Kas Kecil + memorial), Jurnal Memorial (non-kas), Buku Besar, Neraca Saldo, Daftar Akun, Belum Dipetakan.
 * Hak akses: journal.view / journal.create / journal.edit / journal.delete (jurnal memorial). Daftar Akun & Belum Dipetakan dapat dilihat
 * dengan journal.view; menambah/mengubah akun dan memetakan khusus Super Admin.
 */
final class JournalController extends Controller
{
    /** Contoh transaksi memorial (pengisi cepat formulir): label, keterangan awal, kode akun debit & kredit ('' = pilih sendiri), petunjuk. */
    private const TEMPLATES = [
        'bon' => ['Pertanggungjawaban bon sementara', 'Pertanggungjawaban bon sementara - ', '', '114400', 'Debit: akun beban sesuai nota. Kredit: Bon Sementara sebesar yang dipertanggungjawabkan (uang sisa yang kembali dicatat di Transaksi).'],
        'um' => ['Realisasi uang muka pembelian', 'Realisasi uang muka pembelian - ', '520000', '117200', 'Barang/jasa sudah diterima: pindahkan dari Uang Muka Pembelian ke beban atau persediaan.'],
        'akrual' => ['Beban belum dibayar (akrual)', 'Beban yang masih harus dibayar - ', '', '219100', 'Debit: akun beban. Saat dibayar nanti, pakai kategori yang akunnya Hutang Lain-lain agar beban tidak tercatat dua kali.'],
        'amortisasi' => ['Amortisasi sewa dibayar di muka', 'Amortisasi sewa kantor bulan ', '516000', '119200', 'Bagian sewa yang sudah terpakai bulan ini dipindahkan menjadi biaya.'],
        'susut' => ['Penyusutan aset tetap', 'Penyusutan aset tetap bulan ', '', '148000', 'Debit: akun beban penyusutan (buat di Daftar Akun bila belum ada). Kredit: akumulasi penyusutan kendaraan atau inventaris.'],
        'koreksi' => ['Koreksi / reklasifikasi akun', 'Koreksi: ', '', '', 'Debit: akun yang benar. Kredit: akun yang tadinya keliru.'],
    ];

    private function isAdmin(): bool
    {
        return ($this->user()['role'] ?? '') === 'super_admin';
    }

    private function tabs(string $active): array
    {
        $t = [['k' => 'index', 'l' => 'Jurnal Umum', 'h' => '/journal'], ['k' => 'memorial', 'l' => 'Jurnal Memorial', 'h' => '/journal/memorial'], ['k' => 'ledger', 'l' => 'Buku Besar', 'h' => '/journal/ledger'], ['k' => 'trial', 'l' => 'Neraca Saldo', 'h' => '/journal/trial'],
            ['k' => 'accounts', 'l' => 'Daftar Akun', 'h' => '/journal/accounts'], ['k' => 'unmapped', 'l' => 'Belum Dipetakan', 'h' => '/journal/unmapped']];
        return array_map(static fn($x) => ['href' => url($x['h']), 'label' => $x['l'], 'active' => $x['k'] === $active], $t);
    }

    /** Periode dari query (dipakai halaman & cetak); Tutup bulan mengunci semua akun kecuali Super Admin ke bulan berjalan. @return array{0:string,1:string,2:bool} */
    public static function periodFrom(\App\Core\Request $req): array
    {
        $from = Filters::date($req->str('from')) ?? date('Y-m-01');
        $to = Filters::date($req->str('to')) ?? date('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $lock = Filters::tutupBerlaku();
        if ($lock) {
            [$from, $to] = Filters::tutupPeriode();
        }
        return [$from, $to, $lock];
    }

    private function period(): array
    {
        return self::periodFrom($this->req);
    }

    /** Tombol yang membuka dialog pratinjau PDF/Excel (public/assets/js/export.js). */
    private static function printButton(string $doc, string $title, string $query, string $label = 'Cetak'): string
    {
        return '<button type="button" class="btn btn-light" data-export="' . $doc . '" data-export-title="' . e($title) . '" data-export-query="' . e($query) . '"><svg class="i i-sm"><use href="#i-print"/></svg>' . e($label) . '</button>';
    }

    /* ---------------- Jurnal Umum ---------------- */
    public function index(): Response
    {
        [$from, $to, $lock] = $this->period();
        $src = $this->req->str('src');
        $src = isset(JournalService::SRC_LABEL[$src]) ? $src : '';
        $q = mb_strtolower(mb_substr($this->req->str('q'), 0, 100));
        $list = JournalService::listing($from, $to, $src, $q);
        $exp = http_build_query(['from' => $from, 'to' => $to, 'src' => $src, 'q' => $q]);
        $actions = $this->can('journal.create') ? '<a class="btn btn-orange" href="' . e(url('/journal/new')) . '"><svg class="i i-sm"><use href="#i-plus"/></svg>Jurnal memorial</a>' : '';
        $actions .= self::printButton('jurnal_umum', 'Jurnal Umum', $exp);
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Jurnal umum otomatis dari Transaksi & Kas Kecil, ditambah jurnal memorial', 'tabs' => $this->tabs('index'), 'actions' => $actions, 'bodyClass' => 'jr-fit']);
        return $this->view('journal/index', [
            'rows' => $list['rows'], 'from' => $from, 'to' => $to, 'lock' => $lock, 'src' => $src, 'q' => $q === '' ? '' : $this->req->str('q'),
            'coa' => JournalService::coa(), 'debit' => $list['debit'], 'credit' => $list['credit'], 'pending' => $list['pending'],
        ]);
    }

    /* ---------------- Jurnal Memorial ---------------- */
    public function memorial(): Response
    {
        [$from, $to, $lock] = $this->period();
        if (!$lock && $this->req->str('to') === '') {
            $to = max($from, date('Y-m-t'));   // memorial penyesuaian lazim bertanggal akhir bulan
        }
        $q = mb_substr($this->req->str('q'), 0, 100);
        $status = $this->req->str('status');
        $status = in_array($status, ['aktif', 'batal'], true) ? $status : '';
        $list = JournalService::memorials($from, $to, $q, $status);
        $actions = $this->can('journal.create') ? '<a class="btn btn-orange" href="' . e(url('/journal/new')) . '"><svg class="i i-sm"><use href="#i-plus"/></svg>Jurnal memorial baru</a>' : '';
        $actions .= self::printButton('jurnal_memorial', 'Jurnal Memorial', http_build_query(['from' => $from, 'to' => $to, 'q' => $q]));
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Jurnal memorial: transaksi non-kas (penyesuaian, akrual, penyusutan, koreksi)', 'tabs' => $this->tabs('memorial'), 'actions' => $actions, 'bodyClass' => 'jr-fit']);
        return $this->view('journal/memorial', $list + ['from' => $from, 'to' => $to, 'lock' => $lock, 'q' => $q, 'status' => $status, 'coa' => JournalService::coa()]);
    }

    /* ---------------- Buku Besar ---------------- */
    public function ledger(): Response
    {
        [$from, $to, $lock] = $this->period();
        $coa = JournalService::coa();
        $sel = $this->req->int('coa');
        $sel = isset($coa[$sel]) ? $sel : 0;   // bawaan (juga saat pilihan dikosongkan): semua akun
        $built = JournalService::build($to);
        $blocks = JournalService::ledgers($sel, $from, $to, $built);
        $actions = $sel ? self::printButton('buku_besar', 'Buku Besar', http_build_query(['coa' => $sel, 'from' => $from, 'to' => $to]), 'Cetak akun ini') : '';
        $actions .= self::printButton('buku_besar', 'Buku Besar — semua akun', http_build_query(['coa' => 'semua', 'from' => $from, 'to' => $to]), 'Cetak semua akun');
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Buku besar per akun dengan saldo berjalan', 'tabs' => $this->tabs('ledger'), 'actions' => $actions, 'bodyClass' => 'jr-fit']);
        return $this->view('journal/ledger', ['coa' => $coa, 'sel' => $sel, 'blocks' => $blocks, 'pending' => JournalService::pendingSum($built['pending']), 'from' => $from, 'to' => $to, 'lock' => $lock]);
    }

    /* ---------------- Neraca Saldo ---------------- */
    public function trial(): Response
    {
        [$from, $to, $lock] = $this->period();
        $actions = self::printButton('neraca_saldo', 'Neraca Saldo', http_build_query(['from' => $from, 'to' => $to]));
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Neraca saldo: saldo awal, mutasi, dan saldo akhir tiap akun', 'tabs' => $this->tabs('trial'), 'actions' => $actions, 'bodyClass' => 'jr-fit']);
        return $this->view('journal/trial', ['t' => JournalService::trial($from, $to), 'from' => $from, 'to' => $to, 'lock' => $lock]);
    }

    /* ---------------- jurnal memorial: detail & formulir ---------------- */
    private function loadEntry(int $id): array
    {
        $e = Db::one('SELECT e.*, uc.full_name AS created_name, uv.full_name AS voided_name FROM journal_entries e LEFT JOIN users uc ON uc.id = e.created_by LEFT JOIN users uv ON uv.id = e.voided_by WHERE e.id = ?', [$id]);
        if (!$e) {
            throw new HttpException('Jurnal tidak ditemukan.', 404);
        }
        $e['lines'] = Db::all('SELECT l.*, c.code AS coa_code, c.name AS coa_name FROM journal_lines l LEFT JOIN coa_accounts c ON c.id = l.coa_id WHERE l.entry_id = ? ORDER BY l.line_no', [$id]);
        return $e;
    }

    public function show(string $id): Response
    {
        $e = $this->loadEntry((int) $id);
        $actions = '<a class="btn btn-light" href="' . e(url('/journal/memorial')) . '">Kembali</a>'
            . self::printButton('bukti_memorial', 'Bukti Memorial', http_build_query(['id' => (int) $e['id']]), 'Cetak bukti');
        if ($this->can('journal.edit') && $e['voided_at'] === null) {
            $actions .= '<a class="btn btn-orange" href="' . e(url('/journal/' . (int) $e['id'] . '/edit')) . '"><svg class="i i-sm"><use href="#i-edit"/></svg>Ubah</a>';
        }
        Page::set(['title' => 'Detail jurnal memorial', 'subtitle' => ($e['voucher_code'] ?: '-') . ' · ' . fmt_date($e['entry_date']), 'actions' => $actions]);
        return $this->view('journal/show', ['e' => $e, 'canDelete' => $this->can('journal.delete')]);
    }

    private function form(array $t, array $errors, ?int $id, int $status = 200): Response
    {
        Page::set(['title' => $id ? 'Ubah jurnal memorial' : 'Jurnal memorial baru', 'subtitle' => 'Transaksi non-kas; debit harus sama dengan kredit', 'scripts' => ['journal.js']]);
        $cash = JournalService::cashIds();
        $used = array_flip(array_map(static fn($l) => (int) ($l['coa_id'] ?? 0), $t['lines'] ?? []));   // akun yang sudah terisi tetap tampil
        $pick = array_filter(JournalService::coa(), static fn($c) => (int) $c['is_active'] === 1 && (!isset($cash[(int) $c['id']]) || isset($used[(int) $c['id']])));
        $templates = [];
        foreach (self::TEMPLATES as $k => [$label, $desc, $d, $k2, $hint]) {
            $templates[$k] = ['label' => $label, 'desc' => $desc, 'd' => $d !== '' ? (string) JournalService::findByCode($d) : '', 'c' => $k2 !== '' ? (string) JournalService::findByCode($k2) : '', 'hint' => $hint];
        }
        $r = $this->view('journal/form', ['t' => $t, 'errors' => $errors, 'id' => $id, 'coa' => $pick, 'templates' => $id ? [] : $templates]);
        return $status === 200 ? $r : new Response($r->body, $status, $r->headers);
    }

    public function create(): Response
    {
        return $this->form(['entry_date' => date('Y-m-d'), 'lines' => [['coa_id' => '', 'debit' => '', 'credit' => '', 'memo' => ''], ['coa_id' => '', 'debit' => '', 'credit' => '', 'memo' => '']]], [], null);
    }

    /** @return array{0:array,1:array} [data, galat] */
    private function validate(?array $existing = null): array
    {
        $err = [];
        $date = Filters::date($this->req->str('entry_date'));
        if ($date === null) {
            $err['entry_date'] = 'Tanggal tidak valid.';
        }
        $desc = mb_substr(trim($this->req->str('description')), 0, 500);
        if ($desc === '') {
            $err['description'] = 'Keterangan wajib diisi.';
        }
        $coas = $this->req->post['line_coa'] ?? [];
        $dbs = $this->req->post['line_debit'] ?? [];
        $crs = $this->req->post['line_credit'] ?? [];
        $memos = $this->req->post['line_memo'] ?? [];
        $ok = array_flip(array_map('intval', array_column(array_filter(JournalService::coa(), static fn($c) => (int) $c['is_active'] === 1), 'id')));
        $cash = JournalService::cashIds();
        $lines = [];
        $td = '0.00';
        $tc = '0.00';
        if (is_array($coas)) {
            foreach (array_values($coas) as $i => $c) {
                $cid = is_scalar($c) ? (int) $c : 0;
                $d = parse_amount(is_scalar($dbs[$i] ?? null) ? (string) $dbs[$i] : '');
                $k = parse_amount(is_scalar($crs[$i] ?? null) ? (string) $crs[$i] : '');
                $memo = mb_substr(trim(is_scalar($memos[$i] ?? null) ? (string) $memos[$i] : ''), 0, 255);
                $rawD = trim(is_scalar($dbs[$i] ?? null) ? (string) $dbs[$i] : '');
                $rawK = trim(is_scalar($crs[$i] ?? null) ? (string) $crs[$i] : '');
                if ($cid === 0 && $rawD === '' && $rawK === '' && $memo === '') {
                    continue;
                }
                $row = count($lines) + 1;
                if (!isset($ok[$cid])) {
                    $err['lines'] ??= 'Akun baris ' . $row . ' belum dipilih / tidak valid.';
                } elseif (isset($cash[$cid])) {
                    $err['lines'] ??= 'Baris ' . $row . ': akun kas/bank tidak boleh dipakai di jurnal memorial (non-kas). Catat uang masuk/keluar di menu Transaksi atau Kas Kecil.';
                }
                if (($rawD !== '' && $d === null) || ($rawK !== '' && $k === null)) {
                    $err['lines'] ??= 'Nominal baris ' . $row . ' tidak valid.';
                }
                $d ??= '0.00';
                $k ??= '0.00';
                if (bccomp($d, '0', 2) > 0 && bccomp($k, '0', 2) > 0) {
                    $err['lines'] ??= 'Baris ' . $row . ': isi salah satu saja, debit atau kredit.';
                }
                if (bccomp($d, '0', 2) === 0 && bccomp($k, '0', 2) === 0) {
                    $err['lines'] ??= 'Baris ' . $row . ': debit atau kredit harus lebih dari nol.';
                }
                if (bccomp($d, '9999999999999.99', 2) > 0 || bccomp($k, '9999999999999.99', 2) > 0) {
                    $err['lines'] ??= 'Nominal baris ' . $row . ' terlalu besar.';
                }
                $td = bcadd($td, $d, 2);
                $tc = bcadd($tc, $k, 2);
                $lines[] = ['coa_id' => $cid, 'debit' => $d, 'credit' => $k, 'memo' => $memo !== '' ? $memo : null];
            }
        }
        if (count($lines) < 2) {
            $err['lines'] ??= 'Jurnal minimal terdiri dari dua baris.';
        } elseif (!isset($err['lines']) && bccomp($td, $tc, 2) !== 0) {
            $err['lines'] = 'Jurnal belum seimbang: total debit ' . money($td) . ' ≠ total kredit ' . money($tc) . '.';
        }
        return [['entry_date' => $date ?? '', 'description' => $desc, 'lines' => $lines], $err];
    }

    /** Data formulir (kiriman) → baris untuk dirender ulang. */
    private function postLines(): array
    {
        $coas = is_array($this->req->post['line_coa'] ?? null) ? array_values($this->req->post['line_coa']) : [];
        $out = [];
        foreach ($coas as $i => $c) {
            $g = fn(string $k) => is_scalar($this->req->post[$k][$i] ?? null) ? (string) $this->req->post[$k][$i] : '';
            $out[] = ['coa_id' => is_scalar($c) ? (string) $c : '', 'debit' => $g('line_debit'), 'credit' => $g('line_credit'), 'memo' => $g('line_memo')];
        }
        return $out ?: [['coa_id' => '', 'debit' => '', 'credit' => '', 'memo' => '']];
    }

    public function store(): Response
    {
        [$d, $err] = $this->validate();
        $post = $this->req->post;
        $post['lines'] = $this->postLines();
        if ($err) {
            return $this->form($post, $err, null, 422);
        }
        $uid = (int) $this->user()['id'];
        $lock = VoucherCode::lock('journal_entries');
        try {
            $id = (int) Db::tx(function () use ($d, $uid) {
                $code = JournalService::newManualCode($d['entry_date']);
                $id = Db::insert('journal_entries', ['entry_date' => $d['entry_date'], 'voucher_code' => $code, 'description' => $d['description'], 'created_by' => $uid]);
                $this->saveLines($id, $d['lines']);
                Audit::log('journal_create', 'journal', (string) $id, $code . ' — ' . mb_substr($d['description'], 0, 120), null, $d + ['voucher_code' => $code]);
                Version::bump('transactions');
                return $id;
            });
        } catch (\Throwable $e) {
            app_log('journal create gagal: ' . $e->getMessage());
            return $this->form($post, ['_' => 'Jurnal gagal disimpan. Tidak ada data yang berubah.'], null, 500);
        } finally {
            VoucherCode::unlock($lock);
        }
        $this->flash('success', 'Jurnal memorial tersimpan.');
        return $this->redirect('/journal/' . $id);
    }

    private function saveLines(int $id, array $lines): void
    {
        Db::q('DELETE FROM journal_lines WHERE entry_id = ?', [$id]);
        foreach ($lines as $i => $l) {
            Db::insert('journal_lines', ['entry_id' => $id, 'line_no' => $i + 1, 'coa_id' => $l['coa_id'], 'debit' => $l['debit'], 'credit' => $l['credit'], 'memo' => $l['memo']]);
        }
    }

    public function edit(string $id): Response
    {
        $e = $this->loadEntry((int) $id);
        if ($e['voided_at'] !== null) {
            $this->flash('error', 'Jurnal dibatalkan tidak dapat diubah. Pulihkan terlebih dahulu.');
            return $this->redirect('/journal/' . (int) $id);
        }
        $e['lines'] = array_map(static fn($l) => ['coa_id' => (string) $l['coa_id'], 'debit' => bccomp((string) $l['debit'], '0', 2) > 0 ? money($l['debit'], false) : '', 'credit' => bccomp((string) $l['credit'], '0', 2) > 0 ? money($l['credit'], false) : '', 'memo' => (string) ($l['memo'] ?? '')], $e['lines']);
        return $this->form($e, [], (int) $id);
    }

    public function update(string $id): Response
    {
        $old = $this->loadEntry((int) $id);
        [$d, $err] = $this->validate($old);
        $post = $this->req->post;
        $post['lines'] = $this->postLines();
        $post['voucher_code'] = $old['voucher_code'];
        if ($err) {
            return $this->form($post, $err, (int) $id, 422);
        }
        if ($old['voided_at'] !== null) {
            return $this->form($post, ['_' => 'Jurnal yang sudah dibatalkan tidak dapat diubah.'], (int) $id, 409);
        }
        $uid = (int) $this->user()['id'];
        Db::tx(function () use ($id, $d, $uid, $old) {
            Db::update('journal_entries', (int) $id, ['entry_date' => $d['entry_date'], 'description' => $d['description'], 'updated_by' => $uid]);
            $this->saveLines((int) $id, $d['lines']);
            Audit::log('journal_update', 'journal', (string) $id, 'Ubah ' . $old['voucher_code'] . ': ' . mb_substr($d['description'], 0, 120),
                ['entry_date' => $old['entry_date'], 'description' => $old['description'], 'lines' => array_map(static fn($l) => [$l['coa_id'], $l['debit'], $l['credit']], $old['lines'])],
                ['entry_date' => $d['entry_date'], 'description' => $d['description'], 'lines' => array_map(static fn($l) => [$l['coa_id'], $l['debit'], $l['credit']], $d['lines'])]);
            Version::bump('transactions');
        });
        $this->flash('success', 'Perubahan tersimpan.');
        return $this->redirect('/journal/' . (int) $id);
    }

    public function void(string $id): Response
    {
        $reason = mb_substr(trim($this->req->str('reason')), 0, 255);
        $e = $this->loadEntry((int) $id);
        if ($reason === '') {
            $this->flash('error', 'Alasan pembatalan wajib diisi.');
        } elseif ($e['voided_at'] !== null) {
            $this->flash('error', 'Jurnal sudah dibatalkan.');
        } else {
            Db::tx(function () use ($id, $reason, $e) {
                Db::q('UPDATE journal_entries SET voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ?', [(int) $this->user()['id'], $reason, (int) $id]);
                Audit::log('journal_void', 'journal', (string) $id, 'Batalkan ' . $e['voucher_code'] . ' — ' . $reason, ['voided' => false], ['voided' => true, 'reason' => $reason]);
                Version::bump('transactions');
            });
            $this->flash('success', 'Jurnal dibatalkan (tidak lagi dihitung). Riwayat tetap tersimpan.');
        }
        return $this->redirect('/journal/' . (int) $id);
    }

    public function restore(string $id): Response
    {
        $e = $this->loadEntry((int) $id);
        if ($e['voided_at'] === null) {
            $this->flash('error', 'Jurnal tidak dalam keadaan dibatalkan.');
        } else {
            Db::tx(function () use ($id, $e) {
                Db::q('UPDATE journal_entries SET voided_at = NULL, voided_by = NULL, void_reason = NULL, updated_by = ? WHERE id = ?', [(int) $this->user()['id'], (int) $id]);
                Audit::log('journal_restore', 'journal', (string) $id, 'Pulihkan ' . $e['voucher_code'], ['voided' => true], ['voided' => false]);
                Version::bump('transactions');
            });
            $this->flash('success', 'Jurnal dipulihkan.');
        }
        return $this->redirect('/journal/' . (int) $id);
    }

    /* ---------------- Daftar Akun (lihat: journal.view; ubah & petakan: Super Admin) ---------------- */
    public function accounts(): Response
    {
        [, $to, $lock] = $this->period();
        $asOf = $lock ? $to : date('Y-m-d');
        $all = Db::all(
            'SELECT c.*, (SELECT COUNT(*) FROM accounts a WHERE a.coa_id = c.id) AS n_acc, (SELECT COUNT(*) FROM categories k WHERE k.coa_id = c.id) AS n_cat,
                    (SELECT COUNT(*) FROM journal_lines l WHERE l.coa_id = c.id) AS n_lines
             FROM coa_accounts c ORDER BY c.code'
        );
        $type = $this->req->str('kelompok');
        $type = isset(JournalService::TYPES[$type]) ? $type : '';
        $q = mb_strtolower(mb_substr($this->req->str('q'), 0, 100));
        $edit = null;
        $eid = $this->isAdmin() ? $this->req->int('edit') : 0;
        foreach ($all as $r) {
            if ((int) $r['id'] === $eid) {
                $edit = $r;
            }
        }
        $rows = array_values(array_filter($all, static fn($r) => ($type === '' || $r['type'] === $type)
            && ($q === '' || mb_strpos(mb_strtolower($r['code'] . ' ' . $r['name'] . ' ' . $r['subgroup']), $q) !== false)));
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Daftar akun beserta saldo akhirnya', 'tabs' => $this->tabs('accounts'), 'scripts' => ['journal.js'], 'bodyClass' => 'jr-fit']);
        return $this->view('journal/accounts', [
            'coa' => JournalService::coa(), 'rows' => $rows, 'edit' => $edit, 'types' => JournalService::TYPES, 'type' => $type, 'q' => $q === '' ? '' : $this->req->str('q'),
            'balances' => JournalService::balances($asOf), 'asOf' => $asOf, 'isAdmin' => $this->isAdmin(),
            'subgroups' => array_values(array_unique(array_filter(array_column($all, 'subgroup')))),
            'accounts' => $this->isAdmin() ? Db::all('SELECT id, code, name, coa_id, is_active FROM accounts ORDER BY sort_order, id') : [],
            'categories' => $this->isAdmin() ? Db::all("SELECT id, name, kind, coa_id, is_active FROM categories ORDER BY FIELD(kind,'pendapatan','biaya','pajak','pembiayaan','transfer','lainnya'), name") : [],
            'kinds' => \App\Models\Lookup::KIND_LABEL,
            'unmappedAcc' => (int) Db::val('SELECT COUNT(*) FROM accounts WHERE coa_id IS NULL'), 'unmappedCat' => (int) Db::val('SELECT COUNT(*) FROM categories WHERE coa_id IS NULL'),
        ]);
    }

    /* ---------------- Belum Dipetakan ---------------- */
    public function unmapped(): Response
    {
        [$from, $to, $lock] = $this->period();
        // antrean berlaku untuk semua tanggal; Tutup bulan membatasinya ke periode terkunci
        $pending = $lock ? JournalService::pending($from, $to) : JournalService::pending();
        $groups = [];
        foreach ($pending as $p) {
            $net = [];   // per catatan: potongan (baris minus) mengurangi nilai kelompoknya, bukan jadi arus tersendiri
            foreach ($p['missing'] as $m) {
                $k = $m['t'] . ':' . $m['id'];
                $groups[$k] ??= ['t' => $m['t'], 'id' => $m['id'], 'name' => $m['name'], 'n' => 0, 'in' => '0.00', 'out' => '0.00'];
                $net[$k] = bcadd($net[$k] ?? '0.00', bcsub($m['in'], $m['out'], 2), 2);
            }
            foreach ($net as $k => $v) {
                $side = bccomp($v, '0', 2) >= 0 ? 'in' : 'out';
                $groups[$k]['n']++;
                $groups[$k][$side] = bcadd($groups[$k][$side], ltrim($v, '-'), 2);
            }
        }
        uasort($groups, static fn($a, $b) => [$a['t'], $b['n']] <=> [$b['t'], $a['n']]);
        $only = $this->req->str('only');
        $only = isset($groups[$only]) ? $only : '';
        $list = $only === '' ? $pending : array_values(array_filter($pending, static function ($p) use ($only) {
            foreach ($p['missing'] as $m) {
                if ($m['t'] . ':' . $m['id'] === $only) {
                    return true;
                }
            }
            return false;
        }));
        $list = array_reverse($list);   // terbaru di atas
        $per = 50;
        $pages = max(1, (int) ceil(count($list) / $per));
        $page = min($pages, max(1, $this->req->int('page')));
        $coa = JournalService::coa();
        Page::set(['title' => 'Jurnal', 'subtitle' => 'Catatan yang belum dijurnal karena rekening atau kategorinya belum punya akun', 'tabs' => $this->tabs('unmapped'), 'bodyClass' => 'jr-fit']);
        return $this->view('journal/unmapped', [
            'sum' => JournalService::pendingSum($pending), 'groups' => $groups, 'rows' => array_slice($list, ($page - 1) * $per, $per), 'total' => count($list),
            'only' => $only, 'page' => $page, 'pages' => $pages, 'coa' => $coa, 'isAdmin' => $this->isAdmin(), 'lock' => $lock,
        ]);
    }

    public function saveCoa(string $id = ''): Response
    {
        $name = mb_substr(trim($this->req->str('name')), 0, 160);
        $type = $this->req->str('type');
        $code = trim($this->req->str('code'));
        $sub = mb_substr(trim($this->req->str('subgroup')), 0, 60);
        $nb = $this->req->str('normal_balance');
        $back = '/journal/accounts' . ($id !== '' ? '?edit=' . (int) $id : '');
        if ($name === '' || !isset(JournalService::TYPES[$type])) {
            $this->flash('error', 'Nama akun wajib diisi dan kelompoknya harus valid.');
            return $this->redirect($back);
        }
        if (!in_array($nb, ['D', 'K'], true)) {
            $nb = in_array($type, ['asset', 'expense'], true) ? 'D' : 'K';
        }
        $active = $this->req->bool('is_active') ? 1 : 0;
        try {
            Db::tx(function () use ($id, $name, $type, $code, $sub, $nb, $active) {
                $new = ['name' => $name, 'type' => $type, 'subgroup' => $sub !== '' ? $sub : null, 'normal_balance' => $nb];
                if ($id === '') {
                    if (!preg_match('/^\d{6}$/', $code)) {
                        throw new RuntimeException('Kode akun wajib 6 angka (mis. 516100).');
                    }
                    if (Db::val('SELECT id FROM coa_accounts WHERE code = ?', [$code])) {
                        throw new RuntimeException('Kode akun sudah dipakai.');
                    }
                    $nid = Db::insert('coa_accounts', ['code' => $code] + $new);
                    Audit::log('coa_create', 'coa', (string) $nid, "Tambah akun $code $name", null, ['code' => $code] + $new);
                } else {
                    $old = Db::one('SELECT * FROM coa_accounts WHERE id = ?', [(int) $id]);
                    if (!$old) {
                        throw new HttpException('Akun tidak ditemukan.', 404);
                    }
                    if ((int) $old['is_system'] === 1) {
                        $active = 1;   // akun sistem tidak boleh dinonaktifkan; kelompok & saldo normal tetap
                        $new['type'] = $old['type'];
                        $new['normal_balance'] = $old['normal_balance'];
                    }
                    Db::update('coa_accounts', (int) $id, $new + ['is_active' => $active]);
                    Audit::log('coa_update', 'coa', $id, "Ubah akun {$old['code']} $name",
                        ['name' => $old['name'], 'type' => $old['type'], 'subgroup' => $old['subgroup'], 'normal_balance' => $old['normal_balance'], 'is_active' => $old['is_active']], $new + ['is_active' => $active]);
                }
                Version::bump('master');
            });
        } catch (RuntimeException $e) {
            $this->flash('error', $this->safeMessage($e));
            return $this->redirect($back);
        }
        JournalService::flush();
        $this->flash('success', 'Akun tersimpan.');
        return $this->redirect('/journal/accounts');
    }

    public function deleteCoa(string $id): Response
    {
        $c = Db::one('SELECT * FROM coa_accounts WHERE id = ?', [(int) $id]);
        if (!$c) {
            throw new HttpException('Akun tidak ditemukan.', 404);
        }
        $used = (int) Db::val('SELECT (SELECT COUNT(*) FROM accounts WHERE coa_id = ?) + (SELECT COUNT(*) FROM categories WHERE coa_id = ?) + (SELECT COUNT(*) FROM journal_lines WHERE coa_id = ?)', [(int) $id, (int) $id, (int) $id]);
        if ((int) $c['is_system'] === 1 || $used > 0) {
            $this->flash('error', 'Akun bawaan sistem atau yang masih dipakai (pemetaan / jurnal memorial) tidak dapat dihapus; nonaktifkan lewat Ubah.');
            return $this->redirect('/journal/accounts');
        }
        Db::tx(function () use ($id, $c) {
            Db::q('DELETE FROM coa_accounts WHERE id = ?', [(int) $id]);
            Audit::log('coa_delete', 'coa', $id, "Hapus akun {$c['code']} {$c['name']}", ['code' => $c['code'], 'name' => $c['name'], 'type' => $c['type']], null);
            Version::bump('master');
        });
        JournalService::flush();
        $this->flash('success', 'Akun dihapus.');
        return $this->redirect('/journal/accounts');
    }

    private function backTo(): string
    {
        return $this->req->str('back') === 'unmapped' ? '/journal/unmapped' : '/journal/accounts';
    }

    /** Simpan pemetaan rekening → akun dan kategori → akun lawan. */
    public function saveMapping(): Response
    {
        $valid = array_flip(array_map('intval', array_keys(JournalService::coa())));
        $n = 0;
        Db::tx(function () use ($valid, &$n) {
            foreach (['accounts' => 'acc_coa', 'categories' => 'cat_coa'] as $table => $field) {
                $in = $this->req->post[$field] ?? [];
                if (!is_array($in)) {
                    continue;
                }
                foreach ($in as $rid => $cid) {
                    $rid = (int) $rid;
                    $cid = is_scalar($cid) ? (int) $cid : 0;
                    if ($rid <= 0 || ($cid > 0 && !isset($valid[$cid]))) {
                        continue;
                    }
                    $cur = Db::val("SELECT coa_id FROM `$table` WHERE id = ?", [$rid]);
                    if ((int) $cur !== $cid) {
                        Db::q("UPDATE `$table` SET coa_id = ? WHERE id = ?", [$cid > 0 ? $cid : null, $rid]);
                        $n++;
                    }
                }
            }
            if ($n) {
                Audit::log('coa_mapping', 'coa', null, "Pemetaan akun Jurnal diperbarui ($n perubahan)");
                Version::bump('master');
                Version::bump('transactions');
            }
        });
        $this->flash('success', $n ? "Pemetaan tersimpan ($n perubahan)." : 'Tidak ada perubahan pemetaan.');
        return $this->redirect($this->backTo());
    }

    public function applyDefaults(): Response
    {
        $r = JournalService::applyDefaults();
        Version::bump('transactions');
        $this->flash('success', "Pemetaan bawaan diterapkan: {$r['categories']} kategori, {$r['accounts']} rekening. {$r['skipped']} kategori belum jelas akunnya dan dibiarkan kosong.");
        return $this->redirect($this->backTo());
    }
}
