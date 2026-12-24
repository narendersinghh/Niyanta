<?php
// Flexible hours: leave approved while flexible hours are on is for planning only (flex=1): it neither lowers the month's expected hours nor
// charges the balance on approval; hours not made up are taken from leave at month end. Leave approved before (flex=0) keeps its charge.
// hr.leave.auto_shortage_from: the first month whose missing hours are taken from leave automatically, requested or not (never earlier months).
// It is December 2026, also when the update is installed later.
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='leave_requests' AND column_name='flex' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db)) { $db->exec('ALTER TABLE `leave_requests` ADD `flex` TINYINT(1) NOT NULL DEFAULT 0 AFTER `days`'); }
    $db->prepare("INSERT IGNORE INTO settings (`key`, `value`, updated_at) VALUES ('hr.leave.auto_shortage_from', ?, NOW())")->execute(['2026-12']); },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `leave_requests` DROP `flex`'); }
    $db->exec("DELETE FROM settings WHERE `key`='hr.leave.auto_shortage_from'"); }];
