-- ============================================================
-- Manual migration (ROLLBACK)
-- PERINGATAN: Menghapus seluruh data integrasi Wablas/AI
-- (setting terenkripsi, pesan grup, ringkasan, kandidat pesanan).
-- Jalankan hanya jika ingin membatalkan fitur ini.
-- ============================================================

DROP TABLE IF EXISTS `wa_order_candidate_items`;
DROP TABLE IF EXISTS `wa_order_candidates`;
DROP TABLE IF EXISTS `wa_summary_runs`;
DROP TABLE IF EXISTS `wa_messages`;
DROP TABLE IF EXISTS `wa_monitored_groups`;
DROP TABLE IF EXISTS `integration_settings`;

DELETE FROM `migrations`
WHERE migration IN (
    '2026_12_14_000001_create_integration_settings_table',
    '2026_12_14_000002_create_wablas_tables'
);
