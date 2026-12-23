-- Cashflow HME — skema database (MariaDB 10.4+ / MySQL 8)
-- Jalankan pada database kosong. Tidak berisi data (tanpa akun, tanpa data contoh).
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(50)  NOT NULL,
  full_name     VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('viewer','accounting','super_admin') NOT NULL,
  status        ENUM('active','disabled') NOT NULL DEFAULT 'active',
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_permissions (
  user_id    INT UNSIGNED NOT NULL,
  perm_key   VARCHAR(60)  NOT NULL COMMENT 'modul.aksi, mis. debt_usaha.create',
  effect     ENUM('allow','deny') NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, perm_key),
  CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username   VARCHAR(50) NOT NULL,
  ip         VARCHAR(45) NOT NULL,
  success    TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_la_user_time (username, created_at),
  KEY ix_la_ip_time (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(120) NOT NULL,
  bank_name       VARCHAR(80)  NULL,
  account_holder  VARCHAR(120) NULL,
  party_id        INT UNSIGNED NULL COMMENT 'Pihak (parties.id) yang mewakili rekening ini: mutasi ke/dari pihak ini otomatis tercatat di rekening ini (MirrorService)',
  account_no      VARCHAR(30)  NULL COMMENT 'nomor rekening lengkap (hanya digit); tampil sesuai hak akses',
  kind            ENUM('bank','facility') NOT NULL DEFAULT 'bank',
  balance_mode    ENUM('asset','liability') NOT NULL DEFAULT 'asset',
  credit_limit    DECIMAL(18,2) NULL,
  opening_balance DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  opening_date    DATE NOT NULL,
  acct_hint       VARCHAR(40) NULL COMMENT '4 digit terakhir rekening (otomatis dari account_no bila diisi)',
  show_on_dashboard TINYINT(1) NOT NULL DEFAULT 1,
  viewer_can_see_no TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = Viewer boleh melihat nomor lengkap',
  sort_order     SMALLINT NOT NULL DEFAULT 0,
  voucher_prefix_in  VARCHAR(10) NULL COMMENT 'awalan kode bukti otomatis untuk mutasi masuk (kosong = BM)',
  voucher_prefix_out VARCHAR(10) NULL COMMENT 'awalan kode bukti otomatis untuk mutasi keluar (kosong = BK)',
  coa_id          INT UNSIGNED NULL COMMENT 'akun jurnal (coa_accounts.id) untuk rekening ini',
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_accounts_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(120) NOT NULL,
  kind       ENUM('pendapatan','biaya','pajak','pembiayaan','transfer','lainnya') NOT NULL,
  coa_id     INT UNSIGNED NULL COMMENT 'akun lawan jurnal untuk kategori ini',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(160) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_projects_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- master rekening pihak lawan (dropdown "Bank / rekening pihak" di formulir transaksi)
CREATE TABLE IF NOT EXISTS counterparty_accounts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  label      VARCHAR(255) NOT NULL COMMENT 'mis. "BCA 1234567890 a.n. PT Contoh"',
  party_id   INT UNSIGNED NULL COMMENT 'pemilik rekening (parties.id); NULL = belum dihubungkan',
  bank_name  VARCHAR(80) NULL,
  account_no VARCHAR(40) NULL,
  account_holder VARCHAR(160) NULL COMMENT 'nama pemilik rekening (a.n. di buku tabungan), bisa berbeda dari Pihak',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cpa_label (label),
  KEY ix_cpa_party (party_id),
  KEY ix_cpa_no (account_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- hasil normalisasi kategori teks bebas Excel -> kategori + proyek
CREATE TABLE IF NOT EXISTS category_map (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  raw_text    VARCHAR(190) NOT NULL,
  category_id INT UNSIGNED NULL,
  project_id  INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_category_map_raw (raw_text),
  CONSTRAINT fk_cm_cat FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cm_proj FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_batches (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  filename   VARCHAR(255) NOT NULL,
  kind       ENUM('workbook','transactions','debts','receivables') NOT NULL DEFAULT 'workbook',
  sha256     CHAR(64) NOT NULL,
  status     ENUM('imported','voided') NOT NULL DEFAULT 'imported',
  stats_json MEDIUMTEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_ib_sha (sha256),
  CONSTRAINT fk_ib_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transactions (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id          INT UNSIGNED NOT NULL,
  tx_date             DATE NOT NULL,
  seq                 INT UNSIGNED NOT NULL DEFAULT 0,
  voucher_code        VARCHAR(30) NULL,
  counterparty        VARCHAR(255) NULL,
  counterparty_detail VARCHAR(255) NULL COMMENT 'bank / nomor rekening — hanya Super Admin',
  category_id         INT UNSIGNED NULL,
  project_id          INT UNSIGNED NULL,
  category_raw        VARCHAR(190) NULL,
  description         VARCHAR(500) NULL,
  items               TEXT NULL COMMENT 'JSON [{description,amount}] rincian uraian; debit/credit = Σ amount',
  note                TEXT NULL,
  ref_no              VARCHAR(190) NULL,
  mirror_of           BIGINT UNSIGNED NULL COMMENT 'transaksi asal; terisi = mutasi lawan otomatis (tak diubah/dibatalkan sendiri)',
  debit               DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  credit              DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  flag                VARCHAR(190) NULL COMMENT 'catatan tinjauan (duplikat dicurigai, tanggal tidak ada di Excel, dll.)',
  idem_key            CHAR(32) NULL,
  source_sheet        VARCHAR(60) NULL,
  source_row          INT UNSIGNED NULL,
  import_batch_id     INT UNSIGNED NULL,
  created_by          INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by          INT UNSIGNED NULL,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  row_version         INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'kunci optimistik: naik 1 pada tiap ubah',
  voided_at           DATETIME NULL,
  voided_by           INT UNSIGNED NULL,
  void_reason         VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tx_idem (idem_key),
  KEY ix_tx_acct_date (account_id, tx_date, seq),
  KEY ix_tx_order (voided_at, tx_date, seq),
  KEY ix_tx_agg (account_id, voided_at, tx_date, category_id, project_id, debit, credit),
  KEY ix_tx_run (account_id, voided_at, seq, debit, credit),
  KEY ix_tx_cat (category_id),
  KEY ix_tx_proj (project_id),
  KEY ix_tx_voucher (voucher_code),
  KEY ix_tx_craw (category_raw),
  KEY ix_tx_void (voided_at, debit, credit),
  KEY ix_tx_batch (import_batch_id),
  KEY ix_tx_mirror (mirror_of),
  CONSTRAINT fk_tx_acct  FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tx_cat   FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tx_proj  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tx_batch FOREIGN KEY (import_batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tx_cby   FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_tx_uby   FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_tx_vby   FOREIGN KEY (voided_by)  REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rincian uraian per transaksi: uraian + kategori + proyek + jumlah (debit/credit transaksi = jumlah semua baris)
CREATE TABLE IF NOT EXISTS transaction_items (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id BIGINT UNSIGNED NOT NULL,
  line_no        SMALLINT UNSIGNED NOT NULL,
  description    VARCHAR(500) NOT NULL,
  category_id    INT UNSIGNED NULL,
  project_id     INT UNSIGNED NULL,
  source_ref     VARCHAR(30) NULL COMMENT 'sumber No. Invoice/PO baris ini: debt:ID | invoice:ID | forecast:ID',
  ref_no         VARCHAR(190) NULL COMMENT 'nomor dokumen sumber (tampilan)',
  note           VARCHAR(500) NULL COMMENT 'catatan baris',
  pph_pct        DECIMAL(6,3) NULL COMMENT 'persentase potongan PPh bila baris ini baris potongan PPh otomatis; NULL = baris biasa',
  amount         DECIMAL(18,2) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_txi_line (transaction_id, line_no),
  KEY ix_txi_cat (category_id),
  KEY ix_txi_proj (project_id),
  CONSTRAINT fk_txi_tx   FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_txi_cat  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_txi_proj FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- register invoice proyek (rekap piutang)
CREATE TABLE IF NOT EXISTS invoices (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind         ENUM('proyek','lampu','lain') NOT NULL DEFAULT 'proyek',
  issue_status ENUM('terbit','belum_terbit','selesai') NOT NULL DEFAULT 'terbit' COMMENT 'belum_terbit = Invoice Belum Terbit (punya sisa; bukan piutang, tanpa jatuh tempo/item Proyeksi); selesai = sudah diterbitkan penuh (histori)',
  work_status  ENUM('not_started','in_progress','finish') NOT NULL DEFAULT 'not_started' COMMENT 'status pengerjaan Invoice Belum Terbit (manual)',
  proj_off     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Invoice Belum Terbit ini tidak ikut dihitung di Proyeksi (dicentang pengguna)',
  customer     VARCHAR(160) NOT NULL,
  project_name VARCHAR(200) NULL,
  project_id   INT UNSIGNED NULL COMMENT 'relasi ID ke projects (wajib untuk Invoice Belum Terbit)',
  description  VARCHAR(255) NULL,
  items        TEXT NULL COMMENT 'JSON [{name,qty,price,subtotal}] rincian barang Piutang Lampu; amount = Σ subtotal',
  invoice_date DATE NULL,
  due_date     DATE NULL,
  due_days     SMALLINT UNSIGNED NULL COMMENT 'jatuh tempo dalam hari sejak tanggal nota (Piutang Lampu)',
  due_note     VARCHAR(30) NULL COMMENT 'mis. CASH / Trial bila jatuh tempo bukan tanggal',
  salesperson  VARCHAR(40) NULL,
  invoice_no   VARCHAR(80) NULL,
  proforma_no  VARCHAR(80)  NULL COMMENT 'No. Proforma Invoice',
  proforma_date DATE NULL COMMENT 'Tanggal Proforma Invoice',
  tax_no       VARCHAR(100) NULL COMMENT 'Faktur Pajak (nama / nomor)',
  tax_date     DATE NULL COMMENT 'Tanggal Faktur Pajak',
  amount       DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  paid         DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  paid_date    DATE NULL,
  paid_known   TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = pembayaran di Excel tidak terbaca (#REF!): Perlu konfirmasi',
  pay_ref      VARCHAR(40) NULL COMMENT 'kode bukti pembayaran di Excel (mis. BM 11/02)',
  pay_tx_id    BIGINT UNSIGNED NULL,
  forecast_item_id INT UNSIGNED NULL,
  note         VARCHAR(255) NULL,
  source_row   INT UNSIGNED NULL,
  import_batch_id INT UNSIGNED NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  issued_at    DATETIME NULL,
  issued_by    INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY ix_inv_date (invoice_date),
  KEY ix_inv_issue (kind, issue_status),
  KEY ix_inv_project (project_id),
  KEY ix_inv_customer (customer),
  UNIQUE KEY uq_inv_forecast (forecast_item_id),
  KEY ix_inv_kind (kind, invoice_date),
  KEY ix_inv_paytx (pay_tx_id),
  CONSTRAINT fk_inv_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_fc FOREIGN KEY (forecast_item_id) REFERENCES forecast_items(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_tx FOREIGN KEY (pay_tx_id) REFERENCES transactions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rencana / estimasi (BUKAN transaksi aktual; tidak memengaruhi saldo)
CREATE TABLE IF NOT EXISTS forecast_items (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  period_month  CHAR(7) NOT NULL COMMENT 'YYYY-MM',
  expected_date DATE NULL,
  direction     ENUM('in','out') NOT NULL,
  description   VARCHAR(500) NOT NULL,
  account_hint  VARCHAR(80) NULL,
  amount        DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  source_sheet  VARCHAR(60) NULL,
  source_row    INT UNSIGNED NULL,
  import_batch_id INT UNSIGNED NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  calc_off      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = baris tidak ikut dihitung di Proyeksi (dicentang pengguna)',
  paid_at       DATETIME NULL COMMENT 'terisi = sudah dibayar (tidak lagi jadi pengingat)',
  paid_by       INT UNSIGNED NULL,
  closed_at     DATETIME NULL COMMENT 'sisa estimasi diakhiri (Selesai - Sisa Diakhiri)',
  closed_by     INT UNSIGNED NULL,
  closed_remaining DECIMAL(18,2) NULL COMMENT 'sisa pada saat diakhiri (histori; bukan transaksi)',
  close_note    VARCHAR(255) NULL,
  kept_at       DATETIME NULL COMMENT 'dipilih Biarkan: sisa tetap estimasi aktif',
  kept_by       INT UNSIGNED NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_fc_month (period_month),
  KEY ix_fc_due (direction, is_active, paid_at, expected_date),
  CONSTRAINT fk_fc_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_fc_closed_by FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_fc_kept_by FOREIGN KEY (kept_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- master pihak penerima/pembayar (dropdown "Pihak" di formulir Transaksi)
CREATE TABLE IF NOT EXISTS parties (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(255) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_parties_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- master supplier (dropdown "Nama supplier / vendor" di formulir Hutang)
CREATE TABLE IF NOT EXISTS suppliers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(160) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppliers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- master barang (Master Data → Barang): nama unik, satuan & harga satuan acuan opsional
CREATE TABLE IF NOT EXISTS products (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(160) NOT NULL,
  unit       VARCHAR(30) NULL,
  price      DECIMAL(18,2) NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hutang kepada supplier/vendor (BUKAN transaksi kas; sisa & status dihitung dari pembayaran)
CREATE TABLE IF NOT EXISTS debts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  category         ENUM('usaha','direksi','lain') NOT NULL DEFAULT 'usaha' COMMENT 'jenis hutang: usaha | direksi | lain-lain',
  seq_no           INT UNSIGNED NULL COMMENT 'No. urut di Excel (informasi)',
  ref_no           VARCHAR(80) NULL COMMENT 'nomor transaksi / dokumen bila tersedia',
  supplier         VARCHAR(160) NOT NULL,
  supplier_id      INT UNSIGNED NULL,
  description      VARCHAR(500) NULL,
  debt_date        DATE NULL COMMENT 'tanggal transaksi / hutang timbul (hanya bila tersedia)',
  due_date         DATE NULL COMMENT 'tanggal jatuh tempo',
  source_account   VARCHAR(80) NULL COMMENT 'rekening sumber pembayaran (salinan teks tampilan / data Excel lama)',
  source_account_id INT UNSIGNED NULL COMMENT 'rekening yang RENCANA dipakai membayar (informasi; rekening aktual dicatat di Transaksi)',
  amount           DECIMAL(18,2) NOT NULL,
  note             VARCHAR(255) NULL,
  forecast_item_id INT UNSIGNED NULL COMMENT 'item Proyeksi yang sama (agar pengingat & proyeksi tidak ganda)',
  source_sheet     VARCHAR(60) NULL,
  source_row       INT UNSIGNED NULL,
  import_batch_id  INT UNSIGNED NULL,
  created_by       INT UNSIGNED NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by       INT UNSIGNED NULL,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  voided_at        DATETIME NULL,
  voided_by        INT UNSIGNED NULL,
  void_reason      VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_debt_forecast (forecast_item_id),
  KEY ix_debt_due (voided_at, due_date),
  KEY ix_debt_category (category),
  KEY ix_debt_supplier (supplier),
  KEY ix_debt_supplier_id (supplier_id),
  KEY ix_debt_source_acct (source_account_id),
  KEY ix_debt_batch (import_batch_id),
  CONSTRAINT fk_debt_fc    FOREIGN KEY (forecast_item_id) REFERENCES forecast_items(id) ON DELETE SET NULL,
  CONSTRAINT fk_debt_batch FOREIGN KEY (import_batch_id)  REFERENCES import_batches(id) ON DELETE RESTRICT,
  CONSTRAINT fk_debt_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL,
  CONSTRAINT fk_debt_srcacct FOREIGN KEY (source_account_id) REFERENCES accounts(id) ON DELETE SET NULL,
  CONSTRAINT fk_debt_cby   FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS debt_payments (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  debt_id         INT UNSIGNED NOT NULL,
  pay_date        DATE NULL,
  amount          DECIMAL(18,2) NOT NULL,
  note            VARCHAR(255) NULL,
  transaction_id  BIGINT UNSIGNED NULL,
  import_batch_id INT UNSIGNED NULL,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dp_tx_src (transaction_id, debt_id),
  KEY ix_dp_debt (debt_id),
  CONSTRAINT fk_dp_debt  FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE RESTRICT,
  CONSTRAINT fk_dp_tx    FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE SET NULL,
  CONSTRAINT fk_dp_batch FOREIGN KEY (import_batch_id) REFERENCES import_batches(id) ON DELETE RESTRICT,
  CONSTRAINT fk_dp_cby   FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- penerimaan Piutang & realisasi Proyeksi lewat Transaksi (Revisi 3)
-- penerbitan bertahap Invoice Belum Terbit -> invoice normal (sisa sumber = invoices.amount - SUM(amount) yang belum dibatalkan)
CREATE TABLE IF NOT EXISTS invoice_issuances (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_key    CHAR(32) NOT NULL COMMENT 'kunci satu aksi Terbitkan (idempoten: klik ganda tidak memotong saldo dua kali)',
  source_id    INT UNSIGNED NOT NULL COMMENT 'invoices.id = Invoice Belum Terbit (sumber)',
  invoice_id   INT UNSIGNED NULL COMMENT 'invoices.id = invoice normal hasil penerbitan; NULL bila penerbitan dibatalkan',
  invoice_no   VARCHAR(80) NULL COMMENT 'salinan No. invoice saat diterbitkan (histori)',
  amount       DECIMAL(18,2) NOT NULL,
  issued_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  issued_by    INT UNSIGNED NULL,
  cancelled_at DATETIME NULL,
  cancelled_by INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_iss_batch_source (batch_key, source_id),
  KEY ix_iss_source (source_id),
  KEY ix_iss_invoice (invoice_id),
  CONSTRAINT fk_iss_source  FOREIGN KEY (source_id)  REFERENCES invoices(id) ON DELETE RESTRICT,
  CONSTRAINT fk_iss_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
  CONSTRAINT fk_iss_by      FOREIGN KEY (issued_by)  REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_payments (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_id     INT UNSIGNED NOT NULL,
  transaction_id BIGINT UNSIGNED NOT NULL,
  pay_date       DATE NULL,
  amount         DECIMAL(18,2) NOT NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ip_tx_src (transaction_id, invoice_id),
  KEY ix_ip_invoice (invoice_id),
  CONSTRAINT fk_ip_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT,
  CONSTRAINT fk_ip_tx      FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_ip_cby     FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Realisasi item Proyeksi lewat Transaksi (bertahap). Nilai rencana (forecast_items.amount) tetap; sisa = rencana − Σ realisasi.
CREATE TABLE IF NOT EXISTS forecast_realizations (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  forecast_id    INT UNSIGNED NOT NULL,
  transaction_id BIGINT UNSIGNED NOT NULL,
  amount         DECIMAL(18,2) NOT NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fr_tx_src (transaction_id, forecast_id),
  KEY ix_fr_forecast (forecast_id),
  CONSTRAINT fk_fr_fc  FOREIGN KEY (forecast_id) REFERENCES forecast_items(id) ON DELETE RESTRICT,
  CONSTRAINT fk_fr_tx  FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_fr_cby FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_templates (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind         ENUM('transactions','debts') NOT NULL,
  name         VARCHAR(80) NOT NULL,
  mapping_json MEDIUMTEXT NOT NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_it_kind_name (kind, name),
  CONSTRAINT fk_it_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS note_categories (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_note_cat (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title         VARCHAR(200) NOT NULL,
  body          TEXT NOT NULL,
  category_id   INT UNSIGNED NULL,
  is_important  TINYINT(1) NOT NULL DEFAULT 0,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_notes_created (created_at),
  KEY ix_notes_imp (is_important),
  CONSTRAINT fk_notes_cat  FOREIGN KEY (category_id) REFERENCES note_categories(id) ON DELETE SET NULL,
  CONSTRAINT fk_notes_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NULL,
  username    VARCHAR(50) NULL,
  action      VARCHAR(40) NOT NULL,
  entity      VARCHAR(40) NULL,
  entity_id   VARCHAR(40) NULL,
  summary     VARCHAR(500) NULL,
  before_json MEDIUMTEXT NULL,
  after_json  MEDIUMTEXT NULL,
  ip          VARCHAR(45) NULL,
  user_agent  VARCHAR(255) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_al_time (created_at),
  KEY ix_al_action (action),
  KEY ix_al_entity (entity, entity_id),
  KEY ix_al_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- penghitung versi untuk sinkronisasi realtime (dinaikkan di dalam transaksi perubahan)
CREATE TABLE IF NOT EXISTS data_versions (
  scope      VARCHAR(30) NOT NULL,
  version    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
  k          VARCHAR(60) NOT NULL,
  v          VARCHAR(500) NOT NULL DEFAULT '',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar Akun (COA) untuk Jurnal; pemetaan rekening → akun (accounts.coa_id) & kategori → akun lawan (categories.coa_id)
CREATE TABLE IF NOT EXISTS coa_accounts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code       VARCHAR(20)  NOT NULL,
  name       VARCHAR(160) NOT NULL,
  type       ENUM('asset','liability','equity','revenue','expense') NOT NULL,
  subgroup   VARCHAR(60) NULL COMMENT 'jenis akun (Kas & Bank, Piutang, ...)',
  normal_balance ENUM('D','K') NOT NULL DEFAULT 'D' COMMENT 'saldo normal; akun kontra berbeda dari kelompoknya',
  is_system  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = akun bawaan sistem (kode tidak dapat diubah / tidak dapat dihapus)',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_coa_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kas Kecil: buku kas terpisah dari rekening bank (saldo = saldo awal di app_settings + masuk − keluar)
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
  incomplete        TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = data belum komplit (centang pada formulir)',
  created_by        INT UNSIGNED NULL,
  updated_by        INT UNSIGNED NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  voided_at         DATETIME NULL,
  voided_by         INT UNSIGNED NULL,
  void_reason       VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_pce_incomplete (incomplete),
  KEY ix_pce_date (entry_date, id),
  KEY ix_pce_tx (transaction_id),
  KEY ix_pce_code (voucher_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kas Kecil: rincian uraian per catatan (uraian + kategori + proyek + jumlah; jumlah catatan = Σ baris)
CREATE TABLE IF NOT EXISTS petty_cash_items (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_id    BIGINT UNSIGNED NOT NULL,
  line_no     SMALLINT UNSIGNED NOT NULL,
  description VARCHAR(500) NOT NULL,
  category_id INT UNSIGNED NULL,
  project_id  INT UNSIGNED NULL,
  amount      DECIMAL(18,2) NOT NULL COMMENT 'boleh negatif (potongan); jumlah catatan = Σ baris',
  PRIMARY KEY (id),
  UNIQUE KEY uq_pci_line (entry_id, line_no),
  KEY ix_pci_cat (category_id),
  KEY ix_pci_proj (project_id),
  CONSTRAINT fk_pci_entry FOREIGN KEY (entry_id)    REFERENCES petty_cash_entries(id) ON DELETE CASCADE,
  CONSTRAINT fk_pci_cat   FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_pci_proj  FOREIGN KEY (project_id)  REFERENCES projects(id)   ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jurnal manual (jurnal otomatis dibentuk dari Transaksi & Kas Kecil saat dibaca, tidak disimpan)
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

SET FOREIGN_KEY_CHECKS = 1;

INSERT IGNORE INTO coa_accounts (code, name, type, subgroup, normal_balance, is_system) VALUES
  ('112000','Kas Kecil','asset','Kas & Bank','D',1),
  ('119900','Transit Antar Rekening','asset','Kas & Bank','D',1),
  ('114100','Piutang Usaha - Proyek','asset','Piutang','D',0),
  ('114200','Piutang Usaha - Lampu','asset','Piutang','D',0),
  ('114300','Piutang Karyawan','asset','Piutang','D',0),
  ('114310','Piutang Pemilik','asset','Piutang','D',0),
  ('114400','Bon Sementara','asset','Piutang','D',0),
  ('114500','Piutang Pihak Ketiga','asset','Piutang','D',0),
  ('114700','Piutang Lain-lain','asset','Piutang','D',0),
  ('115100','Persediaan Lampu','asset','Persediaan','D',0),
  ('117200','Uang Muka Pembelian','asset','Uang Muka','D',0),
  ('118100','PPN Masukan','asset','Pajak Dibayar di Muka','D',0),
  ('118200','PPh Dibayar di Muka','asset','Pajak Dibayar di Muka','D',0),
  ('119200','Sewa Dibayar di Muka','asset','Uang Muka','D',0),
  ('143000','Inventaris Kantor','asset','Aset Tetap','D',0),
  ('144000','Akumulasi Penyusutan Inventaris','asset','Aset Tetap (kontra)','K',0),
  ('147000','Kendaraan','asset','Aset Tetap','D',0),
  ('148000','Akumulasi Penyusutan Kendaraan','asset','Aset Tetap (kontra)','K',0),
  ('211000','Hutang Usaha','liability','Hutang Usaha','K',0),
  ('212200','Hutang Bank - Kredit Lain','liability','Hutang Bank','K',0),
  ('214000','Hutang Pembiayaan Kendaraan','liability','Hutang Bank','K',0),
  ('218100','PPN Keluaran','liability','Hutang Pajak','K',0),
  ('218200','Hutang PPh','liability','Hutang Pajak','K',0),
  ('219100','Hutang Lain-lain','liability','Hutang Lain','K',0),
  ('219200','Hutang Direksi / Pemilik','liability','Hutang Lain','K',0),
  ('219999','Pendapatan Diterima di Muka','liability','Hutang Lain','K',0),
  ('310000','Modal','equity','Modal','K',0),
  ('330000','Laba Ditahan','equity','Laba','K',0),
  ('390000','Saldo Awal','equity','Saldo Awal','K',1),
  ('410000','Pendapatan Proyek','revenue','Pendapatan Usaha','K',0),
  ('420000','Penjualan Lampu','revenue','Pendapatan Usaha','K',0),
  ('460000','Diskon Penjualan','revenue','Pendapatan Usaha (kontra)','D',0),
  ('512100','Biaya Komisi','expense','Beban Proyek & Penjualan','D',0),
  ('512300','Biaya Fee Proyek','expense','Beban Proyek & Penjualan','D',0),
  ('516000','Biaya Sewa Kantor','expense','Beban Kantor & Umum','D',0),
  ('520000','Biaya Proyek','expense','Beban Proyek & Penjualan','D',0),
  ('523000','Gaji & Upah Proyek','expense','Beban Proyek & Penjualan','D',0),
  ('531000','Biaya Gaji Karyawan','expense','Beban Karyawan','D',0),
  ('531600','Iuran BPJS Karyawan','expense','Beban Karyawan','D',0),
  ('531700','Biaya Pelatihan','expense','Beban Karyawan','D',0),
  ('532100','Perjalanan Dinas Dalam Kota & BBM','expense','Beban Perjalanan','D',0),
  ('532200','Perjalanan Dinas Luar Kota','expense','Beban Perjalanan','D',0),
  ('533300','Telepon, Internet & Langganan','expense','Beban Kantor & Umum','D',0),
  ('534000','Biaya Pemanfaatan Kendaraan','expense','Beban Kendaraan','D',0),
  ('534100','Biaya Sewa Kendaraan','expense','Beban Kendaraan','D',0),
  ('538000','Ekspedisi & Kirim','expense','Beban Kantor & Umum','D',0),
  ('539000','Biaya Umum Lain (Asosiasi, Iuran, Perijinan)','expense','Beban Kantor & Umum','D',0),
  ('539100','Biaya Konsultan','expense','Beban Kantor & Umum','D',0),
  ('551000','Pemeliharaan Gedung','expense','Beban Pemeliharaan','D',0),
  ('552000','Pemeliharaan Inventaris Kantor','expense','Beban Pemeliharaan','D',0),
  ('554000','Pemeliharaan Kendaraan','expense','Beban Kendaraan','D',0),
  ('555000','Asuransi Kendaraan','expense','Beban Kendaraan','D',0),
  ('571000','Biaya Pajak','expense','Beban Pajak','D',0),
  ('580000','Biaya Lain-lain','expense','Beban Lain','D',0),
  ('611000','Pendapatan Bunga Bank','revenue','Pendapatan Lain','K',0),
  ('616000','Pendapatan Lain-lain','revenue','Pendapatan Lain','K',0),
  ('621000','Biaya Administrasi Bank','expense','Beban Keuangan','D',0),
  ('623000','Biaya Transfer','expense','Beban Keuangan','D',0),
  ('624000','Pajak Bunga Bank','expense','Beban Keuangan','D',0),
  ('625000','Biaya Bunga Pinjaman','expense','Beban Keuangan','D',0);

-- nilai awal non-sensitif (bukan data dummy)
INSERT IGNORE INTO data_versions (scope, version) VALUES
  ('transactions',1),('notes',1),('master',1),('invoices',1),('forecast',1),('debts',1);
INSERT IGNORE INTO app_settings (k, v) VALUES
  ('company_name','PT Hexa Multi Energi'),
  ('viewer_can_export','1'),
  ('reminder_days','11');
