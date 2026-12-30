<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, Notify, ValidationException, Validator};

/**
 * Task changes shared by the web app (TaskController) and AI apps (MCP): validation, dependency rule, progress, notifications and audit.
 * Access (canManageTasks / canEditTask) is the caller's check; $actor is the user making the change.
 */
final class TaskWrite {
  /** A task with its project name and manager (null when missing; visibility is the caller's check). */
  public static function find(int $id): ?array { return DB::first('SELECT t.*, p.name AS project_name, p.color AS project_color, p.manager_id AS project_manager FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=?', [$id]); }

  /** Validate task input (form fields) and make sure assignee and milestone belong to the project. $keepAssignee: the person it has now may stay, also after leaving the team. */
  public static function data(int $projectId, array $in, ?int $keepAssignee = null): array {
    $d = Validator::make($in, ['title' => 'required|max:255', 'description' => 'nullable|max:20000', 'status' => 'required|in:'.implode(',', array_keys(ProjectService::TASK_STATUSES)), 'priority' => 'required|in:'.implode(',', array_keys(ProjectService::PRIORITIES)),
      'assignee_id' => 'nullable|integer', 'milestone_id' => 'nullable|integer', 'start_date' => 'nullable|date', 'due_date' => 'nullable|date', 'estimated_hours' => 'nullable|numeric|min:0|max:99999', 'billable' => 'boolean'], ['assignee_id' => 'Assignee', 'milestone_id' => 'Milestone']);
    foreach (['assignee_id', 'milestone_id'] as $k) { $d[$k] = $d[$k] ?: null; }
    if ($d['assignee_id'] && $d['assignee_id'] !== $keepAssignee && !isset(ProjectService::team($projectId)[$d['assignee_id']])) { throw new ValidationException(['assignee_id' => 'Assignee must be a member of this project.']); }
    if ($d['milestone_id'] && !DB::value('SELECT 1 FROM milestones WHERE id=? AND project_id=?', [$d['milestone_id'], $projectId])) { throw new ValidationException(['milestone_id' => 'Milestone is invalid.']); }
    if ($d['start_date'] && $d['due_date'] && $d['due_date'] < $d['start_date']) { throw new ValidationException(['due_date' => 'Due date must be on or after the start date.']); }
    return $d; }

  /** Titles of unfinished dependencies blocking a task. */
  public static function openDeps(int $id): array { return DB::column("SELECT d.title FROM task_dependencies td JOIN tasks d ON d.id=td.depends_on_id WHERE td.task_id=? AND d.status<>'done'", [$id]); }

  public static function blockedMsg(array $titles): string { return 'This task is blocked, finish '.implode(', ', array_map(static fn ($t) => '“'.$t.'”', array_slice($titles, 0, 3))).(count($titles) > 3 ? ' and '.(count($titles) - 3).' more' : '').' first.'; }

  /** New task in a project from form input. Returns the task id. */
  public static function create(int $projectId, array $in, int $actor): int {
    $d = self::data($projectId, $in);
    $now = date('Y-m-d H:i:s');
    if ($d['status'] === 'done') { $d['completed_at'] = $now; }
    $tid = DB::insert('tasks', $d + ['project_id' => $projectId, 'position' => (int) DB::value('SELECT IFNULL(MAX(position),0)+1 FROM tasks WHERE project_id=? AND status=?', [$projectId, $d['status']]), 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now]);
    ProjectService::recalcProgress($projectId);
    DB::update('projects', ['updated_at' => $now], 'id=?', [$projectId]);
    ProjectService::notifyAssignee($d + ['id' => $tid, 'project_id' => $projectId], $actor);
    Audit::log('projects.task.create', 'task', $tid, ['project_id' => $projectId, 'title' => $d['title']]);
    return $tid; }

  /** Save a task ($t: find()) from complete form input. Returns an error message when it cannot be marked done (open dependencies), else null. */
  public static function update(array $t, array $in, int $actor): ?string {
    $id = (int) $t['id'];
    $d = self::data((int) $t['project_id'], $in, (int) $t['assignee_id'] ?: null);
    if ($d['status'] === 'done' && $t['status'] !== 'done' && ($open = self::openDeps($id))) { return self::blockedMsg($open); }
    $d['completed_at'] = $d['status'] === 'done' ? ($t['completed_at'] ?? date('Y-m-d H:i:s')) : null;
    DB::update('tasks', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    if ($d['status'] !== $t['status']) { ProjectService::recalcProgress((int) $t['project_id']); }
    if ($d['status'] === 'done' && $t['status'] !== 'done') { self::free(['title' => $d['title']] + $t, $actor); }
    if ((int) $d['assignee_id'] !== (int) $t['assignee_id']) { ProjectService::notifyAssignee($d + ['id' => $id, 'project_id' => $t['project_id']], $actor); }
    Audit::log('projects.task.update', 'task', $id, ['changed' => array_keys(array_diff_assoc(array_map('strval', $d), array_map('strval', array_intersect_key($t, $d))))]);
    return null; }

  /** Form input holding a task's current values, to change only some of them with update(). */
  public static function input(array $t): array { return array_map(static fn ($v) => $v === null ? '' : (string) $v, array_intersect_key($t, array_flip(['title', 'description', 'status', 'priority', 'assignee_id', 'milestone_id', 'start_date', 'due_date', 'estimated_hours', 'billable']))); }

  /** Status change after the dependency check ($t: find()). Returns an error message or null. */
  public static function status(array $t, string $status, int $actor): ?string {
    if (!isset(ProjectService::TASK_STATUSES[$status])) { return 'Invalid status.'; }
    if ($status === $t['status']) { return null; }
    if ($status === 'done' && ($open = self::openDeps((int) $t['id']))) { return self::blockedMsg($open); }
    DB::update('tasks', ['status' => $status, 'completed_at' => $status === 'done' ? date('Y-m-d H:i:s') : null, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [(int) $t['id']]);
    ProjectService::recalcProgress((int) $t['project_id']);
    Audit::log('projects.task.status', 'task', (int) $t['id'], ['from' => $t['status'], 'to' => $status]);
    if ($status === 'done') { self::free($t, $actor); }
    if ($status === 'review' && $t['project_manager'] && (int) $t['project_manager'] !== $actor) { Notify::user((int) $t['project_manager'], 'Task ready for review: '.$t['title'], 'Project: '.$t['project_name'], '/tasks/'.$t['id'], false, 'eye'); }
    return null; }

  /** $t was just finished: tell the people whose tasks waited only for it that they can start (one message per person). */
  private static function free(array $t, int $actor): void {
    $by = [];
    foreach (DB::all("SELECT n.id, n.title, n.due_date, n.assignee_id FROM task_dependencies td JOIN tasks n ON n.id=td.task_id AND n.status='todo' JOIN users u ON u.id=n.assignee_id AND u.status='active' JOIN projects p ON p.id=n.project_id AND p.status NOT IN ('completed','inactive')
      WHERE td.depends_on_id=? AND n.assignee_id<>? AND NOT EXISTS (SELECT 1 FROM task_dependencies x JOIN tasks d ON d.id=x.depends_on_id WHERE x.task_id=n.id AND d.status<>'done') ORDER BY n.due_date IS NULL, n.due_date, n.position, n.id", [(int) $t['id'], $actor]) as $n) { $by[(int) $n['assignee_id']][] = $n; }
    foreach ($by as $who => $l) {
      $due = static fn (array $n): string => $n['due_date'] ? ' · Due '.fdate($n['due_date']) : '';
      if (count($l) === 1) { Notify::user($who, 'You can start: '.$l[0]['title'], '“'.$t['title'].'” is done. Project: '.$t['project_name'].$due($l[0]), '/tasks/'.$l[0]['id'], 'tasks', 'play'); }
      else { Notify::user($who, 'You can start: '.$l[0]['title'].' and '.(count($l) - 1).' more', '“'.$t['title'].'” is done. Project: '.$t['project_name']."\n".implode("\n", array_map(static fn ($n) => $n['title'].$due($n), array_slice($l, 0, 8))), '/projects/'.$t['project_id'].'?tab=list&status=open&assignee='.$who, 'tasks', 'play'); } } }

  /** Comment on a task ($t: find()) as $actor (users row); the assignee and creator are told. Returns the comment id. */
  public static function comment(array $t, string $body, array $actor): int {
    $d = Validator::make(['body' => $body], ['body' => 'required|max:5000'], ['body' => 'Comment']);
    $id = (int) $t['id']; $uid = (int) $actor['id'];
    $cid = DB::insert('task_comments', ['task_id' => $id, 'user_id' => $uid, 'body' => $d['body'], 'created_at' => date('Y-m-d H:i:s')]);
    Audit::log('projects.task.comment', 'task', $id, ['comment_id' => $cid]);
    foreach (array_unique(array_filter([(int) $t['assignee_id'], (int) $t['created_by']])) as $to) { if ($to !== $uid) { Notify::user($to, $actor['name'].' commented on '.$t['title'], str_limit($d['body'], 160), '/tasks/'.$id.'#comments', false, 'message'); } }
    return $cid; } }
