-- Revisi 30 (6 Des 2026): Kas Kecil — uraian banyak baris, kategori + proyek per baris.
-- Migrasi ADITIF: hanya membuat tabel baru petty_cash_items; tidak mengubah/menghapus data. Aman dijalankan berulang.
-- Catatan lama (tanpa baris) tetap tampil: satu baris diturunkan dari uraian + kategori + proyek + jumlah pada petty_cash_entries.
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

-- GRANT untuk akun DB aplikasi yang dibatasi per tabel (ganti nama akun/host sesuai .env), lalu FLUSH PRIVILEGES:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON <db>.petty_cash_items TO '<akun>'@'127.0.0.1';
