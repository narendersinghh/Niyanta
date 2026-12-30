<?php
/* Morning summary: tasks finished on a day and work reports of a day, for everybody at once. */
$has = static fn (\PDO $db, string $t, string $n): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='$t' AND index_name='$n' LIMIT 1")->fetchColumn();
$keys = [['tasks', 'idx_task_completed', 'completed_at'], ['work_reports', 'idx_wr_period', 'period_start']];
return [
  'up' => static function (\PDO $db) use ($has, $keys): void { foreach ($keys as [$t, $n, $c]) { if (!$has($db, $t, $n)) { $db->exec("ALTER TABLE `$t` ADD KEY `$n` ($c)"); } } },
  'down' => static function (\PDO $db) use ($has, $keys): void { foreach ($keys as [$t, $n]) { if ($has($db, $t, $n)) { $db->exec("ALTER TABLE `$t` DROP KEY `$n`"); } } }];
