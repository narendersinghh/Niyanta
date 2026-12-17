<?php
// The bell menu and the notifications page list a person's newest notifications (user_id=? ORDER BY id DESC): idx_notif_user (user_id, read_at, id) cannot give that order, so every open sorted all of the person's rows.
$has = static fn (\PDO $db, string $t, string $n): bool => (bool) $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='$t' AND index_name='$n' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void { if (!$has($db, 'notifications', 'idx_notif_feed')) { $db->exec('ALTER TABLE `notifications` ADD KEY `idx_notif_feed` (user_id, id)'); } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db, 'notifications', 'idx_notif_feed')) { $db->exec('ALTER TABLE `notifications` DROP KEY `idx_notif_feed`'); } }];
