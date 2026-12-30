<?php
/* Morning summary: to-dos finished on a day and open ones that are late (completed_at empty), for everybody at once. */
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='todos' AND index_name='idx_todo_completed' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db)) { $db->exec('ALTER TABLE `todos` ADD KEY `idx_todo_completed` (completed_at, due_date)'); } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `todos` DROP KEY `idx_todo_completed`'); } }];
