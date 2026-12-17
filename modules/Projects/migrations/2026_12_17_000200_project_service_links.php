<?php
/* Several services per project: project_service_links holds every linked service (projects.service_id stays the main one, kept in sync) and an optional default price per service. */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return ['up' => [
"ALTER TABLE services ADD price DECIMAL(12,2) NULL AFTER description",
"CREATE TABLE project_service_links (project_id INT UNSIGNED NOT NULL, service_id INT UNSIGNED NOT NULL, created_at DATETIME NULL, PRIMARY KEY (project_id, service_id), KEY idx_psl_service (service_id, project_id), CONSTRAINT fk_psl_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, CONSTRAINT fk_psl_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE)$t",
"INSERT IGNORE INTO project_service_links (project_id, service_id, created_at) SELECT id, service_id, COALESCE(created_at, NOW()) FROM projects WHERE service_id IS NOT NULL",
], 'down' => [
"DROP TABLE IF EXISTS project_service_links",
"ALTER TABLE services DROP COLUMN price",
]];
