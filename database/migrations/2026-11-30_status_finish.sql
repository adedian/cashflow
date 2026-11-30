-- Status "Finish" untuk Invoice Belum Terbit (30 Nov 2026): menambah nilai ENUM work_status.
-- ADITIF & aman dijalankan berulang (nilai lama 'not_started'/'in_progress' tidak berubah).
--   mysql -u root cashflow_hme < database/migrations/2026-11-30_status_finish.sql
SET NAMES utf8mb4;

ALTER TABLE invoices
  MODIFY COLUMN work_status ENUM('not_started','in_progress','finish') NOT NULL DEFAULT 'not_started'
  COMMENT 'status pengerjaan Invoice Belum Terbit (manual): not_started | in_progress | finish';
