<?php
declare(strict_types=1);

/**
 * Katalog hak akses (meniru modul "Hak Akses" di sistem stok): modul → aksi → peran yang diizinkan SECARA BAWAAN.
 * - Super Admin selalu boleh semua aksi di katalog ini (tidak ditulis per aksi).
 * - Pengguna non-Super Admin mengikuti bawaan perannya, kecuali ada penyesuaian per-pengguna (tabel user_permissions:
 *   'allow' memberi, 'deny' mencabut) yang diatur di menu Pengguna → Hak akses.
 * - Menu/aksi yang tidak ada di katalog (Master Data, Impor, Audit Log, Pengguna, Pengaturan, Proyeksi, Catatan, tutup bulan, dst.)
 *   tetap khusus Super Admin dan tidak bisa disesuaikan.
 * Kunci izin = "modul.aksi" (mis. debt_usaha.create).
 */
return [
    // peran yang dikenal sistem (kunci = users.role); urutan = urutan tampil
    'roles' => [
        'super_admin' => 'Super Admin',
        'accounting'  => 'Accounting',
        'viewer'      => 'Viewer',
    ],
    'actions' => [
        'view'   => 'Lihat',
        'create' => 'Tambah',
        'edit'   => 'Ubah',
        'delete' => 'Batalkan / Hapus',
    ],
    'modules' => [
        'transactions' => ['label' => 'Transaksi', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => [], 'edit' => [], 'delete' => [],
        ]],
        'debt_usaha' => ['label' => 'Hutang Usaha', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => ['accounting'], 'edit' => ['accounting'], 'delete' => [],
        ]],
        'debt_direksi' => ['label' => 'Hutang Direksi', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => [], 'edit' => [], 'delete' => [],
        ]],
        'debt_lain' => ['label' => 'Hutang Lain-lain', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => [], 'edit' => [], 'delete' => [],
        ]],
        // "Piutang usaha" = tab Piutang Proyek (termasuk Invoice Belum Terbit)
        'invoice_proyek' => ['label' => 'Piutang Usaha (Piutang Proyek)', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => ['accounting'], 'edit' => ['accounting'], 'delete' => [],
        ]],
        'invoice_lampu' => ['label' => 'Piutang Lampu', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => ['accounting'], 'edit' => ['accounting'], 'delete' => [],
        ]],
        'invoice_lain' => ['label' => 'Piutang Lain-lain', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => [], 'edit' => [], 'delete' => [],
        ]],
        // Kas Kecil (buku kas terpisah dari bank) & Jurnal (jurnal otomatis dari Transaksi/Kas Kecil + jurnal manual).
        // Daftar Akun / pemetaan akun, saldo awal kas kecil, dan saklar Tutup bulan tetap khusus Super Admin.
        'petty_cash' => ['label' => 'Kas Kecil', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => ['accounting'], 'edit' => ['accounting'], 'delete' => [],
        ]],
        'journal' => ['label' => 'Jurnal (jurnal memorial)', 'actions' => [
            'view' => ['viewer', 'accounting'], 'create' => [], 'edit' => [], 'delete' => [],
        ]],
    ],
];
