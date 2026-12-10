-- Kas Kecil: kotak centang "Data belum komplit" pada formulir + filter Status data di daftar (10 Des 2026).
-- Migrasi ADITIF: hanya menambah satu kolom (default 0 = komplit) dan satu indeks pada petty_cash_entries; data lama tidak berubah.
-- Aman dijalankan berulang.
--   mysql -u root cashflow_hme < database/migrations/2026-12-10_kaskecil_belum_komplit.sql
-- Buat backup dulu: php database/tools/backup.php
SET NAMES utf8mb4;

-- incomplete : 1 = data catatan kas kecil belum lengkap (dicentang pengguna), 0 = komplit (default; tidak perlu dicentang).
ALTER TABLE petty_cash_entries
  ADD COLUMN IF NOT EXISTS incomplete TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = data belum komplit (centang pada formulir)' AFTER note;
ALTER TABLE petty_cash_entries
  ADD KEY IF NOT EXISTS ix_pce_incomplete (incomplete);
