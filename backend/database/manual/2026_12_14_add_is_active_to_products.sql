-- ============================================================
-- Manual migration (UP)
-- Migration : 2026_12_14_000000_add_is_active_to_products_table
-- Tujuan    : Menambah kolom `is_active` pada tabel `products`
-- DBMS      : MySQL / MariaDB
-- ============================================================

-- ------------------------------------------------------------
-- 1) Cek apakah kolom `is_active` SUDAH ADA.
--    Jika hasilnya 0 -> lanjut ke langkah 2.
--    Jika hasilnya 1 -> JANGAN jalankan langkah 2.
-- ------------------------------------------------------------
SELECT COUNT(*) AS existing_column
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME   = 'products'
  AND COLUMN_NAME  = 'is_active';

-- ------------------------------------------------------------
-- 2) Tambah kolom `is_active`.
--    Default 1 (aktif) agar semua produk lama tetap bisa dijual.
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
-- 4) Tandai migrasi Laravel sudah dijalankan.
--    Ini mencegah `php artisan migrate` mencoba menambah kolom
--    yang sama untuk kedua kalinya.
-- ------------------------------------------------------------
SET @next_batch := (
  SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations
);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000000_add_is_active_to_products_table', @next_batch
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM migrations
  WHERE migration = '2026_12_14_000000_add_is_active_to_products_table'
);
