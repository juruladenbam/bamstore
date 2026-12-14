-- ============================================================
-- Manual migration (ROLLBACK)
-- Migration : 2026_12_14_000000_add_is_active_to_products_table
-- PERINGATAN: Menghapus kolom `is_active` akan menghilangkan
-- status aktif/nonaktif seluruh produk.
-- ============================================================

-- 1) Hapus kolom (abaikan error jika kolom memang tidak ada).
ALTER TABLE `products`
  DROP COLUMN `is_active`;

-- 2) Hapus catatan migrasi agar konsisten dengan struktur DB.
DELETE FROM `migrations`
WHERE migration = '2026_12_14_000000_add_is_active_to_products_table';
