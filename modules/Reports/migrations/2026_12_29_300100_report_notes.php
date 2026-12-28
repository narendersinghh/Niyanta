<?php
/* Company reports: notes written to a person from the report pages (suggestion, complaint, idea, appreciation), read state and one reply.
   Plus two indexes for reading one period across the whole company: tracked time by start, finished tasks by completion. */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$has = static fn (\PDO $db, string $t, string $n): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='$t' AND index_name='$n' LIMIT 1")->fetchColumn();
$idx = ['time_entries' => ['idx_te_started' => 'started_at'], 'tasks' => ['idx_task_completed' => 'completed_at']];
return [
  'up' => static function (\PDO $db) use ($t, $has, $idx): void {
    $db->exec("CREATE TABLE IF NOT EXISTS report_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, author_id INT UNSIGNED NULL, type ENUM('suggestion','complaint','idea','appreciation') NOT NULL DEFAULT 'suggestion', body TEXT NOT NULL, project_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, read_at DATETIME NULL, reply VARCHAR(1000) NULL, replied_at DATETIME NULL,
      KEY idx_rn_user (user_id, read_at, id), KEY idx_rn_author (author_id), KEY idx_rn_project (project_id),
      CONSTRAINT fk_rn_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_rn_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL, CONSTRAINT fk_rn_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL)$t");
    foreach ($idx as $tb => $l) { foreach ($l as $n => $c) { if (!$has($db, $tb, $n)) { $db->exec("ALTER TABLE `$tb` ADD KEY `$n` ($c)"); } } } },
  'down' => static function (\PDO $db) use ($has, $idx): void {
    foreach ($idx as $tb => $l) { foreach (array_keys($l) as $n) { if ($has($db, $tb, $n)) { $db->exec("ALTER TABLE `$tb` DROP KEY `$n`"); } } }
    $db->exec('DROP TABLE IF EXISTS report_notes'); }];
