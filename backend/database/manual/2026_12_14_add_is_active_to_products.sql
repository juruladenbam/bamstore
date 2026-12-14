-- ============================================================
-- Manual migration (UP)
-- Migration : 2026_12_14_000000_add_is_active_to_products_table
-- Tujuan    : Menambah kolom `is_active` pada tabel `products`
-- DBMS      : MySQL / MariaDB (cPanel phpMyAdmin)
-- Catatan   : Tidak memakai information_schema (dibatasi user cPanel)
-- ============================================================

-- ------------------------------------------------------------
-- 1) Cek apakah kolom `is_active` sudah ada.
--    - Tidak ada baris output -> lanjut ke langkah 2.
--    - Ada baris output     -> JANGAN jalankan langkah 2.
-- ------------------------------------------------------------
SHOW COLUMNS FROM `products` LIKE 'is_active';

-- ------------------------------------------------------------
-- 2) Tambah kolom `is_active`.
--    Default 1 (aktif) agar semua produk lama tetap bisa dijual.
--    Jika muncul error #1060 Duplicate column name -> lompati.
-- ------------------------------------------------------------
ALTER TABLE `products`
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `status`;

-- ------------------------------------------------------------
-- 3) Verifikasi struktur dan data.
-- ------------------------------------------------------------
SHOW COLUMNS FROM `products` LIKE 'is_active';

SELECT id, name, status, is_active
FROM products
ORDER BY id
LIMIT 10;

-- ------------------------------------------------------------
-- 4) Tandai migrasi Laravel sudah dijalankan (jalan sekali).
--    Cek dulu apakah record sudah ada:
-- ------------------------------------------------------------
SELECT * FROM `migrations`
WHERE migration = '2026_12_14_000000_add_is_active_to_products_table';

--    Jika hasilnya kosong, jalankan dua query berikut:
SET @next_batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
VALUES ('2026_12_14_000000_add_is_active_to_products_table', @next_batch);
