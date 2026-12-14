-- ============================================================
-- Manual migration (UP)
-- Migrations:
--   2026_12_14_000001_create_integration_settings_table
--   2026_12_14_000002_create_wablas_tables
-- Tujuan  : Tabel setting integrasi (Wablas & AI) dan tabel
--           webhook/ringkasan/kandidat pesanan chat.
-- DBMS    : MySQL / MariaDB (cPanel phpMyAdmin, tanpa SSH)
-- Catatan : Aman dijalankan ulang (CREATE TABLE IF NOT EXISTS,
--           INSERT migrations hanya jika belum ada).
-- ============================================================

-- ------------------------------------------------------------
-- 1) Tabel setting integrasi (nilai disimpan terenkripsi oleh Laravel)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `integration_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key` VARCHAR(255) NOT NULL,
    `value` LONGTEXT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `integration_settings_key_unique` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2) Grup WhatsApp yang dipantau
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wa_monitored_groups` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `group_id` VARCHAR(255) NOT NULL,
    `name` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `product_ids` JSON NULL,
    `last_seen_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `wa_monitored_groups_group_id_unique` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 3) Pesan grup masuk dari webhook Wablas
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wa_messages` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `wablas_message_id` VARCHAR(255) NOT NULL,
    `group_id` VARCHAR(255) NULL,
    `group_name` VARCHAR(255) NULL,
    `sender_phone` VARCHAR(255) NULL,
    `sender_name` VARCHAR(255) NULL,
    `message_type` VARCHAR(255) NOT NULL DEFAULT 'text',
    `body` LONGTEXT NULL,
    `media_url` VARCHAR(2048) NULL,
    `is_from_me` TINYINT(1) NOT NULL DEFAULT 0,
    `sent_at` TIMESTAMP NULL DEFAULT NULL,
    `raw_payload` LONGTEXT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `wa_messages_wablas_message_id_unique` (`wablas_message_id`),
    KEY `wa_messages_group_id_index` (`group_id`),
    KEY `wa_messages_sender_phone_index` (`sender_phone`),
    KEY `wa_messages_sent_at_index` (`sent_at`),
    KEY `wa_messages_group_id_sent_at_index` (`group_id`, `sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 4) Riwayat eksekusi ringkasan AI
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wa_summary_runs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `summary_date` DATE NOT NULL,
    `group_id` VARCHAR(255) NULL,
    `status` VARCHAR(255) NOT NULL DEFAULT 'pending',
    `trigger` VARCHAR(255) NOT NULL DEFAULT 'schedule',
    `ai_provider` VARCHAR(255) NULL,
    `ai_model` VARCHAR(255) NULL,
    `prompt_version` VARCHAR(255) NULL,
    `message_count` INT NOT NULL DEFAULT 0,
    `token_usage` JSON NULL,
    `redaction_map` LONGTEXT NULL,
    `error` TEXT NULL,
    `started_at` TIMESTAMP NULL DEFAULT NULL,
    `finished_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `wa_summary_runs_summary_date_index` (`summary_date`),
    KEY `wa_summary_runs_group_id_index` (`group_id`),
    KEY `wa_summary_runs_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 5) Kandidat pesanan hasil ringkasan AI
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wa_order_candidates` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `summary_run_id` BIGINT UNSIGNED NULL,
    `group_id` VARCHAR(255) NULL,
    `group_name` VARCHAR(255) NULL,
    `candidate_date` DATE NULL,
    `checkout_name` VARCHAR(255) NULL,
    `phone_number` VARCHAR(255) NULL,
    `qobilah` VARCHAR(255) NULL,
    `payment_method` VARCHAR(255) NULL,
    `format_source` VARCHAR(255) NULL,
    `confidence` DECIMAL(5, 2) NULL,
    `status` VARCHAR(255) NOT NULL DEFAULT 'needs_review',
    `notes` TEXT NULL,
    `excerpt` TEXT NULL,
    `source_message_ids` JSON NULL,
    `ai_notes` TEXT NULL,
    `raw_ai_json` LONGTEXT NULL,
    `duplicate_flag` TINYINT(1) NOT NULL DEFAULT 0,
    `duplicate_reason` VARCHAR(255) NULL,
    `duplicate_of_candidate_id` BIGINT UNSIGNED NULL,
    `duplicate_of_order_id` BIGINT UNSIGNED NULL,
    `reviewed_by` BIGINT UNSIGNED NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `imported_order_id` BIGINT UNSIGNED NULL,
    `import_error` TEXT NULL,
    `rolled_back_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `wa_order_candidates_imported_order_id_unique` (`imported_order_id`),
    KEY `wa_order_candidates_group_id_index` (`group_id`),
    KEY `wa_order_candidates_candidate_date_index` (`candidate_date`),
    KEY `wa_order_candidates_phone_number_index` (`phone_number`),
    KEY `wa_order_candidates_status_index` (`status`),
    CONSTRAINT `wa_order_candidates_summary_run_id_foreign`
        FOREIGN KEY (`summary_run_id`) REFERENCES `wa_summary_runs` (`id`) ON DELETE SET NULL,
    CONSTRAINT `wa_order_candidates_duplicate_of_candidate_id_foreign`
        FOREIGN KEY (`duplicate_of_candidate_id`) REFERENCES `wa_order_candidates` (`id`) ON DELETE SET NULL,
    CONSTRAINT `wa_order_candidates_duplicate_of_order_id_foreign`
        FOREIGN KEY (`duplicate_of_order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
    CONSTRAINT `wa_order_candidates_reviewed_by_foreign`
        FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `wa_order_candidates_imported_order_id_foreign`
        FOREIGN KEY (`imported_order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 6) Item kandidat pesanan
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wa_order_candidate_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `candidate_id` BIGINT UNSIGNED NOT NULL,
    `product_id` BIGINT UNSIGNED NULL,
    `sku` VARCHAR(255) NULL,
    `matched_name` VARCHAR(255) NULL,
    `recipient_name` VARCHAR(255) NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `price_hint` DECIMAL(12, 2) NULL,
    `variant_ids` JSON NULL,
    `variant_labels` JSON NULL,
    `confidence` DECIMAL(5, 2) NULL,
    `resolution_status` VARCHAR(255) NOT NULL DEFAULT 'needs_review',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `wa_order_candidate_items_candidate_id_foreign`
        FOREIGN KEY (`candidate_id`) REFERENCES `wa_order_candidates` (`id`) ON DELETE CASCADE,
    CONSTRAINT `wa_order_candidate_items_product_id_foreign`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 7) Tandai migrasi Laravel sudah dijalankan (sekali saja)
-- ------------------------------------------------------------
SET @next_batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000001_create_integration_settings_table', @next_batch
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations`
    WHERE migration = '2026_12_14_000001_create_integration_settings_table'
);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000002_create_wablas_tables', @next_batch
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations`
    WHERE migration = '2026_12_14_000002_create_wablas_tables'
);

-- ------------------------------------------------------------
-- 8) Verifikasi
-- ------------------------------------------------------------
SHOW TABLES LIKE 'integration_settings';
SHOW TABLES LIKE 'wa_%';

SELECT id, migration, batch
FROM `migrations`
WHERE migration IN (
    '2026_12_14_000001_create_integration_settings_table',
    '2026_12_14_000002_create_wablas_tables'
);
