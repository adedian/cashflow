<?php
declare(strict_types=1);

/**
 * Daftar rute. Format: [metode, pola, 'Controller@aksi', akses]
 * akses: 'public' (tanpa login) | 'any' (semua peran yang dikenal) | 'admin' (super_admin saja)
 * | 'perm:modul.aksi|modul.aksi' (salah satu hak akses di config/permissions.php: bawaan peran + penyesuaian per pengguna; Super Admin selalu boleh)
 * Rute yang tidak terdaftar di sini otomatis 404; akses tidak terdeklarasi tidak ada (deny by default).
 */
return [
    // --- auth ---
    ['GET',  '/login',  'AuthController@showLogin', 'public'],
    ['POST', '/login',  'AuthController@login',     'public'],
    ['POST', '/logout', 'AuthController@logout',    'any'],

    // --- PWA (manifest, service worker, halaman offline; tanpa data sensitif) ---
    ['GET', '/manifest.webmanifest', 'PwaController@manifest', 'public'],
    ['GET', '/sw.js',                'PwaController@worker',   'public'],
    ['GET', '/offline',              'PwaController@offline',  'public'],

    // --- dashboard ---
    ['GET', '/', 'DashboardController@index', 'any'],
    ['GET', '/api/dashboard', 'DashboardController@data', 'any'],
    ['GET', '/api/changes', 'DashboardController@changes', 'any'],

    // --- transaksi ---
    ['GET',  '/transactions',              'TransactionController@index',   'perm:transactions.view'],
    ['GET',  '/transactions/new',          'TransactionController@create',  'perm:transactions.create'],
    ['POST', '/transactions',              'TransactionController@store',   'perm:transactions.create'],
    ['POST', '/transactions/tutup-bulan',  'TransactionController@tutupBulan', 'admin'],
    ['GET',  '/api/voucher-next',          'TransactionController@voucherNext', 'perm:transactions.create|transactions.edit'],
    ['GET',  '/api/refs',                  'TransactionController@refs',    'perm:transactions.create|transactions.edit'],
    ['POST', '/api/refs',                  'TransactionController@createRef', 'perm:transactions.create|transactions.edit'],
    ['GET',  '/api/debt-open',             'TransactionController@debtOpen', 'perm:transactions.create'],
    ['GET',  '/transactions/{id}',         'TransactionController@show',    'perm:transactions.view'],
    ['GET',  '/transactions/{id}/edit',    'TransactionController@edit',    'perm:transactions.edit'],
    ['POST', '/transactions/{id}',         'TransactionController@update',  'perm:transactions.edit'],
    ['POST', '/transactions/{id}/void',    'TransactionController@void',    'perm:transactions.delete'],
    ['POST', '/transactions/{id}/restore', 'TransactionController@restore', 'perm:transactions.delete'],

    // --- rekening & laporan ---
    ['GET', '/accounts',       'AccountsController@index', 'any'],
    ['GET', '/reports',        'ReportController@index',   'any'],
    ['GET', '/api/reports',    'ReportController@data',    'any'],

    // --- piutang proyek (invoice) ---
    ['GET',  '/invoices',                'InvoiceController@index',  'perm:invoice_proyek.view|invoice_lampu.view|invoice_lain.view'],
    ['GET',  '/invoices/new',            'InvoiceController@create', 'perm:invoice_proyek.create|invoice_lampu.create|invoice_lain.create'],
    ['GET',  '/invoices/{id}',           'InvoiceController@show',   'perm:invoice_proyek.view|invoice_lampu.view|invoice_lain.view'],
    ['POST', '/invoices/{id}/link',      'InvoiceController@linkForecast',   'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices/{id}/tx',        'InvoiceController@linkTx',         'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices/{id}/unlink',    'InvoiceController@unlinkForecast', 'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices',                'InvoiceController@store',  'perm:invoice_proyek.create|invoice_lampu.create|invoice_lain.create'],
    ['GET',  '/invoices/{id}/edit',      'InvoiceController@edit',   'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['GET',  '/invoices/{id}/issue',     'InvoiceController@issueForm', 'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices/{id}/issue',     'InvoiceController@issue',  'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices/{id}/work-status', 'InvoiceController@workStatus', 'admin'],
    ['POST', '/invoices/{id}',           'InvoiceController@update', 'perm:invoice_proyek.edit|invoice_lampu.edit|invoice_lain.edit'],
    ['POST', '/invoices/{id}/docs',      'InvoiceController@updateDocs', 'perm:invoice_proyek.edit'],
    ['POST', '/invoices/{id}/delete',    'InvoiceController@delete', 'perm:invoice_proyek.delete|invoice_lampu.delete|invoice_lain.delete'],

    // --- hutang (kewajiban ke supplier/vendor) ---
    ['GET',  '/debts',                         'DebtController@index',         'perm:debt_usaha.view|debt_direksi.view|debt_lain.view'],
    ['GET',  '/debts/new',                     'DebtController@create',        'perm:debt_usaha.create|debt_direksi.create|debt_lain.create'],
    ['POST', '/debts',                         'DebtController@store',         'perm:debt_usaha.create|debt_direksi.create|debt_lain.create'],
    ['GET',  '/debts/rekap',                   'DebtController@recap',         'perm:debt_usaha.view|debt_direksi.view|debt_lain.view'],
    ['GET',  '/debts/kartu',                   'DebtController@card',          'perm:debt_usaha.view|debt_direksi.view|debt_lain.view'],
    ['GET',  '/debts/{id}',                    'DebtController@show',          'perm:debt_usaha.view|debt_direksi.view|debt_lain.view'],
    ['GET',  '/debts/{id}/edit',               'DebtController@edit',          'perm:debt_usaha.edit|debt_direksi.edit|debt_lain.edit'],
    ['POST', '/debts/{id}',                    'DebtController@update',        'perm:debt_usaha.edit|debt_direksi.edit|debt_lain.edit'],
    ['POST', '/debts/{id}/void',               'DebtController@void',          'perm:debt_usaha.delete|debt_direksi.delete|debt_lain.delete'],
    ['POST', '/debts/{id}/restore',            'DebtController@restore',       'perm:debt_usaha.delete|debt_direksi.delete|debt_lain.delete'],
    ['POST', '/debts/{id}/link',               'DebtController@linkForecast',  'perm:debt_usaha.edit|debt_direksi.edit|debt_lain.edit'],
    ['POST', '/debts/{id}/unlink',             'DebtController@unlinkForecast','perm:debt_usaha.edit|debt_direksi.edit|debt_lain.edit'],
    ['POST', '/debts/{id}/payments/{pid}/delete', 'DebtController@deletePayment', 'perm:debt_usaha.edit|debt_direksi.edit|debt_lain.edit'],

    // --- kas kecil (buku kas terpisah dari bank) ---
    ['GET',  '/petty-cash',                  'PettyCashController@index',       'perm:petty_cash.view'],
    ['GET',  '/petty-cash/new',              'PettyCashController@create',      'perm:petty_cash.create'],
    ['GET',  '/petty-cash/voucher-next',     'PettyCashController@voucherNext', 'perm:petty_cash.create|petty_cash.edit'],
    ['POST', '/petty-cash/opening',          'PettyCashController@saveOpening', 'admin'],
    ['POST', '/petty-cash',                  'PettyCashController@store',       'perm:petty_cash.create'],
    ['GET',  '/petty-cash/{id}',             'PettyCashController@show',        'perm:petty_cash.view'],
    ['GET',  '/petty-cash/{id}/edit',        'PettyCashController@edit',        'perm:petty_cash.edit'],
    ['POST', '/petty-cash/{id}',             'PettyCashController@update',      'perm:petty_cash.edit'],
    ['POST', '/petty-cash/{id}/void',        'PettyCashController@void',        'perm:petty_cash.delete'],
    ['POST', '/petty-cash/{id}/restore',     'PettyCashController@restore',     'perm:petty_cash.delete'],

    // --- jurnal: umum (otomatis + manual), buku besar, neraca saldo, daftar akun, belum dipetakan; ubah akun & pemetaan khusus Super Admin ---
    ['GET',  '/journal',                     'JournalController@index',         'perm:journal.view'],
    ['GET',  '/journal/memorial',            'JournalController@memorial',      'perm:journal.view'],
    ['GET',  '/journal/ledger',              'JournalController@ledger',        'perm:journal.view'],
    ['GET',  '/journal/trial',               'JournalController@trial',         'perm:journal.view'],
    ['GET',  '/journal/accounts',            'JournalController@accounts',      'perm:journal.view'],
    ['GET',  '/journal/unmapped',            'JournalController@unmapped',      'perm:journal.view'],
    ['POST', '/journal/accounts',            'JournalController@saveCoa',       'admin'],
    ['POST', '/journal/accounts/{id}',       'JournalController@saveCoa',       'admin'],
    ['POST', '/journal/accounts/{id}/delete', 'JournalController@deleteCoa',    'admin'],
    ['POST', '/journal/mapping',             'JournalController@saveMapping',   'admin'],
    ['POST', '/journal/defaults',            'JournalController@applyDefaults', 'admin'],
    ['GET',  '/journal/new',                 'JournalController@create',        'perm:journal.create'],
    ['POST', '/journal',                     'JournalController@store',         'perm:journal.create'],
    ['GET',  '/journal/{id}',                'JournalController@show',          'perm:journal.view'],
    ['GET',  '/journal/{id}/edit',           'JournalController@edit',          'perm:journal.edit'],
    ['POST', '/journal/{id}',                'JournalController@update',        'perm:journal.edit'],
    ['POST', '/journal/{id}/void',           'JournalController@void',          'perm:journal.delete'],
    ['POST', '/journal/{id}/restore',        'JournalController@restore',       'perm:journal.delete'],

    // --- proyeksi ---
    ['GET',  '/forecast',                'ForecastController@index',  'any'],
    ['POST', '/forecast/tutup-bulan',    'ForecastController@tutupBulan', 'admin'],
    ['POST', '/forecast/calc/{kind}/{id}', 'ForecastController@calc',   'admin'],
    ['GET',  '/forecast/new',            'ForecastController@create', 'admin'],
    ['GET',  '/forecast/{id}',           'ForecastController@show',   'any'],
    ['POST', '/forecast',                'ForecastController@store',  'admin'],
    ['GET',  '/forecast/{id}/edit',      'ForecastController@edit',   'admin'],
    ['POST', '/forecast/{id}',           'ForecastController@update', 'admin'],
    ['POST', '/forecast/{id}/delete',    'ForecastController@delete', 'admin'],
    ['POST', '/forecast/{id}/unpay',     'ForecastController@unpay',  'admin'],
    ['POST', '/forecast/{id}/close',     'ForecastController@close',  'admin'],
    ['POST', '/forecast/{id}/reopen',    'ForecastController@reopen', 'admin'],
    ['POST', '/forecast/{id}/link-debt',    'ForecastController@linkDebt',    'admin'],
    ['POST', '/forecast/{id}/link-invoice', 'ForecastController@linkInvoice', 'admin'],
    ['POST', '/forecast/{id}/make-debt',    'ForecastController@makeDebt',    'admin'],
    ['POST', '/forecast/{id}/unlink',       'ForecastController@unlink',      'admin'],

    // --- pengingat pembayaran (dashboard & ikon lonceng) ---
    ['GET',  '/reminders',               'ReminderController@index',  'any'],
    ['GET',  '/api/reminders',           'ReminderController@data',   'any'],

    // --- catatan ---
    ['GET',  '/notes',                   'NoteController@index',  'any'],
    ['GET',  '/api/notes/{id}',          'NoteController@show',   'any'],
    ['POST', '/notes',                   'NoteController@store',  'admin'],
    ['POST', '/notes/{id}',              'NoteController@update', 'admin'],
    ['POST', '/notes/{id}/delete',       'NoteController@delete', 'admin'],

    // --- cetak: pratinjau (PDF/Excel) lalu unduh ---
    ['GET', '/export/{doc}/preview',  'ExportController@preview',  'any'],
    ['GET', '/export/{doc}/download', 'ExportController@download', 'any'],
    ['POST', '/export/bukti/printed',  'ExportController@printed',  'any'],   // hitung cetak bukti BK/BM (hak sama dengan cetak bukti)

    // --- administrasi (Super Admin saja) ---
    ['GET',  '/master',                  'MasterController@index',        'admin'],
    ['POST', '/master/categories',       'MasterController@saveCategory', 'admin'],
    ['POST', '/master/categories/{id}',  'MasterController@saveCategory', 'admin'],
    ['POST', '/master/projects',         'MasterController@saveProject',  'admin'],
    ['POST', '/master/projects/{id}',    'MasterController@saveProject',  'admin'],
    ['POST', '/master/accounts',         'MasterController@saveAccount',  'admin'],
    ['POST', '/master/accounts/{id}',    'MasterController@saveAccount',  'admin'],
    ['POST', '/master/accounts/{id}/delete', 'MasterController@deleteAccount', 'admin'],
    ['POST', '/master/counterparties',   'MasterController@saveCounterparty', 'admin'],
    ['POST', '/master/counterparties/{id}', 'MasterController@saveCounterparty', 'admin'],
    ['POST', '/master/counterparties/{id}/attach', 'MasterController@attachCounterparty', 'admin'],
    ['POST', '/master/parties',          'MasterController@saveParty',    'admin'],
    ['POST', '/master/parties/{id}',     'MasterController@saveParty',    'admin'],
    ['POST', '/api/parties',             'MasterController@createPartyApi', 'perm:transactions.create|transactions.edit|petty_cash.create|petty_cash.edit|debt_usaha.create|debt_usaha.edit|debt_direksi.create|debt_direksi.edit|debt_lain.create|debt_lain.edit|invoice_proyek.create|invoice_proyek.edit|invoice_lampu.create|invoice_lampu.edit|invoice_lain.create|invoice_lain.edit'],
    ['POST', '/api/counterparties',      'MasterController@createCounterpartyApi', 'perm:transactions.create|transactions.edit|debt_usaha.create|debt_usaha.edit|debt_direksi.create|debt_direksi.edit|debt_lain.create|debt_lain.edit|invoice_proyek.create|invoice_proyek.edit|invoice_lampu.create|invoice_lampu.edit|invoice_lain.create|invoice_lain.edit'],
    ['POST', '/api/categories',        'MasterController@createCategoryApi', 'perm:transactions.create|transactions.edit'],
    ['POST', '/api/projects',            'MasterController@createProjectApi', 'perm:transactions.create|transactions.edit|debt_usaha.create|debt_usaha.edit|debt_direksi.create|debt_direksi.edit|debt_lain.create|debt_lain.edit|invoice_proyek.create|invoice_proyek.edit|invoice_lampu.create|invoice_lampu.edit|invoice_lain.create|invoice_lain.edit'],
    ['POST', '/api/suppliers',           'MasterController@createSupplierApi', 'perm:transactions.create|transactions.edit|debt_usaha.create|debt_usaha.edit|debt_direksi.create|debt_direksi.edit|debt_lain.create|debt_lain.edit'],
    ['POST', '/master/suppliers',        'MasterController@saveSupplier', 'admin'],
    ['POST', '/master/suppliers/{id}',   'MasterController@saveSupplier', 'admin'],
    ['POST', '/api/products',            'MasterController@createProductApi', 'perm:transactions.create|transactions.edit|invoice_proyek.create|invoice_proyek.edit|invoice_lampu.create|invoice_lampu.edit|invoice_lain.create|invoice_lain.edit'],
    ['POST', '/master/products',         'MasterController@saveProduct',  'admin'],
    ['POST', '/master/products/{id}',    'MasterController@saveProduct',  'admin'],
    ['POST', '/master/opening/{id}',    'MasterController@saveOpening',  'admin'],
    ['POST', '/master/mapping/{id}',     'MasterController@saveMapping',  'admin'],

    ['GET',  '/import',                  'ImportController@index',     'admin'],
    // Impor Excel/CSV berpemetaan (unggah -> pemetaan -> pratinjau -> konfirmasi -> laporan)
    ['POST', '/import/upload',           'ImportController@upload',    'admin'],
    ['GET',  '/import/map',              'ImportController@map',       'admin'],
    ['POST', '/import/review',           'ImportController@review',    'admin'],
    ['GET',  '/import/review',           'ImportController@reviewShow','admin'],
    ['POST', '/import/run',              'ImportController@run',       'admin'],
    ['POST', '/import/abort',            'ImportController@abort',     'admin'],
    ['GET',  '/import/{id}/report',      'ImportController@report',    'admin'],
    ['GET',  '/import/{id}/errors',      'ImportController@errors',    'admin'],
    ['POST', '/import/preview',          'ImportController@preview',   'admin'],
    ['POST', '/import/commit',           'ImportController@commit',    'admin'],
    ['POST', '/import/cancel',           'ImportController@cancel',    'admin'],
    ['POST', '/import/{id}/void',        'ImportController@voidBatch', 'admin'],

    ['GET',  '/audit',                   'AuditController@index', 'admin'],

    ['GET',  '/users',                   'UserController@index',         'admin'],
    ['POST', '/users',                   'UserController@create',        'admin'],
    ['POST', '/users/{id}/role',         'UserController@setRole',       'admin'],
    ['POST', '/users/{id}/status',       'UserController@setStatus',     'admin'],
    ['POST', '/users/{id}/reset',        'UserController@resetPassword', 'admin'],
    ['GET',  '/users/{id}/edit',         'UserController@edit',          'admin'],
    ['POST', '/users/{id}/edit',         'UserController@update',        'admin'],

    ['GET',  '/settings',                'SettingsController@index',    'admin'],
    ['POST', '/settings',                'SettingsController@save',     'admin'],
    ['POST', '/settings/backup',         'SettingsController@backup',   'admin'],
    ['GET',  '/settings/backup/{file}',  'SettingsController@download', 'admin'],

    // --- akun sendiri ---
    ['GET',  '/password', 'AccountController@showPassword', 'any'],
    ['POST', '/password', 'AccountController@savePassword', 'any'],
];
