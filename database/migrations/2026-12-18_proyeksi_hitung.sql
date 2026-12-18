-- Proyeksi: centang "tidak ikut dihitung" per baris (18 Des 2026).
--   forecast_items.calc_off = 1 -> baris Proyeksi tetap tampil tetapi nominalnya tidak masuk saldo/total proyeksi (seperti dimatikan)
--   invoices.proj_off       = 1 -> sama, untuk baris "Piutang Belum Terbit Invoice" di halaman Proyeksi
-- Migrasi ADITIF: hanya menambah dua kolom (default 0); data lama tidak berubah. Aman dijalankan berulang.
--   mysql -u root cashflow_hme < database/migrations/2026-12-18_proyeksi_hitung.sql
-- Buat backup dulu: php database/tools/backup.php
SET NAMES utf8mb4;

ALTER TABLE forecast_items
  ADD COLUMN IF NOT EXISTS calc_off TINYINT(1) NOT NULL DEFAULT 0
  COMMENT '1 = baris tidak ikut dihitung di Proyeksi (dicentang pengguna)' AFTER is_active;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS proj_off TINYINT(1) NOT NULL DEFAULT 0
  COMMENT '1 = Invoice Belum Terbit ini tidak ikut dihitung di Proyeksi (dicentang pengguna)' AFTER work_status;
