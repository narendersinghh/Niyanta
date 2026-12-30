<?php
/* Ready task list of a service: its rows become the tasks of a new project (Services\ReadyTasks). */
return ['up' => [
"CREATE TABLE IF NOT EXISTS service_tasks (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, service_id INT UNSIGNED NOT NULL, position SMALLINT UNSIGNED NOT NULL DEFAULT 0, title VARCHAR(255) NOT NULL, description TEXT NULL, assignee_id INT UNSIGNED NULL, days SMALLINT UNSIGNED NOT NULL DEFAULT 1, hours DECIMAL(8,2) NULL, after_prev TINYINT(1) NOT NULL DEFAULT 1, KEY idx_st_service (service_id, position), KEY idx_st_user (assignee_id), CONSTRAINT fk_st_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE, CONSTRAINT fk_st_user FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
], 'down' => ["DROP TABLE IF EXISTS service_tasks"]];
