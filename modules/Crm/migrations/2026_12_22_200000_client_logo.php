<?php
// Client logo or photo: a re-encoded image under storage/avatars, shown wherever the client's avatar appears.
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='clients' AND column_name='logo' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db)) { $db->exec('ALTER TABLE `clients` ADD `logo` VARCHAR(255) NULL AFTER `company`'); } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `clients` DROP `logo`'); } }];
