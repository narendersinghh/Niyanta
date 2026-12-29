<?php
// Hours HR entered for a day on which the person starts tracking later: kept beside the tracked time (AttendanceService::recompute()).
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='attendance' AND column_name='added_seconds' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db)) { $db->exec('ALTER TABLE `attendance` ADD `added_seconds` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `worked_seconds`'); } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `attendance` DROP `added_seconds`'); } }];
