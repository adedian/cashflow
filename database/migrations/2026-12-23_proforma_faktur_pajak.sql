-- Piutang Proyek: No. Proforma Invoice (nomor & tanggal) dan Faktur Pajak (nama/nomor & tanggal), 23 Des 2026.
-- Diisi lewat tombol "Ubah" di daftar Piutang. Tidak memengaruhi nominal, saldo, maupun Proyeksi.
-- Migrasi ADITIF: hanya menambah empat kolom (NULL); data lama tidak berubah. Aman dijalankan berulang.
--   mysql -u root cashflow_hme < database/migrations/2026-12-23_proforma_faktur_pajak.sql
-- Buat backup dulu: php database/tools/backup.php
SET NAMES utf8mb4;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS proforma_no   VARCHAR(80)  NULL COMMENT 'No. Proforma Invoice' AFTER invoice_no,
  ADD COLUMN IF NOT EXISTS proforma_date DATE         NULL COMMENT 'Tanggal Proforma Invoice' AFTER proforma_no,
  ADD COLUMN IF NOT EXISTS tax_no        VARCHAR(100) NULL COMMENT 'Faktur Pajak (nama / nomor)' AFTER proforma_date,
  ADD COLUMN IF NOT EXISTS tax_date      DATE         NULL COMMENT 'Tanggal Faktur Pajak' AFTER tax_no;
