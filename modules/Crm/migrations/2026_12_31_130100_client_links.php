<?php
// Private client link (one per client) and what clients send through it. The secret is stored encrypted (to copy it again) and as a
// sha256 hash (to find the client); never in plain text. client_requests.sent_at NULL = files are still being uploaded.
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return [
  'up' => [
    "CREATE TABLE IF NOT EXISTS client_links (client_id INT UNSIGNED NOT NULL PRIMARY KEY, token_hash CHAR(64) NOT NULL, token_enc VARCHAR(255) NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 1, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL, UNIQUE KEY uq_cl_hash (token_hash), CONSTRAINT fk_clk_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE)$t",
    "CREATE TABLE IF NOT EXISTS client_requests (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_id INT UNSIGNED NOT NULL, project_id INT UNSIGNED NULL, folder_id INT UNSIGNED NULL, body TEXT NULL, status ENUM('new','accepted','done','declined') NOT NULL DEFAULT 'new', task_id INT UNSIGNED NULL, decline_note VARCHAR(500) NULL, decided_by INT UNSIGNED NULL, decided_at DATETIME NULL, sent_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, KEY idx_cr_client (client_id, sent_at), KEY idx_cr_project (project_id, sent_at), KEY idx_cr_status (status, sent_at), KEY idx_cr_task (task_id), KEY idx_cr_sent (sent_at, updated_at), CONSTRAINT fk_crq_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE)$t",
    "CREATE TABLE IF NOT EXISTS client_request_files (request_id INT UNSIGNED NOT NULL, file_id INT UNSIGNED NOT NULL, PRIMARY KEY (request_id, file_id), KEY idx_crf_file (file_id), CONSTRAINT fk_crf_request FOREIGN KEY (request_id) REFERENCES client_requests(id) ON DELETE CASCADE, CONSTRAINT fk_crf_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE)$t"],
  'down' => ['DROP TABLE IF EXISTS client_request_files', 'DROP TABLE IF EXISTS client_requests', 'DROP TABLE IF EXISTS client_links']];
