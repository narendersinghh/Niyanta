<?php
// Folders for project files (one level); files.folder_id NULL = no folder. client_visible: the client sees the folder on their private page.
// is_inbox: where uploads of the client go ("From client", at most one per project, made when first needed).
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='files' AND column_name='folder_id' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void {
    $db->exec('CREATE TABLE IF NOT EXISTS project_folders (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, name VARCHAR(80) NOT NULL, client_visible TINYINT(1) NOT NULL DEFAULT 0, is_inbox TINYINT(1) NOT NULL DEFAULT 0, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL, UNIQUE KEY uq_pf_name (project_id, name), CONSTRAINT fk_pf_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    if (!$has($db)) { $db->exec('ALTER TABLE files ADD folder_id INT UNSIGNED NULL, ADD KEY idx_files_folder (folder_id)'); } },
  'down' => static function (\PDO $db) use ($has): void {
    if ($has($db)) { $db->exec('ALTER TABLE files DROP KEY idx_files_folder, DROP folder_id'); }
    $db->exec('DROP TABLE IF EXISTS project_folders'); }];
