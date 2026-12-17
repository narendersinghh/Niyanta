<?php
/* Services catalogue (what the company sells, e.g. SEO, Website development); a project is a service delivered to a client. */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return ['up' => [
"CREATE TABLE services (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, description TEXT NULL, color VARCHAR(20) NOT NULL DEFAULT 'lav', status ENUM('active','archived') NOT NULL DEFAULT 'active', created_by INT UNSIGNED NULL, created_at DATETIME NULL, updated_at DATETIME NULL, UNIQUE KEY uq_service_name (name), KEY idx_service_status (status, name))$t",
"ALTER TABLE projects ADD service_id INT UNSIGNED NULL AFTER client_id, ADD KEY idx_proj_service (service_id, client_id), ADD CONSTRAINT fk_proj_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE SET NULL",
], 'down' => [
"ALTER TABLE projects DROP FOREIGN KEY fk_proj_service",
"ALTER TABLE projects DROP KEY idx_proj_service, DROP COLUMN service_id",
"DROP TABLE IF EXISTS services",
]];
