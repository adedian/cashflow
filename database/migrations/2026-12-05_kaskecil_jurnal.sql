-- Revisi 5 Des 2026: kode bukti otomatis, menu Kas Kecil, dan menu Jurnal (Daftar Akun / Buku Besar / Neraca Saldo).
-- Aman diulang (IF NOT EXISTS / INSERT IGNORE). Jalankan SEBELUM kode baru dipasang; setelah itu jalankan GRANT di bawah bila akun DB aplikasi
-- dibatasi per tabel (hosting InfinityFree: semua hak sudah ada, tidak perlu).

-- 1) Kode bukti otomatis: awalan per rekening & arah (kosong = BM untuk masuk, BK untuk keluar)
ALTER TABLE accounts
  ADD COLUMN IF NOT EXISTS voucher_prefix_in  VARCHAR(10) NULL COMMENT 'awalan kode bukti otomatis untuk mutasi masuk (kosong = BM)',
  ADD COLUMN IF NOT EXISTS voucher_prefix_out VARCHAR(10) NULL COMMENT 'awalan kode bukti otomatis untuk mutasi keluar (kosong = BK)',
  ADD COLUMN IF NOT EXISTS coa_id INT UNSIGNED NULL COMMENT 'akun jurnal (coa_accounts.id) untuk rekening ini';
-- awalan mengikuti kebiasaan kode lama di Excel (hanya bila rekening berkode ini ada & belum diisi)
UPDATE accounts SET voucher_prefix_in = 'BM',   voucher_prefix_out = 'BK'   WHERE code = 'BCA-HR'    AND voucher_prefix_in IS NULL AND voucher_prefix_out IS NULL;
UPDATE accounts SET voucher_prefix_in = 'BML',  voucher_prefix_out = 'BKL'  WHERE code = 'BCA-MJK'   AND voucher_prefix_in IS NULL AND voucher_prefix_out IS NULL;
UPDATE accounts SET voucher_prefix_in = 'BMTM', voucher_prefix_out = 'BKTM' WHERE code = 'TIME-LOAN' AND voucher_prefix_in IS NULL AND voucher_prefix_out IS NULL;

-- 2) Daftar Akun (COA) untuk Jurnal
CREATE TABLE IF NOT EXISTS coa_accounts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code       VARCHAR(20)  NOT NULL,
  name       VARCHAR(160) NOT NULL,
  type       ENUM('asset','liability','equity','revenue','expense') NOT NULL,
  is_system  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = akun bawaan sistem (kode tidak dapat diubah / tidak dapat dihapus)',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_coa_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE categories ADD COLUMN IF NOT EXISTS coa_id INT UNSIGNED NULL COMMENT 'akun lawan jurnal untuk kategori ini';

INSERT IGNORE INTO coa_accounts (code, name, type, is_system) VALUES
  ('1-1100', 'Kas Kecil',                              'asset',     1),
  ('1-1200', 'Piutang Usaha',                          'asset',     0),
  ('1-9000', 'Transfer Antar Rekening / Dana Transit', 'asset',     0),
  ('2-1100', 'Hutang Usaha',                           'liability', 0),
  ('2-2000', 'Hutang Bank / Pembiayaan',               'liability', 0),
  ('3-1000', 'Modal',                                  'equity',    0),
  ('3-9000', 'Saldo Awal',                             'equity',    1),
  ('4-1000', 'Pendapatan',                             'revenue',   0),
  ('6-1000', 'Beban Operasional',                      'expense',   0),
  ('6-2000', 'Beban Pajak',                            'expense',   0),
  ('6-9000', 'Pendapatan / Beban Lain-lain',           'expense',   0),
  ('9-9999', 'Belum Dipetakan (akun sementara)',       'asset',     1);

-- 3) Kas Kecil
CREATE TABLE IF NOT EXISTS petty_cash_entries (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_date        DATE NOT NULL,
  kind              ENUM('topup','expense','other_in') NOT NULL COMMENT 'topup = isi ulang dari bank; expense = pengeluaran; other_in = penerimaan lain',
  voucher_code      VARCHAR(30) NULL,
  description       VARCHAR(500) NOT NULL,
  counterparty      VARCHAR(255) NULL COMMENT 'penerima / pengambil / penyetor',
  category_id       INT UNSIGNED NULL,
  project_id        INT UNSIGNED NULL,
  amount            DECIMAL(18,2) NOT NULL,
  source_account_id INT UNSIGNED NULL COMMENT 'topup: rekening bank sumber',
  transaction_id    BIGINT UNSIGNED NULL COMMENT 'topup: transaksi bank yang dibuat otomatis',
  note              VARCHAR(500) NULL,
  created_by        INT UNSIGNED NULL,
  updated_by        INT UNSIGNED NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  voided_at         DATETIME NULL,
  voided_by         INT UNSIGNED NULL,
  void_reason       VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_pce_date (entry_date, id),
  KEY ix_pce_tx (transaction_id),
  KEY ix_pce_code (voucher_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Jurnal manual (jurnal otomatis dibentuk dari Transaksi & Kas Kecil, tidak disimpan)
CREATE TABLE IF NOT EXISTS journal_entries (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_date   DATE NOT NULL,
  voucher_code VARCHAR(30) NULL,
  description  VARCHAR(500) NOT NULL,
  created_by   INT UNSIGNED NULL,
  updated_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  voided_at    DATETIME NULL,
  voided_by    INT UNSIGNED NULL,
  void_reason  VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_je_date (entry_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS journal_lines (
  id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_id BIGINT UNSIGNED NOT NULL,
  line_no  SMALLINT UNSIGNED NOT NULL,
  coa_id   INT UNSIGNED NOT NULL,
  debit    DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  credit   DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  memo     VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_jl_entry (entry_id, line_no),
  KEY ix_jl_coa (coa_id),
  CONSTRAINT fk_jl_entry FOREIGN KEY (entry_id) REFERENCES journal_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GRANT untuk akun DB aplikasi yang dibatasi per tabel (lokal; ganti nama akun/host sesuai .env), lalu FLUSH PRIVILEGES:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON <db>.coa_accounts       TO '<akun>'@'127.0.0.1';
--   GRANT SELECT, INSERT, UPDATE, DELETE ON <db>.petty_cash_entries TO '<akun>'@'127.0.0.1';
--   GRANT SELECT, INSERT, UPDATE, DELETE ON <db>.journal_entries    TO '<akun>'@'127.0.0.1';
--   GRANT SELECT, INSERT, UPDATE, DELETE ON <db>.journal_lines      TO '<akun>'@'127.0.0.1';
