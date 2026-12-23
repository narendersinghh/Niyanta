<?php
// Activity log split: important (what people did to records and settings) vs other (background and tracking); per-screenshot entries
// removed (each screenshot is already stored with its time); problems outside the code moved out of the error log.
// Self-contained: an update runs migrations while the previous Core classes are still loaded, so the rules are copied here
// (kept in step with Core\Audit::OTHER and Core\ErrorLog::environmental()).
$other = '^(auth|access|monitoring|tracker|agent|desktop|backup|update|cron|retention|error_log|demo|system)[.]|^time[.](start|stop|idle_auto|switch|offline_resume)$|^attendance[.](break_start|break_end|auto_close|resume)$|^meetings[.](transcript[.](merge|ingest)|summary[.](log|queue))$|^ai[.]conversation[.]|[.](export|pdf|email_test|download|view|install_script)$';
$env = static fn (string $src, string $lvl, string $m): bool => ($src === 'desktop' && in_array($lvl, ['warning', 'info'], true))
  || preg_match('/Cannot reach your workspace|net::ERR_|not connected to the internet|could not be found \\(DNS\\)|secure connection was rejected|antivirus|company proxy|permission missing|Screen Recording permission|The server did not answer in time|The connection was interrupted/i', $m)
  || ($src === 'server' && preg_match('/^(Database briefly unavailable|\\d+ emails? could not be sent|Desktop app (release lookup|mirror) failed)/', $m))
  || ($src === 'browser' && preg_match('/^(Script error\\.?|Failed to fetch|Load failed|NetworkError when attempting to fetch resource\\.?|The network connection was lost\\.?|cancelled|AbortError.*)$/i', $m));
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='audit_logs' AND column_name='important' LIMIT 1")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has, $other, $env): void {
    if (!$has($db)) { $db->exec('ALTER TABLE `audit_logs` ADD `important` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_id`, ADD KEY `idx_al_important` (important, id)'); }
    $st = $db->prepare('UPDATE audit_logs SET important=1 WHERE user_id IS NOT NULL AND action NOT REGEXP ?'); $st->execute([$other]);
    do { $n = $db->exec("DELETE FROM audit_logs WHERE action='monitoring.screenshot' LIMIT 5000"); } while ($n > 0);
    $del = $db->prepare('DELETE FROM error_logs WHERE id=?');
    foreach ($db->query('SELECT id, source, level, message FROM error_logs')->fetchAll(\PDO::FETCH_ASSOC) as $r) { if ($env((string) $r['source'], (string) $r['level'], (string) $r['message'])) { $del->execute([$r['id']]); } } },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE `audit_logs` DROP KEY `idx_al_important`, DROP `important`'); } }];
