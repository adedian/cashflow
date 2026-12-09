<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Db;
use App\Core\Page;
use App\Core\Response;
use App\Models\Lookup;
use App\Services\Audit;
use App\Services\Filters;
use App\Services\LedgerService;
use App\Services\PartyService;
use App\Services\Version;

/** Master data: kategori, proyek, rekening, pemetaan kategori Excel. Hanya Super Admin (diatur di routes). */
final class MasterController extends Controller
{
    private const KINDS = ['pendapatan', 'biaya', 'pajak', 'pembiayaan', 'transfer', 'lainnya'];

    public function index(): Response
    {
        $tab = in_array($this->req->str('tab'), ['categories', 'projects', 'accounts', 'counterparties', 'suppliers', 'parties', 'products', 'opening', 'mapping'], true) ? $this->req->str('tab') : 'categories';
        $tabs = [];
        foreach (['categories' => 'Kategori', 'projects' => 'Proyek', 'accounts' => 'Rekening', 'counterparties' => 'Rekening Lawan', 'suppliers' => 'Supplier', 'parties' => 'Customer', 'products' => 'Barang', 'opening' => 'Saldo Awal', 'mapping' => 'Pemetaan Excel'] as $k => $l) {
            $tabs[] = ['href' => url('/master?tab=' . $k), 'label' => $l, 'active' => $k === $tab];
        }
        Page::set(['title' => 'Master Data', 'subtitle' => 'Kategori, proyek, rekening, saldo awal, dan pemetaan kategori dari Excel', 'tabs' => $tabs, 'scripts' => ['master.js'], 'bodyClass' => $tab === 'accounts' ? null : 'master-fit']);
        $data = ['tab' => $tab, 'kinds' => Lookup::KIND_LABEL];
        if ($tab === 'categories') {
            $data['rows'] = Db::all('SELECT c.*, (SELECT COUNT(DISTINCT t.id) FROM transactions t LEFT JOIN transaction_items i ON i.transaction_id = t.id WHERE t.voided_at IS NULL AND (t.category_id = c.id OR i.category_id = c.id)) AS n FROM categories c ORDER BY FIELD(c.kind,\'pendapatan\',\'biaya\',\'pajak\',\'pembiayaan\',\'transfer\',\'lainnya\'), c.name');
        } elseif ($tab === 'projects') {
            $data['rows'] = Db::all('SELECT p.*, (SELECT COUNT(DISTINCT t.id) FROM transactions t LEFT JOIN transaction_items i ON i.transaction_id = t.id WHERE t.voided_at IS NULL AND (t.project_id = p.id OR i.project_id = p.id)) AS n FROM projects p ORDER BY p.name');
        } elseif ($tab === 'accounts') {
            $data['rows'] = Db::all('SELECT a.*, (SELECT COUNT(*) FROM transactions t WHERE t.account_id = a.id) AS n, pt.name AS party_name FROM accounts a LEFT JOIN parties pt ON pt.id = a.party_id ORDER BY a.sort_order, a.id');
            $data['partyOpts'] = Db::all('SELECT id, name FROM parties WHERE is_active = 1 OR id IN (SELECT party_id FROM accounts WHERE party_id IS NOT NULL) ORDER BY name');   // pilihan "Pihak terkait" (mutasi lawan otomatis)
            $editId = $this->req->int('edit', 0);
            $data['edit'] = null;
            foreach ($data['rows'] as $r) {
                if ((int) $r['id'] === $editId) { $data['edit'] = $r; }
            }
        } elseif ($tab === 'counterparties') {
            $data['parties'] = Db::all('SELECT name FROM parties WHERE is_active = 1 ORDER BY name');
            // unlinked: transaksi bernama pihak ini yang kolom rekeningnya masih kosong (hanya dihitung bila pihak itu punya tepat SATU rekening, jadi tak ambigu)
            $data['rows'] = Db::all("SELECT c.*, p.name AS party_name, (SELECT COUNT(*) FROM transactions t WHERE t.counterparty_detail = c.label AND t.voided_at IS NULL) AS n,
                (SELECT COUNT(*) FROM transactions t WHERE p.id IS NOT NULL AND t.counterparty = p.name AND t.voided_at IS NULL AND (t.counterparty_detail IS NULL OR t.counterparty_detail = '')
                    AND (SELECT COUNT(*) FROM counterparty_accounts c2 WHERE c2.party_id = c.party_id) = 1) AS unlinked
                FROM counterparty_accounts c LEFT JOIN parties p ON p.id = c.party_id ORDER BY COALESCE(p.name, c.label), c.label");   // abjad A–Z menurut kolom Pihak (tanpa pihak: menurut label)
        } elseif ($tab === 'suppliers') {
            $data['rows'] = Db::all('SELECT s.*, (SELECT COUNT(*) FROM debts d WHERE d.supplier_id = s.id AND d.voided_at IS NULL) AS n FROM suppliers s ORDER BY s.name');
        } elseif ($tab === 'parties') {
            $data['rows'] = Db::all('SELECT p.*, (SELECT COUNT(*) FROM transactions t WHERE t.counterparty = p.name AND t.voided_at IS NULL) AS n FROM parties p ORDER BY p.name');
        } elseif ($tab === 'products') {
            $data['rows'] = Db::all('SELECT * FROM products ORDER BY name');
        } elseif ($tab === 'opening') {
            $first = [];
            foreach (Db::all('SELECT account_id, MIN(tx_date) AS d FROM transactions GROUP BY account_id') as $r) {
                $first[(int) $r['account_id']] = $r['d'];
            }
            $rows = LedgerService::accounts(null, false);
            foreach ($rows as &$r) {
                $r['first_tx'] = $first[(int) $r['id']] ?? null;
            }
            unset($r);
            $data['rows'] = $rows;
        } else {
            $counts = [];
            foreach (Db::all('SELECT category_raw, COUNT(*) AS n FROM transactions WHERE category_raw IS NOT NULL GROUP BY category_raw') as $r) {
                $counts[$r['category_raw']] = (int) $r['n'];
            }
            $rows = Db::all(
                'SELECT m.id, m.raw_text, m.category_id, m.project_id, c.name AS category_name, c.kind, p.name AS project_name
                 FROM category_map m LEFT JOIN categories c ON c.id = m.category_id LEFT JOIN projects p ON p.id = m.project_id'
            );
            foreach ($rows as &$r) {
                $r['n'] = $counts[$r['raw_text']] ?? 0;
            }
            unset($r);
            usort($rows, static fn($a, $b) => [$b['n'], $a['raw_text']] <=> [$a['n'], $b['raw_text']]);
            $data['rows'] = $rows;
            $data['categories'] = Lookup::categories();
            $data['projects'] = Lookup::projects();
        }
        return $this->view('master/index', $data);
    }

    private function back(string $tab): Response
    {
        return $this->redirect('/master?tab=' . $tab);
    }

    private function name(string $key, int $max): string
    {
        return mb_substr(trim($this->req->str($key)), 0, $max);
    }

    /* ---------- kategori ---------- */
    public function saveCategory(string $id = ''): Response
    {
        $name = $this->name('name', 120);
        $kind = $this->req->str('kind');
        if ($name === '' || !in_array($kind, self::KINDS, true)) {
            $this->flash('error', 'Nama kategori wajib diisi dan jenis harus valid.');
            return $this->back('categories');
        }
        $dup = Db::val('SELECT id FROM categories WHERE name = ? AND id <> ?', [$name, (int) $id]);
        if ($dup) {
            $this->flash('error', 'Nama kategori sudah dipakai.');
            return $this->back('categories');
        }
        Db::tx(function () use ($id, $name, $kind) {
            if ($id === '') {
                $new = Db::insert('categories', ['name' => $name, 'kind' => $kind]);
                Audit::log('category_create', 'category', (string) $new, "Tambah kategori $name ($kind)", null, ['name' => $name, 'kind' => $kind]);
            } else {
                $old = Db::one('SELECT * FROM categories WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Kategori tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('categories', (int) $id, ['name' => $name, 'kind' => $kind, 'is_active' => $active]);
                Audit::log('category_update', 'category', $id, "Ubah kategori $name", ['name' => $old['name'], 'kind' => $old['kind'], 'is_active' => $old['is_active']], ['name' => $name, 'kind' => $kind, 'is_active' => $active]);
            }
            Version::bump('master');
            Version::bump('transactions'); // jenis kategori memengaruhi dashboard & laporan
        });
        $this->flash('success', 'Kategori tersimpan.');
        return $this->back('categories');
    }

    /* ---------- proyek ---------- */
    public function saveProject(string $id = ''): Response
    {
        $name = $this->name('name', 160);
        if ($name === '') {
            $this->flash('error', 'Nama proyek wajib diisi.');
            return $this->back('projects');
        }
        if (Db::val('SELECT id FROM projects WHERE name = ? AND id <> ?', [$name, (int) $id])) {
            $this->flash('error', 'Nama proyek sudah dipakai.');
            return $this->back('projects');
        }
        Db::tx(function () use ($id, $name) {
            if ($id === '') {
                $new = Db::insert('projects', ['name' => $name]);
                Audit::log('project_create', 'project', (string) $new, "Tambah proyek $name", null, ['name' => $name]);
            } else {
                $old = Db::one('SELECT * FROM projects WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Proyek tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('projects', (int) $id, ['name' => $name, 'is_active' => $active]);
                Audit::log('project_update', 'project', $id, "Ubah proyek $name", ['name' => $old['name'], 'is_active' => $old['is_active']], ['name' => $name, 'is_active' => $active]);
            }
            Version::bump('master');
            Version::bump('transactions');
        });
        $this->flash('success', 'Proyek tersimpan.');
        return $this->back('projects');
    }

    /** Samarkan nomor rekening untuk jejak audit (hanya 4 digit terakhir). */
    private static function maskNo(?string $no): ?string
    {
        return ($no === null || $no === '') ? null : '****' . substr($no, -4);
    }

    /* ---------- rekening ---------- */
    public function saveAccount(string $id = ''): Response
    {
        $name = $this->name('name', 120);
        $limitRaw = trim($this->req->str('credit_limit'));
        $limit = $limitRaw === '' ? null : parse_amount($limitRaw);
        $sort = max(0, min(999, $this->req->int('sort_order', 0)));
        $retry = $id === '' ? 'accounts' : 'accounts&edit=' . (int) $id; // gagal validasi → kembali ke formulir yang sama
        if ($name === '' || ($limitRaw !== '' && $limit === null)) {
            $this->flash('error', 'Nama wajib diisi dan limit harus berupa nominal valid.');
            return $this->back($retry);
        }
        // informasi rekening untuk dashboard: nomor lengkap hanya digit (spasi/titik/strip dibuang), 6–30 digit
        $bank = $this->name('bank_name', 80) ?: null;
        $holder = $this->name('account_holder', 120) ?: null;
        $noRaw = trim($this->req->str('account_no'));
        $no = null;
        if ($noRaw !== '') {
            $digits = preg_replace('/[\s.\-]/', '', $noRaw);
            if (!preg_match('/^\d{6,30}$/', $digits)) {
                $this->flash('error', 'Nomor rekening harus berupa 6–30 digit angka.');
                return $this->back($retry);
            }
            $no = $digits;
        }
        // 4 digit terakhir: otomatis dari nomor lengkap; jika nomor kosong, pakai isian manual (tanpa nomor lengkap)
        $hint = $no !== null ? substr($no, -4) : (preg_replace('/\D/', '', $this->name('acct_hint', 8)) ?: null);
        $show = $this->req->bool('show_on_dashboard') ? 1 : 0;
        $vsee = $this->req->bool('viewer_can_see_no') ? 1 : 0;
        // Pihak terkait: transaksi dengan Pihak ini otomatis menghasilkan mutasi lawan di rekening ini (MirrorService). Satu Pihak = satu rekening.
        $partyId = $this->req->int('party_id', 0);
        if ($partyId > 0) {
            $curParty = $id === '' ? 0 : (int) Db::val('SELECT COALESCE(party_id, 0) FROM accounts WHERE id = ?', [(int) $id]);
            if (!Db::val('SELECT id FROM parties WHERE id = ? AND (is_active = 1 OR id = ?)', [$partyId, $curParty])) {
                $this->flash('error', 'Pihak terkait tidak valid.');
                return $this->back($retry);
            }
            if ($other = Db::one('SELECT name FROM accounts WHERE party_id = ? AND id <> ? LIMIT 1', [$partyId, (int) $id])) {
                $this->flash('error', 'Pihak itu sudah dipakai rekening ' . $other['name'] . '. Satu Pihak hanya boleh mewakili satu rekening.');
                return $this->back($retry);
            }
        }
        // awalan kode bukti otomatis (BM/BK bila kosong); 1–10 huruf/angka
        $info = ['bank_name' => $bank, 'account_holder' => $holder, 'account_no' => $no, 'show_on_dashboard' => $show, 'viewer_can_see_no' => $vsee, 'party_id' => $partyId > 0 ? $partyId : null,
            'voucher_prefix_in' => \App\Services\VoucherCode::cleanPrefix($this->req->str('voucher_prefix_in')), 'voucher_prefix_out' => \App\Services\VoucherCode::cleanPrefix($this->req->str('voucher_prefix_out'))];
        Db::tx(function () use ($id, $name, $limit, $hint, $sort, $info) {
            if ($id === '') {
                $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $this->name('code', 20)));
                $kind = $this->req->str('kind') === 'facility' ? 'facility' : 'bank';
                if ($kind === 'bank') {
                    $limit = null;   // Bank HR tidak memakai limit
                }
                $mode = $this->req->str('balance_mode') === 'liability' ? 'liability' : 'asset';
                $open = parse_amount($this->req->str('opening_balance') ?: '0', true);
                $od = Filters::date($this->req->str('opening_date'));
                if ($code === '' || $open === null || $od === null) {
                    throw new \App\Core\HttpException('Kode, saldo awal, dan tanggal saldo awal wajib valid.', 422);
                }
                if (Db::val('SELECT id FROM accounts WHERE code = ?', [$code])) {
                    throw new \App\Core\HttpException('Kode rekening sudah dipakai.', 422);
                }
                $new = Db::insert('accounts', ['code' => $code, 'name' => $name, 'kind' => $kind, 'balance_mode' => $mode, 'credit_limit' => $limit, 'opening_balance' => $open, 'opening_date' => $od, 'acct_hint' => $hint, 'sort_order' => $sort] + $info);
                Audit::log('account_create', 'account', (string) $new, "Tambah rekening $name ($code)", null, ['code' => $code, 'name' => $name, 'opening_balance' => $open, 'account_no' => self::maskNo($info['account_no'])]);
            } else {
                $old = Db::one('SELECT * FROM accounts WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Rekening tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('accounts', (int) $id, ['name' => $name, 'credit_limit' => $limit, 'acct_hint' => $hint, 'sort_order' => $sort, 'is_active' => $active] + $info);
                // nomor lengkap tidak ditulis ke audit log; hanya 4 digit terakhir
                Audit::log(
                    'account_update', 'account', $id, "Ubah rekening $name",
                    ['name' => $old['name'], 'credit_limit' => $old['credit_limit'], 'is_active' => $old['is_active'], 'bank_name' => $old['bank_name'], 'account_holder' => $old['account_holder'], 'account_no' => self::maskNo($old['account_no']), 'party_id' => $old['party_id'] ?? null, 'show_on_dashboard' => $old['show_on_dashboard'], 'viewer_can_see_no' => $old['viewer_can_see_no']],
                    ['name' => $name, 'credit_limit' => $limit, 'is_active' => $active, 'bank_name' => $info['bank_name'], 'account_holder' => $info['account_holder'], 'account_no' => self::maskNo($info['account_no']), 'party_id' => $info['party_id'], 'show_on_dashboard' => $show, 'viewer_can_see_no' => $vsee]
                );
            }
            Version::bump('master');
            Version::bump('transactions');
        });
        $this->flash('success', 'Rekening tersimpan.');
        return $this->back('accounts');
    }

    /** Hapus rekening: hanya bila belum pernah dipakai transaksi (termasuk yang dibatalkan); selain itu cukup dinonaktifkan. */
    public function deleteAccount(string $id): Response
    {
        $old = Db::one('SELECT * FROM accounts WHERE id = ?', [(int) $id]);
        if (!$old) { throw new \App\Core\HttpException('Rekening tidak ditemukan.', 404); }
        if ((int) Db::val('SELECT COUNT(*) FROM transactions WHERE account_id = ?', [(int) $id]) > 0) {
            $this->flash('error', 'Rekening ' . $old['code'] . ' sudah punya transaksi sehingga tidak dapat dihapus. Nonaktifkan lewat Edit bila tidak dipakai lagi.');
            return $this->back('accounts');
        }
        Db::tx(function () use ($id, $old) {
            Db::q('DELETE FROM accounts WHERE id = ?', [(int) $id]);
            Audit::log('account_delete', 'account', $id, 'Hapus rekening ' . $old['name'] . ' (' . $old['code'] . ')', ['code' => $old['code'], 'name' => $old['name'], 'opening_balance' => $old['opening_balance'], 'account_no' => self::maskNo($old['account_no'])], null);
            Version::bump('master');
            Version::bump('transactions');
        });
        $this->flash('success', 'Rekening ' . $old['code'] . ' dihapus.');
        return $this->back('accounts');
    }

    /* ---------- customer / pihak penerima-pembayar (dropdown Pihak di formulir Transaksi) ---------- */
    public function saveParty(string $id = ''): Response
    {
        $name = PartyService::clean($this->req->str('name'));
        if ($name === '') {
            $this->flash('error', 'Nama customer wajib diisi.');
            return $this->back('parties');
        }
        if (Db::val('SELECT id FROM parties WHERE name = ? AND id <> ?', [$name, (int) $id])) {
            $this->flash('error', 'Customer tersebut sudah ada.');
            return $this->back('parties');
        }
        $renamed = 0;
        Db::tx(function () use ($id, $name, &$renamed) {
            if ($id === '') {
                $new = Db::insert('parties', ['name' => $name]);
                Audit::log('party_create', 'party', (string) $new, "Tambah customer $name", null, ['name' => $name]);
            } else {
                $old = Db::one('SELECT * FROM parties WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Customer tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('parties', (int) $id, ['name' => $name, 'is_active' => $active]);
                if ($old['name'] !== $name) {
                    // transaksi menyimpan salinan nama; ikut diperbarui agar konsisten dengan master
                    $renamed = Db::q('UPDATE transactions SET counterparty = ? WHERE counterparty = ?', [$name, $old['name']])->rowCount();
                }
                Audit::log('party_update', 'party', $id, "Ubah customer $name" . ($renamed ? " ($renamed transaksi diperbarui)" : ''), ['name' => $old['name'], 'is_active' => $old['is_active']], ['name' => $name, 'is_active' => $active]);
            }
            Version::bump('master');
            if ($renamed) { Version::bump('transactions'); }
        });
        $this->flash('success', 'Customer tersimpan.' . ($renamed ? " $renamed transaksi diperbarui." : ''));
        return $this->back('parties');
    }

    /** Tambah pihak dari dropdown formulir Transaksi (JSON). Nama yang sudah ada dikembalikan apa adanya (tidak ganda). */
    public function createPartyApi(): Response
    {
        $name = PartyService::clean($this->req->str('name'));
        if ($name === '' || mb_strlen(trim((string) preg_replace('/\s+/', ' ', $this->req->str('name')))) > 255) {   // clean() memotong; panjang asli diperiksa agar tidak tersimpan terpotong diam-diam
            return $this->fail('Nama customer wajib diisi (maks. 255 karakter).');
        }
        $existing = PartyService::canonical($name);
        if ($existing !== null) {
            return $this->ok(['name' => $existing, 'created' => false]);
        }
        Db::tx(function () use ($name) {
            $id = Db::insert('parties', ['name' => $name]);
            Audit::log('party_create', 'party', (string) $id, "Tambah customer $name (dari formulir Transaksi)", null, ['name' => $name]);
            Version::bump('master');
        });
        return $this->ok(['name' => $name, 'created' => true]);
    }

    /** Tambah cepat kategori dari formulir Transaksi (JSON). Nama yang sudah ada dikembalikan apa adanya (tidak ganda). */
    public function createCategoryApi(): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 120));
        // Jenis tidak lagi dipilih di dialog tambah cepat: ditentukan dari arah transaksi (masuk → pendapatan, keluar → biaya);
        // dapat diubah di Master Data → Kategori. Parameter "kind" lama tetap diterima bila valid.
        $kind = $this->req->str('kind');
        if ($kind === '') {
            $kind = $this->req->str('dir') === 'in' ? 'pendapatan' : 'biaya';
        }
        if ($name === '' || !in_array($kind, self::KINDS, true)) {
            return $this->fail('Nama kategori wajib diisi.');
        }
        $row = Db::one('SELECT id, name, kind, is_active FROM categories WHERE name = ?', [$name]);
        if ($row) {
            if (!(int) $row['is_active']) {
                return $this->fail('Kategori “' . $row['name'] . '” sudah ada tetapi nonaktif. Aktifkan di Master Data → Kategori.');
            }
            return $this->ok(['id' => (int) $row['id'], 'name' => $row['name'], 'kind' => $row['kind'], 'kind_label' => Lookup::KIND_LABEL[$row['kind']] ?? $row['kind'], 'created' => false]);
        }
        $id = 0;
        Db::tx(function () use ($name, $kind, &$id) {
            $id = (int) Db::insert('categories', ['name' => $name, 'kind' => $kind]);
            Audit::log('category_create', 'category', (string) $id, "Tambah kategori $name ($kind) (dari formulir Transaksi)", null, ['name' => $name, 'kind' => $kind]);
            Version::bump('master');
        });
        return $this->ok(['id' => $id, 'name' => $name, 'kind' => $kind, 'kind_label' => Lookup::KIND_LABEL[$kind] ?? $kind, 'created' => true]);
    }

    /** Tambah cepat proyek dari formulir Transaksi (JSON). */
    public function createProjectApi(): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 160));
        if ($name === '') {
            return $this->fail('Nama proyek wajib diisi.');
        }
        $row = Db::one('SELECT id, name, is_active FROM projects WHERE name = ?', [$name]);
        if ($row) {
            if (!(int) $row['is_active']) {
                return $this->fail('Proyek “' . $row['name'] . '” sudah ada tetapi nonaktif. Aktifkan di Master Data → Proyek.');
            }
            return $this->ok(['id' => (int) $row['id'], 'name' => $row['name'], 'created' => false]);
        }
        $id = 0;
        Db::tx(function () use ($name, &$id) {
            $id = (int) Db::insert('projects', ['name' => $name]);
            Audit::log('project_create', 'project', (string) $id, "Tambah proyek $name (dari formulir Transaksi)", null, ['name' => $name]);
            Version::bump('master');
        });
        return $this->ok(['id' => $id, 'name' => $name, 'created' => true]);
    }

    /** Tambah cepat supplier / vendor / pihak pemberi hutang dari formulir Hutang (JSON). Nama yang sudah ada (tanpa beda huruf besar/kecil) dikembalikan apa adanya. */
    public function createSupplierApi(): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 160));
        if ($name === '') {
            return $this->fail('Nama supplier wajib diisi.');
        }
        $row = Db::one('SELECT id, name, is_active FROM suppliers WHERE LOWER(name) = LOWER(?)', [$name]);
        if ($row) {
            if (!(int) $row['is_active']) {
                return $this->fail('Supplier “' . $row['name'] . '” sudah ada tetapi nonaktif. Aktifkan di Master Data → Supplier.');
            }
            return $this->ok(['id' => (int) $row['id'], 'name' => $row['name'], 'created' => false]);
        }
        $id = 0;
        Db::tx(function () use ($name, &$id) {
            $id = (int) Db::insert('suppliers', ['name' => $name]);
            Audit::log('supplier_create', 'supplier', (string) $id, "Tambah supplier $name (dari formulir Hutang)", null, ['name' => $name]);
            Version::bump('master');
        });
        return $this->ok(['id' => $id, 'name' => $name, 'created' => true]);
    }

    /**
     * Tambah cepat Bank / rekening pihak dari formulir Transaksi (JSON). Isian: bank, account_no (6–30 digit), party (opsional, nama pihak di master).
     * Label = "<Bank> <No>"; pemilik disimpan di party_id. Tidak membuat data ganda: label yang sama, atau bank + nomor yang sama (juga pada rekening lama
     * yang hanya berupa teks label), mengembalikan rekening yang sudah ada.
     */
    public function createCounterpartyApi(): Response
    {
        $bank = preg_replace('/\s+/', ' ', $this->name('bank', 80));
        $digits = preg_replace('/[\s.\-]/', '', trim($this->req->str('account_no')));
        $partyIn = PartyService::clean($this->req->str('party'));
        if ($bank === '') {
            return $this->fail('Nama bank wajib diisi.');
        }
        if (!preg_match('/^\d{6,30}$/', (string) $digits)) {
            return $this->fail('Nomor rekening harus berupa 6–30 digit angka.');
        }
        $partyName = null;
        $partyId = null;
        if ($partyIn !== '') {
            $partyName = PartyService::canonical($partyIn);
            if ($partyName !== null) {
                $partyId = (int) Db::val('SELECT id FROM parties WHERE name = ?', [$partyName]);
            }
        }
        $label = mb_substr($bank . ' ' . $digits, 0, 255);   // pemilik tersimpan di party_id (kolom Pihak), tidak lagi ditulis "a.n. …" di label
        $esc = static fn(string $s): string => addcslashes($s, '%_\\');
        // 1) rekening yang sama (bank + nomor) — juga mengenali label lama bebas-teks yang memuat bank & nomor tsb
        $same = Db::all(
            "SELECT id, label, is_active, party_id FROM counterparty_accounts
             WHERE label = ? OR (account_no = ? AND bank_name = ?)
                OR (REPLACE(REPLACE(REPLACE(label, ' ', ''), '-', ''), '.', '') LIKE ? AND label LIKE ?)
             ORDER BY is_active DESC, id",
            [$label, $digits, $bank, '%' . $esc($digits) . '%', '%' . $esc($bank) . '%']
        );
        foreach ($same as $r) {
            if (!(int) $r['is_active']) {
                return $this->fail('Rekening “' . $r['label'] . '” sudah ada tetapi nonaktif. Aktifkan di Master Data → Rekening Lawan.');
            }
        }
        if ($same) {
            $r = $same[0];
            if ($partyIn !== '' && $r['party_id'] !== null && (int) $r['party_id'] !== (int) $partyId) {
                return $this->fail('Rekening ini sudah terdaftar atas pihak lain (“' . $r['label'] . '”).');
            }
            return $this->ok(['id' => (int) $r['id'], 'label' => $r['label'], 'created' => false]);
        }
        $id = 0;
        $newParty = false;
        Db::tx(function () use ($bank, $digits, $label, $partyIn, &$partyName, &$partyId, &$newParty, &$id) {
            if ($partyIn !== '' && $partyId === null) {
                // pihak belum ada di master: dibuat sekaligus (validasi & pencegahan duplikat sama seperti Master Data → Customer)
                $partyId = (int) PartyService::ensure($partyIn);
                $partyName = $partyIn;
                $newParty = true;
                Audit::log('party_create', 'party', (string) $partyId, "Tambah customer $partyIn (dari tambah cepat rekening pihak)", null, ['name' => $partyIn]);
            }
            $id = (int) Db::insert('counterparty_accounts', ['label' => $label, 'party_id' => $partyId, 'bank_name' => $bank, 'account_no' => $digits]);
            Audit::log('cpa_create', 'counterparty_account', (string) $id, "Tambah rekening lawan $label (dari formulir Transaksi)", null, ['label' => $label, 'party_id' => $partyId]);
            Version::bump('master');
        });
        return $this->ok(['id' => $id, 'label' => $label, 'created' => true, 'party' => $partyName, 'party_created' => $newParty]);
    }

    /* ---------- supplier (dropdown Nama supplier di formulir Hutang) ---------- */
    public function saveSupplier(string $id = ''): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 160));
        if ($name === '') {
            $this->flash('error', 'Nama supplier wajib diisi.');
            return $this->back('suppliers');
        }
        if (Db::val('SELECT id FROM suppliers WHERE name = ? AND id <> ?', [$name, (int) $id])) {
            $this->flash('error', 'Supplier tersebut sudah ada.');
            return $this->back('suppliers');
        }
        $renamed = 0;
        Db::tx(function () use ($id, $name, &$renamed) {
            if ($id === '') {
                $new = Db::insert('suppliers', ['name' => $name]);
                Audit::log('supplier_create', 'supplier', (string) $new, "Tambah supplier $name", null, ['name' => $name]);
            } else {
                $old = Db::one('SELECT * FROM suppliers WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Supplier tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('suppliers', (int) $id, ['name' => $name, 'is_active' => $active]);
                if ($old['name'] !== $name) {
                    // hutang menyimpan salinan nama untuk tampilan/ekspor; ikut diperbarui agar konsisten dengan master
                    $renamed = Db::q('UPDATE debts SET supplier = ? WHERE supplier_id = ?', [$name, (int) $id])->rowCount();
                }
                Audit::log('supplier_update', 'supplier', $id, "Ubah supplier $name" . ($renamed ? " ($renamed hutang diperbarui)" : ''), ['name' => $old['name'], 'is_active' => $old['is_active']], ['name' => $name, 'is_active' => $active]);
            }
            Version::bump('master');
            if ($renamed) { Version::bump('debts'); }
        });
        $this->flash('success', 'Supplier tersimpan.' . ($renamed ? " $renamed hutang diperbarui." : ''));
        return $this->back('suppliers');
    }

    /* ---------- barang (nama unik, satuan & harga satuan acuan opsional) ---------- */
    public function saveProduct(string $id = ''): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 160));
        $unit = preg_replace('/\s+/', ' ', $this->name('unit', 30)) ?: null;
        $priceRaw = trim($this->req->str('price'));
        $price = $priceRaw === '' ? null : parse_amount($priceRaw);
        if ($name === '') {
            $this->flash('error', 'Nama barang wajib diisi.');
            return $this->back('products');
        }
        if ($priceRaw !== '' && $price === null) {
            $this->flash('error', 'Harga satuan harus berupa nominal valid (tidak boleh negatif).');
            return $this->back('products');
        }
        if (Db::val('SELECT id FROM products WHERE name = ? AND id <> ?', [$name, (int) $id])) {
            $this->flash('error', 'Barang tersebut sudah ada.');
            return $this->back('products');
        }
        Db::tx(function () use ($id, $name, $unit, $price) {
            if ($id === '') {
                $new = Db::insert('products', ['name' => $name, 'unit' => $unit, 'price' => $price]);
                Audit::log('product_create', 'product', (string) $new, "Tambah barang $name", null, ['name' => $name, 'unit' => $unit, 'price' => $price]);
            } else {
                $old = Db::one('SELECT * FROM products WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Barang tidak ditemukan.', 404); }
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('products', (int) $id, ['name' => $name, 'unit' => $unit, 'price' => $price, 'is_active' => $active]);
                Audit::log('product_update', 'product', $id, "Ubah barang $name", ['name' => $old['name'], 'unit' => $old['unit'], 'price' => $old['price'], 'is_active' => $old['is_active']], ['name' => $name, 'unit' => $unit, 'price' => $price, 'is_active' => $active]);
            }
            Version::bump('master');
        });
        $this->flash('success', 'Barang tersimpan.');
        return $this->back('products');
    }

    /** Tambah cepat barang dari formulir Piutang Lampu (JSON). Nama yang sudah ada (tanpa beda huruf besar/kecil) dikembalikan apa adanya. */
    public function createProductApi(): Response
    {
        $name = preg_replace('/\s+/', ' ', $this->name('name', 160));
        if ($name === '') {
            return $this->fail('Nama barang wajib diisi.');
        }
        $row = Db::one('SELECT id, name, is_active FROM products WHERE name = ?', [$name]);
        if ($row) {
            if (!(int) $row['is_active']) {
                return $this->fail('Barang “' . $row['name'] . '” sudah ada tetapi nonaktif. Aktifkan di Master Data → Barang.');
            }
            return $this->ok(['id' => (int) $row['id'], 'name' => $row['name'], 'created' => false]);
        }
        $id = 0;
        Db::tx(function () use ($name, &$id) {
            $id = (int) Db::insert('products', ['name' => $name]);
            Audit::log('product_create', 'product', (string) $id, "Tambah barang $name (dari formulir Piutang Lampu)", null, ['name' => $name]);
            Version::bump('master');
        });
        return $this->ok(['id' => $id, 'name' => $name, 'created' => true]);
    }

    /* ---------- rekening lawan (pihak penerima/pembayar) ---------- */
    /**
     * Satu rekening lawan = Pihak (supplier/customer, master Customer) + Bank + No. rekening + Nama pemilik rekening.
     * Form tambah mengirim party/bank/account_no/account_holder (label = "Bank No"); form ubah per baris mengirim party/label/account_holder.
     * Pihak yang diketik: sudah ada di master -> rekening ditautkan ke pihak itu; belum ada -> nama pihak yang sekarang diganti (bila tidak dipakai
     * rekening lain) atau pihak baru dibuat. Transaksi yang memakai rekening ini ikut diperbarui agar Pihak & rekening tetap serasi.
     */
    public function saveCounterparty(string $id = ''): Response
    {
        $label = preg_replace('/\s+/', ' ', $this->name('label', 255));
        $bank = preg_replace('/\s+/', ' ', $this->name('bank', 80));
        $digits = preg_replace('/[\s.\-]/', '', trim($this->req->str('account_no')));
        if ($label === '' && $bank !== '') {
            if ($digits !== '' && !preg_match('/^\d{6,30}$/', (string) $digits)) {
                $this->flash('error', 'Nomor rekening harus berupa 6–30 digit angka.');
                return $this->back('counterparties');
            }
            $label = mb_substr($bank . ($digits !== '' ? ' ' . $digits : ''), 0, 255);
        }
        if ($label === '') {
            $this->flash('error', 'Bank / rekening wajib diisi.');
            return $this->back('counterparties');
        }
        if (Db::val('SELECT id FROM counterparty_accounts WHERE label = ? AND id <> ?', [$label, (int) $id])) {
            $this->flash('error', 'Rekening lawan tersebut sudah ada.');
            return $this->back('counterparties');
        }
        // bagian terstruktur dibaca dari label ("<Bank> <No>"); label bebas ("Autodebit") tidak punya bank/no terstruktur
        $bankName = null; $accountNo = null;
        if (preg_match('/^(.*\S)\s+(\d{6,30})$/u', $label, $m)) {
            $bankName = mb_substr($m[1], 0, 80);
            $accountNo = $m[2];
        }
        $holder = PartyService::clean($this->req->str('account_holder'));
        if (mb_strlen($holder) > 160) {
            $this->flash('error', 'Nama pemilik rekening maksimal 160 karakter.');
            return $this->back('counterparties');
        }
        $partyIn = PartyService::clean($this->req->str('party'));
        $renamed = 0;
        $partyNote = '';
        Db::tx(function () use ($id, $label, $holder, $partyIn, $bankName, $accountNo, &$renamed, &$partyNote) {
            $old = null;
            $oldPartyName = null;
            if ($id !== '') {
                $old = Db::one('SELECT * FROM counterparty_accounts WHERE id = ?', [(int) $id]);
                if (!$old) { throw new \App\Core\HttpException('Rekening lawan tidak ditemukan.', 404); }
                if ($old['party_id'] !== null) {
                    $oldPartyName = Db::val('SELECT name FROM parties WHERE id = ?', [(int) $old['party_id']]);
                    $oldPartyName = $oldPartyName === null ? null : (string) $oldPartyName;
                }
            }
            // --- Pihak ---
            $partyId = $old['party_id'] ?? null;
            $partyChanged = false;
            if ($partyIn === '') {
                $partyId = null;
            } else {
                $canon = PartyService::canonical($partyIn);
                if ($canon !== null) {
                    $cid = (int) Db::val('SELECT id FROM parties WHERE name = ?', [$canon]);
                    if ($old && $old['party_id'] !== null && $cid === (int) $old['party_id']) {
                        // pihak yang sama; bila hanya huruf besar/kecil yang diubah, nama master ikut dibetulkan
                        if ($oldPartyName !== null && $oldPartyName !== $partyIn) {
                            Db::update('parties', $cid, ['name' => $partyIn]);
                            $renamed += Db::q('UPDATE transactions SET counterparty = ? WHERE counterparty = ?', [$partyIn, $oldPartyName])->rowCount();
                            Audit::log('party_update', 'party', (string) $cid, "Ubah customer $partyIn (dari Master Rekening Lawan)", ['name' => $oldPartyName], ['name' => $partyIn]);
                            $partyNote = " Nama pihak diubah menjadi “$partyIn”.";
                        }
                    } else {
                        $partyId = $cid;
                        $partyChanged = true;
                    }
                } else {
                    $shared = $old && $old['party_id'] !== null
                        ? (int) Db::val('SELECT COUNT(*) FROM counterparty_accounts WHERE party_id = ? AND id <> ?', [(int) $old['party_id'], (int) $id])
                        : 1;
                    if ($old && $old['party_id'] !== null && $shared === 0 && $oldPartyName !== null) {
                        // pihak ini hanya dipakai rekening ini -> ganti namanya (transaksi ikut, seperti Master Data → Customer)
                        Db::update('parties', (int) $old['party_id'], ['name' => $partyIn]);
                        $renamed += Db::q('UPDATE transactions SET counterparty = ? WHERE counterparty = ?', [$partyIn, $oldPartyName])->rowCount();
                        Audit::log('party_update', 'party', (string) $old['party_id'], "Ubah customer $partyIn (dari Master Rekening Lawan)", ['name' => $oldPartyName], ['name' => $partyIn]);
                        $partyNote = " Nama pihak diubah menjadi “$partyIn”.";
                    } else {
                        $partyId = (int) PartyService::ensure($partyIn);
                        Audit::log('party_create', 'party', (string) $partyId, "Tambah customer $partyIn (dari Master Rekening Lawan)", null, ['name' => $partyIn]);
                        $partyChanged = true;
                        $partyNote = " Pihak baru “$partyIn” dibuat.";
                    }
                }
            }
            $data = ['label' => $label, 'party_id' => $partyId, 'bank_name' => $bankName, 'account_no' => $accountNo, 'account_holder' => $holder !== '' ? $holder : null];
            if ($old === null) {
                $new = Db::insert('counterparty_accounts', $data);
                Audit::log('cpa_create', 'counterparty_account', (string) $new, "Tambah rekening lawan $label", null, ['label' => $label, 'party_id' => $partyId, 'account_holder' => $data['account_holder']]);
            } else {
                $active = $this->req->bool('is_active') ? 1 : 0;
                Db::update('counterparty_accounts', (int) $id, $data + ['is_active' => $active]);
                if ($old['label'] !== $label) {
                    // transaksi menyimpan salinan teks; ikut diperbarui agar tetap konsisten dengan master
                    $renamed += Db::q('UPDATE transactions SET counterparty_detail = ? WHERE counterparty_detail = ?', [$label, $old['label']])->rowCount();
                }
                if ($partyChanged && $partyId !== null && $oldPartyName !== null) {
                    // rekening dialihkan ke pihak lain: transaksi yang memakai rekening ini dan masih bernama pihak lama ikut dialihkan
                    $newName = (string) Db::val('SELECT name FROM parties WHERE id = ?', [(int) $partyId]);
                    if ($newName !== '' && $newName !== $oldPartyName) {
                        $renamed += Db::q('UPDATE transactions SET counterparty = ? WHERE counterparty_detail = ? AND counterparty = ?', [$newName, $label, $oldPartyName])->rowCount();
                    }
                }
                Audit::log('cpa_update', 'counterparty_account', $id, "Ubah rekening lawan $label" . ($renamed ? " ($renamed transaksi diperbarui)" : ''),
                    ['label' => $old['label'], 'party_id' => $old['party_id'], 'account_holder' => $old['account_holder'], 'is_active' => $old['is_active']],
                    ['label' => $label, 'party_id' => $partyId, 'account_holder' => $data['account_holder'], 'is_active' => $active]);
            }
            Version::bump('master');
            if ($renamed) { Version::bump('transactions'); }
        });
        $hint = '';
        $saved = Db::one('SELECT id, party_id FROM counterparty_accounts WHERE label = ?', [$label]);
        if ($saved && $saved['party_id'] !== null) {
            $pending = $this->unlinkedFor((int) $saved['id']);
            if ($pending > 0) { $hint = " Ada $pending transaksi pihak ini yang belum punya rekening — klik “Tautkan” di baris rekening ini untuk menghubungkannya."; }
        }
        $this->flash('success', 'Rekening lawan tersimpan.' . $partyNote . ($renamed ? " $renamed transaksi diperbarui." : '') . $hint);
        return $this->back('counterparties');
    }

    /** Jumlah transaksi (tidak dibatalkan) bernama pihak rekening ini yang kolom rekeningnya kosong; 0 bila pihak punya lebih dari satu rekening (ambigu). */
    private function unlinkedFor(int $id): int
    {
        $c = Db::one('SELECT c.id, c.label, c.party_id, p.name AS party_name FROM counterparty_accounts c JOIN parties p ON p.id = c.party_id WHERE c.id = ?', [$id]);
        if (!$c || (int) Db::val('SELECT COUNT(*) FROM counterparty_accounts WHERE party_id = ?', [(int) $c['party_id']]) !== 1) {
            return 0;
        }
        return (int) Db::val("SELECT COUNT(*) FROM transactions WHERE counterparty = ? AND voided_at IS NULL AND (counterparty_detail IS NULL OR counterparty_detail = '')", [$c['party_name']]);
    }

    /** Hubungkan transaksi pihak ini yang belum punya rekening ke rekening ini (hanya bila pihak itu punya tepat satu rekening). */
    public function attachCounterparty(string $id): Response
    {
        $c = Db::one('SELECT c.id, c.label, c.party_id, p.name AS party_name FROM counterparty_accounts c LEFT JOIN parties p ON p.id = c.party_id WHERE c.id = ?', [(int) $id]);
        if (!$c) { throw new \App\Core\HttpException('Rekening lawan tidak ditemukan.', 404); }
        if ($c['party_id'] === null) {
            $this->flash('error', 'Isi dulu kolom Pihak rekening ini, lalu klik Simpan.');
            return $this->back('counterparties');
        }
        if ((int) Db::val('SELECT COUNT(*) FROM counterparty_accounts WHERE party_id = ?', [(int) $c['party_id']]) !== 1) {
            $this->flash('error', 'Pihak ini punya lebih dari satu rekening, jadi transaksinya tidak bisa ditautkan otomatis. Pilih rekening di formulir Transaksi.');
            return $this->back('counterparties');
        }
        $n = 0;
        Db::tx(function () use ($c, &$n) {
            $n = Db::q("UPDATE transactions SET counterparty_detail = ? WHERE counterparty = ? AND voided_at IS NULL AND (counterparty_detail IS NULL OR counterparty_detail = '')", [$c['label'], $c['party_name']])->rowCount();
            if ($n) {
                Audit::log('cpa_attach', 'counterparty_account', (string) $c['id'], "Tautkan $n transaksi pihak {$c['party_name']} ke rekening lawan {$c['label']}", null, ['label' => $c['label'], 'party' => $c['party_name'], 'transactions' => $n]);
                Version::bump('transactions');
            }
        });
        $this->flash('success', $n ? "$n transaksi pihak “{$c['party_name']}” kini terhubung ke rekening {$c['label']}." : 'Tidak ada transaksi yang perlu ditautkan.');
        return $this->back('counterparties');
    }

    /* ---------- saldo awal rekening ---------- */
    public function saveOpening(string $id): Response
    {
        $acc = Db::one('SELECT * FROM accounts WHERE id = ?', [(int) $id]);
        if (!$acc) {
            throw new \App\Core\HttpException('Rekening tidak ditemukan.', 404);
        }
        $open = parse_amount($this->req->str('opening_balance') ?: '0', true);
        $date = Filters::date($this->req->str('opening_date'));
        if ($open === null || $date === null) {
            $this->flash('error', 'Saldo awal harus berupa nominal valid dan tanggal saldo awal wajib diisi.');
            return $this->back('opening');
        }
        $first = Db::val('SELECT MIN(tx_date) FROM transactions WHERE account_id = ?', [(int) $id]);
        if ($first && $date > $first) {
            $this->flash('error', 'Tanggal saldo awal ' . $acc['code'] . ' tidak boleh setelah transaksi pertamanya (' . fmt_date($first) . ').');
            return $this->back('opening');
        }
        if ($open === bcadd((string) $acc['opening_balance'], '0', 2) && $date === $acc['opening_date']) {
            $this->flash('warn', 'Tidak ada perubahan pada saldo awal ' . $acc['code'] . '.');
            return $this->back('opening');
        }
        Db::tx(function () use ($id, $acc, $open, $date) {
            Db::update('accounts', (int) $id, ['opening_balance' => $open, 'opening_date' => $date]);
            Audit::log('account_opening', 'account', $id, 'Ubah saldo awal rekening ' . $acc['code'],
                ['opening_balance' => $acc['opening_balance'], 'opening_date' => $acc['opening_date']],
                ['opening_balance' => $open, 'opening_date' => $date]);
            Version::bump('master');
            Version::bump('transactions');   // saldo, dashboard, laporan, dan proyeksi ikut berubah
        });
        $this->flash('success', 'Saldo awal ' . $acc['code'] . ' tersimpan.');
        return $this->back('opening');
    }

    /* ---------- pemetaan kategori Excel -> kategori + proyek ---------- */
    public function saveMapping(string $id): Response
    {
        $m = Db::one('SELECT * FROM category_map WHERE id = ?', [(int) $id]);
        if (!$m) {
            throw new \App\Core\HttpException('Pemetaan tidak ditemukan.', 404);
        }
        $cat = $this->req->int('category_id');
        $proj = $this->req->int('project_id');
        if ($cat <= 0 || !Db::one('SELECT id FROM categories WHERE id = ?', [$cat]) || ($proj > 0 && !Db::one('SELECT id FROM projects WHERE id = ?', [$proj]))) {
            $this->flash('error', 'Pilih kategori yang valid.');
            return $this->back('mapping');
        }
        $n = (int) Db::tx(function () use ($m, $cat, $proj) {
            Db::update('category_map', (int) $m['id'], ['category_id' => $cat, 'project_id' => $proj > 0 ? $proj : null]);
            $n = Db::q('UPDATE transactions SET category_id = ?, project_id = ? WHERE category_raw = ?', [$cat, $proj > 0 ? $proj : null, $m['raw_text']])->rowCount();
            Audit::log('category_map_update', 'category_map', (string) $m['id'], "Pemetaan '{$m['raw_text']}' diubah ($n transaksi diperbarui)", ['category_id' => $m['category_id'], 'project_id' => $m['project_id']], ['category_id' => $cat, 'project_id' => $proj > 0 ? $proj : null]);
            Version::bump('master');
            Version::bump('transactions');
            return $n;
        });
        $this->flash('success', "Pemetaan disimpan; $n transaksi diperbarui.");
        return $this->back('mapping');
    }
}
