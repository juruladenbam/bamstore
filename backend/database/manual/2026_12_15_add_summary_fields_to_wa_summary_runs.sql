-- ============================================================
-- Manual migration (UP)
-- Migration : 2026_12_15_000001_add_summary_fields_to_wa_summary_runs_table
-- Tujuan    : Menambah kolom ringkasan percakapan pada wa_summary_runs
-- DBMS      : MySQL / MariaDB (cPanel phpMyAdmin, tanpa SSH)
-- Catatan   : Jalankan sekali. Jika muncul error #1060 Duplicate column
--             berarti kolom sudah ada -> lanjut ke bagian INSERT migrations.
-- ============================================================

ALTER TABLE `wa_summary_runs`
  ADD COLUMN `summary` LONGTEXT NULL AFTER `status`,
  ADD COLUMN `conversation_summary` LONGTEXT NULL AFTER `summary`,
  ADD COLUMN `order_summary` LONGTEXT NULL AFTER `conversation_summary`,
  ADD COLUMN `topics` JSON NULL AFTER `order_summary`;

-- Tandai migrasi Laravel sudah dijalankan (sekali saja)
SET @next_batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000001_add_summary_fields_to_wa_summary_runs_table', @next_batch
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations`
    WHERE migration = '2026_12_15_000001_add_summary_fields_to_wa_summary_runs_table'
);

-- Verifikasi
SHOW COLUMNS FROM `wa_summary_runs`;

SELECT id, migration, batch
FROM `migrations`
WHERE migration = '2026_12_15_000001_add_summary_fields_to_wa_summary_runs_table';
