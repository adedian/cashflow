-- Transaksi: "Tambah Potongan PPh" = satu baris uraian otomatis bernilai NEGATIF: Potongan PPh = persentase x (Σ nominal uraian / 0,11).
-- transaction_items.pph_pct menyimpan persentase pada baris potongan itu (NULL = baris biasa) agar formulir ubah dapat menampilkannya kembali.
-- Nominal uraian lain tidak berubah; nominal baris potongan SELALU dihitung ulang server (TransactionService::parseLines) saat menyimpan.
-- ADITIF & aman dijalankan ulang. Tidak menyentuh data lama.
--   mysql -u root <nama_database> < database/migrations/2026-12-09_potongan_pph_uraian.sql
-- URUTAN DEPLOY: jalankan SQL ini LEBIH DULU, baru unggah kodenya. InfinityFree: jalankan di phpMyAdmin.
SET NAMES utf8mb4;
ALTER TABLE transaction_items ADD COLUMN IF NOT EXISTS pph_pct DECIMAL(6,3) NULL COMMENT 'persentase potongan PPh bila baris ini baris potongan PPh otomatis; NULL = baris biasa' AFTER note;
