<?php
/* What a note is about: a stat, the whole performance, a project, client, task or meeting. label and span (the period or date) keep the wording and the number as they were when the note was written. */
$has = static fn (\PDO $db): bool => (bool) $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='report_notes' AND column_name='subject'")->fetchColumn();
return [
  'up' => static function (\PDO $db) use ($has): void {
    if (!$has($db)) { $db->exec("ALTER TABLE report_notes ADD subject VARCHAR(20) NULL AFTER body, ADD subject_id INT UNSIGNED NULL AFTER subject, ADD label VARCHAR(255) NULL AFTER subject_id, ADD span VARCHAR(80) NULL AFTER label, ADD client_id INT UNSIGNED NULL AFTER project_id, ADD KEY idx_rn_client (client_id), ADD CONSTRAINT fk_rn_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL"); }
    $db->exec("UPDATE report_notes n JOIN projects p ON p.id=n.project_id SET n.subject='project', n.subject_id=p.id, n.label=p.name WHERE n.subject IS NULL"); },
  'down' => static function (\PDO $db) use ($has): void { if ($has($db)) { $db->exec('ALTER TABLE report_notes DROP FOREIGN KEY fk_rn_client, DROP KEY idx_rn_client, DROP subject, DROP subject_id, DROP label, DROP span, DROP client_id'); } }];
