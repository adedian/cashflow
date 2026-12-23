<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Page;
use App\Core\Response;
use App\Models\Lookup;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\Filters;
use App\Services\PartyService;
use App\Services\PettyCashService;
use App\Services\VoucherCode;
use RuntimeException;

/** Menu Kas Kecil: buku kas terpisah dari bank. Hak akses: petty_cash.view/create/edit/delete (config/permissions.php); saldo awal khusus Super Admin. Dana dari bank datang dari Transaksi (lihat PettyCashService). */
final class PettyCashController extends Controller
{
    private function isAdmin(): bool
    {
        return ($this->user()['role'] ?? '') === 'super_admin';
    }

    /* ---------------- buku kas kecil ---------------- */
    public function index(): Response
    {
        $f = PettyCashService::filters($this->req, $this->isAdmin());
        ['from' => $from, 'to' => $to, 'lock' => $lock, 'kind' => $kind, 'q' => $q, 'void' => $includeVoid, 'status' => $status] = $f;
        $book = PettyCashService::book($from, $to, $kind, $q, $includeVoid, $status);
        [$open, $openDate] = PettyCashService::opening();
        $actions = export_button('kaskecil', array_filter(['from' => $from, 'to' => $to, 'kind' => $kind, 'q' => $q, 'status' => $status], static fn($v) => $v !== ''), 'btn btn-light')
            . ($this->can('petty_cash.create') ? '<a class="btn btn-orange" href="' . e(url('/petty-cash/new')) . '"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah catatan</a>' : '');
        Page::set(['title' => 'Kas Kecil', 'subtitle' => 'Buku kas kecil: dana dari Transaksi bank, pengeluaran, dan saldo kas', 'actions' => $actions, 'scripts' => ['petty.js']]);
        return $this->view('petty/index', [
            'book' => $book, 'from' => $from, 'to' => $to, 'kind' => $kind, 'q' => $q, 'status' => $status, 'includeVoid' => $includeVoid, 'lock' => $lock,
            'balance' => PettyCashService::balance(), 'open' => $open, 'openDate' => $openDate, 'isAdmin' => $this->isAdmin(),
            'canCreate' => $this->can('petty_cash.create'), 'canViewTx' => $this->can('transactions.view'),
        ]);
    }

    /* ---------------- detail ---------------- */
    private function load(int $id): array
    {
        $e = Db::one(
            'SELECT e.*, c.name AS category_name, p.name AS project_name, a.name AS source_name, t.voucher_code AS tx_code, t.voided_at AS tx_void,
                    uc.full_name AS created_name, uv.full_name AS voided_name
             FROM petty_cash_entries e LEFT JOIN categories c ON c.id = e.category_id LEFT JOIN projects p ON p.id = e.project_id
             LEFT JOIN accounts a ON a.id = e.source_account_id LEFT JOIN transactions t ON t.id = e.transaction_id
             LEFT JOIN users uc ON uc.id = e.created_by LEFT JOIN users uv ON uv.id = e.voided_by WHERE e.id = ? AND e.transaction_id IS NULL',
            [$id]
        );
        if (!$e) {
            throw new HttpException('Catatan kas kecil tidak ditemukan.', 404);
        }
        return $e;
    }

    public function show(string $id): Response
    {
        $e = $this->load((int) $id);
        // panah ◀ ▶: catatan sebelumnya (lebih lama) / berikutnya (lebih baru) menurut urutan buku kas kecil (tanggal, id); yang dibatalkan dilewati
        $nav = '';
        foreach (['prev' => ['<', 'DESC', 'chev-l', 'Sebelumnya', 'Panah kiri', 'paling awal'], 'next' => ['>', 'ASC', 'chev-r', 'Berikutnya', 'Panah kanan', 'paling akhir']] as $dir => [$op, $ord, $ico, $lbl, $key, $edge]) {
            $n = Db::one("SELECT id, voucher_code, entry_date FROM petty_cash_entries WHERE voided_at IS NULL AND transaction_id IS NULL AND (entry_date, id) $op (?, ?) ORDER BY entry_date $ord, id $ord LIMIT 1", [$e['entry_date'], (int) $e['id']]);
            if ($n) {
                $nav .= '<a class="btn btn-light btn-nav" data-tx-nav="' . $dir . '" href="' . e(url('/petty-cash/' . (int) $n['id'])) . '" title="' . e("$lbl: " . ($n['voucher_code'] ?: 'Tanpa kode bukti') . ' · ' . fmt_date($n['entry_date']) . " ($key)") . '" aria-label="' . e($lbl) . '"><svg class="i"><use href="#i-' . $ico . '"/></svg></a>';
            } else {
                $nav .= '<span class="btn btn-light btn-nav is-disabled" aria-disabled="true" title="Ini catatan ' . $edge . '"><svg class="i"><use href="#i-' . $ico . '"/></svg></span>';
            }
        }
        $actions = $nav . '<a class="btn btn-light" href="' . e(url('/petty-cash')) . '">Kembali</a>';
        if ($this->can('petty_cash.create')) {
            $actions .= '<a class="btn btn-light" href="' . e(url('/petty-cash/new')) . '"><svg class="i i-sm"><use href="#i-plus"/></svg>Tambah catatan</a>';
        }
        if ($this->can('petty_cash.edit') && $e['voided_at'] === null) {
            $actions .= '<a class="btn btn-orange" href="' . e(url('/petty-cash/' . (int) $e['id'] . '/edit')) . '"><svg class="i i-sm"><use href="#i-edit"/></svg>Ubah</a>';
        }
        Page::set(['title' => 'Detail kas kecil', 'subtitle' => ($e['voucher_code'] ?: '-') . ' · ' . fmt_date($e['entry_date']), 'actions' => $actions, 'scripts' => ['tx-nav.js']]);
        return $this->view('petty/show', ['e' => $e, 'lines' => PettyCashService::lines($e), 'canDelete' => $this->can('petty_cash.delete'), 'isAdmin' => $this->isAdmin()]);
    }

    /* ---------------- tambah / ubah ---------------- */
    /** Baris uraian untuk formulir: dari kiriman (saat galat) atau dari rincian tersimpan; bentuk lama (satu uraian) menjadi satu baris. */
    private function lineRows(array $t): array
    {
        if (is_array($t['line_desc'] ?? null)) {
            $rows = [];
            foreach (array_values($t['line_desc']) as $i => $d) {
                $rows[] = ['description' => is_scalar($d) ? (string) $d : '', 'category_id' => $t['line_cat'][$i] ?? '', 'project_id' => $t['line_proj'][$i] ?? '', 'amount' => $t['line_amount'][$i] ?? ''];
            }
            return $rows;
        }
        if (isset($t['lines']) && is_array($t['lines'])) {
            return array_map(static fn($l) => ['description' => $l['description'], 'category_id' => $l['category_id'] ?? '', 'project_id' => $l['project_id'] ?? '', 'amount' => money($l['amount'], false)], $t['lines']);
        }
        return [['description' => (string) ($t['description'] ?? ''), 'category_id' => $t['category_id'] ?? '', 'project_id' => $t['project_id'] ?? '', 'amount' => (string) ($t['amount'] ?? '')]];
    }

    private function form(array $t, array $errors, ?int $id, int $status = 200): Response
    {
        Page::set(['title' => $id ? 'Ubah catatan kas kecil' : 'Tambah catatan kas kecil', 'subtitle' => 'Kode bukti dibuat otomatis (KK = keluar, KM = masuk)', 'scripts' => ['petty.js']]);
        $r = $this->view('petty/form', ['t' => $t, 'lineRows' => $this->lineRows($t), 'errors' => $errors, 'id' => $id, 'parties' => PartyService::options((string) ($t['counterparty'] ?? '')), 'categories' => Lookup::categories(), 'projects' => Lookup::projects(), 'balance' => PettyCashService::balance()]);
        return $status === 200 ? $r : new Response($r->body, $status, $r->headers);
    }

    public function create(): Response
    {
        $kind = $this->req->str('kind');
        return $this->form(['kind' => isset(PettyCashService::FORM_KINDS[$kind]) ? $kind : 'expense', 'entry_date' => date('Y-m-d')], [], null);
    }

    public function store(): Response
    {
        [$d, $err] = PettyCashService::validate($this->req->post);
        if ($err) {
            return $this->form($this->req->post, $err, null, 422);
        }
        try {
            $id = PettyCashService::create($d, (int) $this->user()['id']);
        } catch (\Throwable $e) {
            app_log('petty create gagal: ' . $e->getMessage());
            return $this->form($this->req->post, ['_' => $this->safeMessage($e, 'Catatan gagal disimpan. Tidak ada data yang berubah. Silakan coba lagi.')], null, 500);
        }
        $this->flash('success', 'Catatan kas kecil tersimpan.');
        return $this->redirect('/petty-cash/' . $id);
    }

    public function edit(string $id): Response
    {
        $e = $this->load((int) $id);
        if ($e['voided_at'] !== null) {
            $this->flash('error', 'Catatan dibatalkan tidak dapat diubah. Pulihkan terlebih dahulu.');
            return $this->redirect('/petty-cash/' . (int) $id);
        }
        $e['lines'] = PettyCashService::lines($e);
        $e['amount'] = money($e['amount'], false);
        return $this->form($e, [], (int) $id);
    }

    public function update(string $id): Response
    {
        $old = $this->load((int) $id);
        [$d, $err] = PettyCashService::validate($this->req->post, $old);
        if ($err) {
            return $this->form($this->req->post + ['kind' => $old['kind']], $err, (int) $id, 422);
        }
        try {
            PettyCashService::update((int) $id, $d, (int) $this->user()['id']);
        } catch (RuntimeException $e) {
            return $this->form($this->req->post + ['kind' => $old['kind']], ['_' => $this->safeMessage($e)], (int) $id, 409);
        }
        $this->flash('success', 'Perubahan tersimpan.');
        return $this->redirect('/petty-cash/' . (int) $id);
    }

    public function void(string $id): Response
    {
        $this->load((int) $id);
        try {
            PettyCashService::void((int) $id, (int) $this->user()['id'], $this->req->str('reason'));
            $this->flash('success', 'Catatan dibatalkan (tidak lagi dihitung dalam saldo). Riwayat tetap tersimpan.');
        } catch (RuntimeException $e) {
            $this->flash('error', $this->safeMessage($e));
        }
        return $this->redirect('/petty-cash/' . (int) $id);
    }

    public function restore(string $id): Response
    {
        $this->load((int) $id);
        try {
            PettyCashService::restore((int) $id, (int) $this->user()['id']);
            $this->flash('success', 'Catatan dipulihkan.');
        } catch (RuntimeException $e) {
            $this->flash('error', $this->safeMessage($e));
        }
        return $this->redirect('/petty-cash/' . (int) $id);
    }

    /** Saldo awal kas kecil (Super Admin). */
    public function saveOpening(): Response
    {
        $amount = parse_amount($this->req->str('opening_balance') === '' ? '0' : $this->req->str('opening_balance'), true);
        $date = Filters::date($this->req->str('opening_date'));
        if ($amount === null || $date === null || bccomp($amount, '9999999999999.99', 2) > 0) {
            $this->flash('error', 'Saldo awal harus berupa nominal valid dan tanggalnya wajib diisi.');
            return $this->redirect('/petty-cash');
        }
        [$oa, $od] = PettyCashService::opening();
        Db::tx(function () use ($amount, $date, $oa, $od) {
            Setting::set('petty_opening_balance', $amount);
            Setting::set('petty_opening_date', $date);
            Audit::log('petty_opening', 'setting', 'petty_opening_balance', 'Saldo awal kas kecil ' . money($amount) . ' per ' . $date, ['balance' => $oa, 'date' => $od], ['balance' => $amount, 'date' => $date]);
            \App\Services\Version::bump('transactions');
        });
        $this->flash('success', 'Saldo awal kas kecil tersimpan.');
        return $this->redirect('/petty-cash');
    }

    /** Pratinjau kode bukti otomatis (JSON): ?kind=&date= */
    public function voucherNext(): Response
    {
        $this->releaseSession();
        $kind = $this->req->str('kind');
        if (!isset(PettyCashService::FORM_KINDS[$kind])) {
            return $this->json(['ok' => true, 'code' => null]);
        }
        $date = Filters::date($this->req->str('date')) ?? date('Y-m-d');
        return $this->json(['ok' => true, 'code' => VoucherCode::preview('petty_cash_entries', PettyCashService::isIn($kind) ? PettyCashService::PREFIX_IN : PettyCashService::PREFIX_OUT, $date)]);
    }
}
