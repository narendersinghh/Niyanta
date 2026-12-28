<?php
// Company documents can be written in Niyanta: source (uploaded file or written), draft / published, the published text with a plain copy for search,
// a working copy that saves itself (draft_*, draft_rev is its lock), versions, who opened which version, and the queue of drafts Goraiya writes.
return [
  'up' => [
    "ALTER TABLE `company_documents` ADD `source` ENUM('file','written') NOT NULL DEFAULT 'file' AFTER `category`, ADD `status` ENUM('draft','published') NOT NULL DEFAULT 'published' AFTER `source`, ADD `body_html` MEDIUMTEXT NULL AFTER `description`, ADD `body_text` MEDIUMTEXT NULL AFTER `body_html`, ADD `version` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `body_text`, ADD `published_at` DATETIME NULL AFTER `version`, ADD `draft_html` MEDIUMTEXT NULL AFTER `published_at`, ADD `draft_meta` TEXT NULL AFTER `draft_html`, ADD `draft_rev` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `draft_meta`, ADD `draft_at` DATETIME NULL AFTER `draft_rev`, ADD `draft_by` INT UNSIGNED NULL AFTER `draft_at`, ADD KEY `idx_cd_status` (`status`, `category`)",
    "CREATE TABLE `company_document_versions` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `document_id` INT UNSIGNED NOT NULL, `version` SMALLINT UNSIGNED NOT NULL, `title` VARCHAR(190) NOT NULL, `description` TEXT NULL, `body_html` MEDIUMTEXT NOT NULL, `note` VARCHAR(255) NULL, `user_id` INT UNSIGNED NULL, `created_at` DATETIME NOT NULL, UNIQUE KEY `uq_cdv` (`document_id`, `version`), CONSTRAINT `fk_cdv_doc` FOREIGN KEY (`document_id`) REFERENCES `company_documents` (`id`) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE `company_document_reads` (`document_id` INT UNSIGNED NOT NULL, `user_id` INT UNSIGNED NOT NULL, `version` SMALLINT UNSIGNED NOT NULL DEFAULT 0, `read_at` DATETIME NOT NULL, PRIMARY KEY (`document_id`, `user_id`), KEY `idx_cdr_user` (`user_id`), CONSTRAINT `fk_cdr_doc` FOREIGN KEY (`document_id`) REFERENCES `company_documents` (`id`) ON DELETE CASCADE, CONSTRAINT `fk_cdr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE `company_doc_jobs` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `topic` VARCHAR(30) NOT NULL, `title` VARCHAR(190) NOT NULL, `category` VARCHAR(30) NOT NULL DEFAULT 'policy', `extra` TEXT NULL, `status` ENUM('queued','writing','done','failed') NOT NULL DEFAULT 'queued', `error` VARCHAR(500) NULL, `document_id` INT UNSIGNED NULL, `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0, `user_id` INT UNSIGNED NULL, `started_at` DATETIME NULL, `finished_at` DATETIME NULL, `created_at` DATETIME NOT NULL, KEY `idx_cdj_status` (`status`, `id`), KEY `idx_cdj_doc` (`document_id`), CONSTRAINT `fk_cdj_doc` FOREIGN KEY (`document_id`) REFERENCES `company_documents` (`id`) ON DELETE SET NULL, CONSTRAINT `fk_cdj_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
  ],
  'down' => [
    'DROP TABLE IF EXISTS `company_doc_jobs`',
    'DROP TABLE IF EXISTS `company_document_reads`',
    'DROP TABLE IF EXISTS `company_document_versions`',
    "DELETE FROM `company_documents` WHERE `source`='written'",
    'ALTER TABLE `company_documents` DROP KEY `idx_cd_status`, DROP `source`, DROP `status`, DROP `body_html`, DROP `body_text`, DROP `version`, DROP `published_at`, DROP `draft_html`, DROP `draft_meta`, DROP `draft_rev`, DROP `draft_at`, DROP `draft_by`',
  ],
];
