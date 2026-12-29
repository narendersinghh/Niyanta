<?php
/* The day a project was finished, for "on time" in the reports. Projects that are already completed get the day the status was last set
   to Completed in the activity log, else the day their last task was finished; without either it stays empty (not judged). */
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='projects' AND column_name='completed_on'")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void {
    if (!$has($db)) { $db->exec('ALTER TABLE projects ADD completed_on DATE NULL AFTER deadline'); }
    $day = []; foreach ($db->query("SELECT entity_id, meta, created_at FROM audit_logs WHERE action='project.status' AND entity_type='project' ORDER BY id") as $r) { if ((json_decode((string) $r['meta'], true)['after'] ?? '') === 'completed') { $day[(int) $r['entity_id']] = substr((string) $r['created_at'], 0, 10); } }
    $set = $db->prepare("UPDATE projects SET completed_on=? WHERE id=? AND status='completed' AND completed_on IS NULL"); foreach ($day as $id => $d) { $set->execute([$d, $id]); }
    $db->exec("UPDATE projects p SET p.completed_on=(SELECT DATE(MAX(t.completed_at)) FROM tasks t WHERE t.project_id=p.id) WHERE p.status='completed' AND p.completed_on IS NULL"); },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE projects DROP completed_on'); } }];
