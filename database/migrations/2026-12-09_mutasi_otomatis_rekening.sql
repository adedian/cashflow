-- Transaksi: bila Pihak (penerima/pembayar) adalah rekening internal (Master Data → Rekening → "Pihak terkait"), mutasi lawannya
-- otomatis tercatat di rekening itu (keluar <-> masuk), tanpa input manual (meniru sistem Cashflow MRB).
--   * accounts.party_id        : Pihak (master Customer) yang mewakili rekening internal ini. NULL = tidak ada mutasi otomatis.
--   * transactions.mirror_of   : id transaksi asal; terisi = mutasi lawan otomatis (tidak diubah / dibatalkan sendiri).
-- ADITIF & aman dijalankan ulang. Tidak menyentuh data lama (tidak ada rekening yang otomatis dihubungkan ke Pihak).
--   mysql -u root <nama_database> < database/migrations/2026-12-09_mutasi_otomatis_rekening.sql
-- URUTAN DEPLOY: jalankan SQL ini LEBIH DULU, baru unggah kodenya. InfinityFree: jalankan di phpMyAdmin.
SET NAMES utf8mb4;

ALTER TABLE accounts     ADD COLUMN IF NOT EXISTS party_id  INT UNSIGNED NULL COMMENT 'Pihak (parties.id) yang mewakili rekening ini: mutasi ke/dari pihak ini otomatis tercatat di rekening ini' AFTER account_holder;
ALTER TABLE transactions ADD COLUMN IF NOT EXISTS mirror_of BIGINT UNSIGNED NULL COMMENT 'transaksi asal; terisi = mutasi lawan otomatis (tak diubah/dibatalkan sendiri)';
ALTER TABLE transactions ADD KEY IF NOT EXISTS ix_tx_mirror (mirror_of);
