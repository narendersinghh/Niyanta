<?php
/* Day update (/work-reports/day): Goraiya's wording kept per person and day, and whether the evening reminder went out. The index finds a person's own comments of a day. */
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='task_comments' AND index_name='idx_tc_user'")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void {
    $db->exec('CREATE TABLE IF NOT EXISTS work_report_days (user_id INT UNSIGNED NOT NULL, day DATE NOT NULL, text TEXT NULL, asked_at DATETIME NULL, reminded_at DATETIME NULL, PRIMARY KEY (user_id, day), KEY idx_wrd_day (day), CONSTRAINT fk_wrd_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    if (!$has($db)) { $db->exec('ALTER TABLE task_comments ADD KEY idx_tc_user (user_id, created_at)'); } },
  'down' => static function (\PDO $db) use ($has): void { $db->exec('DROP TABLE IF EXISTS work_report_days'); if ($has($db)) { $db->exec('ALTER TABLE task_comments DROP KEY idx_tc_user'); } }];
