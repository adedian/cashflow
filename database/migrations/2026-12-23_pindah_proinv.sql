-- Nomor Proforma Invoice (ProINV) yang sudah terlanjur diisi di kolom "No. invoice" Piutang Proyek dipindah ke kolom "Proforma invoice" (23 Des 2026).
--   proforma_no = nomor lama, proforma_date = tanggal baris itu, invoice_no dikosongkan. Kolom Tanggal, nominal, pembayaran, dan tautan tidak berubah.
-- Hanya Piutang Proyek yang sudah terbit dan kolom proforma-nya masih kosong. Aman dijalankan berulang.
-- Jalankan SETELAH 2026-12-23_proforma_faktur_pajak.sql. Buat backup dulu: php database/tools/backup.php
SET NAMES utf8mb4;

UPDATE invoices
SET proforma_no = invoice_no, proforma_date = invoice_date, invoice_no = NULL
WHERE kind = 'proyek' AND issue_status = 'terbit' AND proforma_no IS NULL
  AND invoice_no REGEXP 'pro[ ._-]?inv|proforma';
