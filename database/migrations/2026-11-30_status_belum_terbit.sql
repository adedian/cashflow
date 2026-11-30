-- Status pengerjaan Invoice Belum Terbit (30 Nov 2026) — "Not started" / "In progress", diubah manual di bagian
-- "Piutang Belum Terbit Invoice" pada menu Proyeksi.
-- Migrasi ADITIF: hanya menambah satu kolom (default 'not_started'); data lama tidak berubah.
-- Aman dijalankan berulang.
--   mysql -u root cashflow_hme < database/migrations/2026-11-30_status_belum_terbit.sql
-- Buat backup dulu: php database/tools/backup.php
SET NAMES utf8mb4;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS work_status ENUM('not_started','in_progress') NOT NULL DEFAULT 'not_started'
  COMMENT 'status pengerjaan Invoice Belum Terbit (manual): not_started | in_progress' AFTER issue_status;
