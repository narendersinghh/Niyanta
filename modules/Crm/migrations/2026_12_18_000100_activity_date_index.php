<?php
// Newest client and project logs across every client (dashboard "Recent activity" for people who see all clients, the activity lists): ORDER BY occurred_at DESC LIMIT n reads the index instead of sorting the whole table.
$has = static fn (\PDO $db, string $t, string $n): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='$t' AND index_name='$n' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db, 'client_activities', 'idx_ca_occurred')) { $db->exec('ALTER TABLE `client_activities` ADD KEY `idx_ca_occurred` (occurred_at)'); } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db, 'client_activities', 'idx_ca_occurred')) { $db->exec('ALTER TABLE `client_activities` DROP KEY `idx_ca_occurred`'); } }];
