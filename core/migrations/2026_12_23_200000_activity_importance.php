<?php
// Activity log split: important (what people did to records and settings) vs other (background and tracking); per-screenshot entries
// removed (each screenshot is already stored with its time); problems outside the code moved out of the error log.
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='audit_logs' AND column_name='important' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void {
    if (!$has($db)) { $db->exec('ALTER TABLE `audit_logs` ADD `important` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_id`, ADD KEY `idx_al_important` (important, id)'); }
    $st = $db->prepare('UPDATE audit_logs SET important=1 WHERE user_id IS NOT NULL AND action NOT REGEXP ?'); $st->execute([\Core\Audit::OTHER]);
    do { $n = $db->exec("DELETE FROM audit_logs WHERE action='monitoring.screenshot' LIMIT 5000"); } while ($n > 0);
    $del = $db->prepare('DELETE FROM error_logs WHERE id=?');
    foreach ($db->query('SELECT id, source, level, message FROM error_logs')->fetchAll(\PDO::FETCH_ASSOC) as $r) { if (\Core\ErrorLog::environmental((string) $r['source'], (string) $r['level'], (string) $r['message'])) { $del->execute([$r['id']]); } } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `audit_logs` DROP KEY `idx_al_important`, DROP `important`'); } }];
