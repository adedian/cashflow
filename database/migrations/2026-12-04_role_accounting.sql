-- Peran baru "Accounting" + penyesuaian hak akses per pengguna (meniru modul Hak Akses di sistem stok).
-- Bawaan peran ada di config/permissions.php; tabel ini hanya menyimpan PENYESUAIAN per pengguna (allow = diberi, deny = dicabut).
ALTER TABLE users
  MODIFY COLUMN role ENUM('viewer','accounting','super_admin') NOT NULL;

CREATE TABLE IF NOT EXISTS user_permissions (
  user_id    INT UNSIGNED NOT NULL,
  perm_key   VARCHAR(60)  NOT NULL COMMENT 'modul.aksi, mis. debt_usaha.create',
  effect     ENUM('allow','deny') NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, perm_key),
  CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Akun Nissa (bila sudah ada) menjadi Accounting; Super Admin tidak disentuh.
UPDATE users SET role = 'accounting' WHERE username = 'nissa' AND role <> 'super_admin';
