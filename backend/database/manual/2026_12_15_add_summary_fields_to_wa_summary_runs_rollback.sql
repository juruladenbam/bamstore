-- ============================================================
-- Manual migration (ROLLBACK)
-- PERINGATAN: Menghapus kolom ringkasan percakapan.
-- ============================================================

ALTER TABLE `wa_summary_runs`
  DROP COLUMN `topics`,
  DROP COLUMN `order_summary`,
  DROP COLUMN `conversation_summary`,
  DROP COLUMN `summary`;

DELETE FROM `migrations`
WHERE migration = '2026_12_15_000001_add_summary_fields_to_wa_summary_runs_table';
