-- Buku Besar Tahap A: daftar akun 6 digit (jenis akun + saldo normal), pemetaan yang benar, antrean "Belum Dipetakan".
-- Aman diulang. Jalankan SEBELUM kode baru dipasang (bisa lewat phpMyAdmin > Import). Cadangkan database lebih dulu.
-- Tidak mengubah transaksi, saldo, atau jurnal manual. Yang berubah hanya daftar akun dan pemetaan akun.

ALTER TABLE coa_accounts
  ADD COLUMN IF NOT EXISTS subgroup VARCHAR(60) NULL COMMENT 'jenis akun (Kas & Bank, Piutang, ...)' AFTER type,
  ADD COLUMN IF NOT EXISTS normal_balance ENUM('D','K') NOT NULL DEFAULT 'D' COMMENT 'saldo normal; akun kontra berbeda dari kelompoknya' AFTER subgroup;

UPDATE coa_accounts SET normal_balance = 'K' WHERE subgroup IS NULL AND type IN ('liability','equity','revenue');

-- 1) Pemetaan bawaan lama dipilih menurut JENIS kategori sehingga pos neraca (uang muka, kasbon, bayar hutang, belum dikategorikan)
--    masuk beban. Pemetaan ke akun gabungan lama dikosongkan agar dipetakan ulang.
UPDATE categories k JOIN coa_accounts c ON c.id = k.coa_id SET k.coa_id = NULL
 WHERE c.code IN ('4-1000','6-1000','6-2000','6-9000','2-2000');

-- 2) Buang akun lama yang tidak dipakai (beban gabungan, akun sementara, akun rekening yatim)
DELETE FROM coa_accounts
 WHERE (code IN ('6-1000','6-2000','6-9000','9-9999') OR code LIKE '1-2___' OR code LIKE '2-3___')
   AND id NOT IN (SELECT coa_id FROM journal_lines)
   AND id NOT IN (SELECT coa_id FROM accounts WHERE coa_id IS NOT NULL)
   AND id NOT IN (SELECT coa_id FROM categories WHERE coa_id IS NOT NULL);

-- 3) Ganti kode lama menjadi 6 digit (id akun tetap, jadi pemetaan & jurnal manual tidak putus)
UPDATE IGNORE coa_accounts SET code = '112000' WHERE code = '1-1100';
UPDATE IGNORE coa_accounts SET code = '114100' WHERE code = '1-1200';
UPDATE IGNORE coa_accounts SET code = '119900' WHERE code = '1-9000';
UPDATE IGNORE coa_accounts SET code = '211000' WHERE code = '2-1100';
UPDATE IGNORE coa_accounts SET code = '212200' WHERE code = '2-2000';
UPDATE IGNORE coa_accounts SET code = '310000' WHERE code = '3-1000';
UPDATE IGNORE coa_accounts SET code = '390000' WHERE code = '3-9000';
UPDATE IGNORE coa_accounts SET code = '410000' WHERE code = '4-1000';
UPDATE IGNORE coa_accounts SET code = '580000' WHERE code = '6-1000';
UPDATE IGNORE coa_accounts SET code = '571000' WHERE code = '6-2000';
UPDATE IGNORE coa_accounts SET code = '590000' WHERE code = '6-9000';
UPDATE IGNORE coa_accounts SET code = '999999' WHERE code = '9-9999';
SET @a := 0;
UPDATE IGNORE coa_accounts SET code = CONCAT('111', LPAD((@a := @a + 1) * 100, 3, '0')) WHERE code LIKE '1-2___' ORDER BY code;
SET @l := 0;
UPDATE IGNORE coa_accounts SET code = CONCAT('212', LPAD(IF((@l := @l + 1) = 1, 1, @l + 1) * 100, 3, '0')) WHERE code LIKE '2-3___' ORDER BY code;

-- 4) Daftar akun dasar. Akun rekening bank TIDAK diisi di sini: dibuat dari data rekening lewat "Terapkan pemetaan bawaan".
INSERT INTO coa_accounts (code, name, type, subgroup, normal_balance, is_system) VALUES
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
  ('625000','Biaya Bunga Pinjaman','expense','Beban Keuangan','D',0)
ON DUPLICATE KEY UPDATE
  name           = IF(subgroup IS NULL, VALUES(name), name),
  type           = IF(subgroup IS NULL, VALUES(type), type),
  normal_balance = IF(subgroup IS NULL, VALUES(normal_balance), normal_balance),
  is_system      = GREATEST(is_system, VALUES(is_system)),
  subgroup       = IFNULL(subgroup, VALUES(subgroup));

-- akun rekening bank hasil kode lama: lengkapi jenis & saldo normalnya
UPDATE coa_accounts c JOIN accounts a ON a.coa_id = c.id
   SET c.subgroup = IF(a.balance_mode = 'asset', 'Kas & Bank', 'Hutang Bank'), c.normal_balance = IF(a.balance_mode = 'asset', 'D', 'K')
 WHERE c.subgroup IS NULL;
