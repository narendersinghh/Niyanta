<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response, Storage, ValidationException};
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS, ReadyTasks, TaskWrite as TW};

/** Tasks: My Tasks, detail, create/edit, status & Kanban moves, subtasks, dependencies, comments, attachments. */
final class TaskController extends Controller {
  /** Task in a visible project, or 404. */
  private function task(int $id): array {
    $t = TW::find($id);
    if (!$t || !PA::canSee($this->user(), (int) $t['project_id'])) { $this->abort(404, 'Task not found.'); }
    return $t; }

  private function editable(int $id): array {
    $t = $this->task($id);
    if (!PA::canEditTask($this->user(), $t)) { $this->abort(403, 'You can only update tasks assigned to you.'); }
    return $t; }

  private function managed(int $id): array {
    $t = $this->task($id);
    if (!PA::canManageTasks($this->user(), (int) $t['project_id'])) { $this->abort(403, 'You cannot edit this task.'); }
    return $t; }

  /** Error that works for both AJAX (JSON 422) and normal forms (toast + back). */
  private function fail(string $msg, string $fallback = '/tasks'): Response {
    if ($this->request->wantsJson()) { return $this->json(['error' => $msg], 422); }
    $this->flash($msg, 'error');
    return $this->redirect(PS::returnPath($this->request, $fallback)); }

  public function store(int $id): Response {
    if (!PA::canManageTasks($this->user(), $id)) { $this->abort(404, 'Project not found.'); }
    $tid = TW::create($id, $this->request->all(), $this->uid());
    if ($this->request->wantsJson()) {
      $card = DB::first('SELECT t.id, t.title, t.status, t.priority, t.due_date, t.assignee_id, t.project_id, u.name AS assignee, u.avatar, 0 AS sub_total, 0 AS sub_done, 0 AS comments, 0 AS open_deps FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id WHERE t.id=?', [$tid]);
      $card['editable'] = PA::canEditTask($this->user(), $card);
      return $this->json(['ok' => true, 'message' => 'Task added', 'html' => \Core\View::partial('projects::projects/kcard', ['t' => $card]), 'progress' => (int) DB::value('SELECT progress FROM projects WHERE id=?', [$id])]); }
    $this->flash('Task added.');
    return $this->redirect(PS::returnPath($this->request, '/projects/'.$id.'?tab=board')); }

  /** Tasks of the project's services that it does not have yet, from a day on. People who are not in the team are added when the user may edit the project. */
  public function addReady(int $id): Response {
    if (!PA::canManageTasks($this->user(), $id)) { $this->abort(404, 'Project not found.'); }
    $d = $this->validate(['start_date' => 'required|date'], ['start_date' => 'First day']);
    $n = ReadyTasks::addTo(DB::find('projects', $id), $d['start_date'], $this->uid(), PA::canManageProject($this->user(), $id));
    $this->flash($n ? plural($n, 'task').' added.' : 'The project has all these tasks already.');
    return $this->redirect(PS::returnPath($this->request, '/projects/'.$id.'?tab=board')); }

  /** New task dialog: team, milestones and billing default of a project the user may add tasks to (JSON). */
  public function formData(int $id): Response {
    if (!PA::canManageTasks($this->user(), $id)) { $this->abort(404, 'Project not found.'); }
    $d = \Modules\Todos\Services\TaskDialog::projectData($id);
    $pairs = static fn (array $a): array => array_map(null, array_keys($a), array_values($a));
    return $this->json(['team' => $pairs($d['team']), 'milestones' => $pairs($d['milestones']), 'billable' => $d['billable']]); }

  public function update(int $id): Response {
    if ($err = TW::update($this->managed($id), $this->request->all(), $this->uid())) { return $this->fail($err, '/tasks/'.$id); }
    $this->flash('Task updated.');
    return $this->redirect('/tasks/'.$id); }

  /** Only the due date and the person, from the morning summary (JSON). */
  public function plan(int $id): Response {
    $t = $this->managed($id); $in = array_intersect_key($this->request->all(), ['due_date' => 1, 'assignee_id' => 1]);
    if ($err = TW::update($t, $in + TW::input($t), $this->uid())) { return $this->fail($err, '/tasks/'.$id); }
    $n = DB::first('SELECT t.due_date, u.name FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id WHERE t.id=?', [$id]);
    $text = ($n['due_date'] ? 'Now due '.fdate($n['due_date'], 'D, d M') : 'No due date').' · '.($n['name'] ?? 'Nobody assigned');
    if ($this->request->wantsJson()) { return $this->json(['ok' => true, 'message' => 'Task changed', 'text' => $text, 'late' => $n['due_date'] && $n['due_date'] < date('Y-m-d')]); }
    $this->flash('Task changed.');
    return $this->redirect(PS::returnPath($this->request, '/tasks/'.$id)); }

  public function status(int $id): Response {
    $t = $this->task($id);
    $parent = $t['parent_id'] ? DB::first('SELECT id, project_id, assignee_id FROM tasks WHERE id=?', [(int) $t['parent_id']]) : null;
    if (!PA::canSetStatus($this->user(), $t, $parent)) { $this->abort(403, 'You can only update tasks assigned to you.'); }
    $status = $this->request->str('status');
    if (!isset(PS::TASK_STATUSES[$status])) { return $this->fail('Invalid status.'); }
    if ($err = TW::status($t, $status, $this->uid())) { return $this->fail($err, '/tasks/'.$id); }
    if ($this->request->wantsJson()) { return $this->json(['ok' => true, 'progress' => (int) DB::value('SELECT progress FROM projects WHERE id=?', [(int) $t['project_id']])]); }
    $this->flash('Status set to '.PS::TASK_STATUSES[$status].'.');
    return $this->redirect(PS::returnPath($this->request, '/tasks/'.$id)); }

  /** Kanban drop: new status + ordered ids of the target column. */
  public function move(int $id): Response {
    $t = $this->editable($id);
    if ($t['parent_id']) { return $this->fail('Subtasks are not shown on the board.'); }
    $status = $this->request->str('status');
    if (!isset(PS::TASK_STATUSES[$status])) { return $this->fail('Invalid status.'); }
    if ($err = TW::status($t, $status, $this->uid())) { return $this->fail($err); }
    $order = array_values(array_filter(array_map('intval', explode(',', $this->request->str('order')))));
    if ($order && PA::canManageTasks($this->user(), (int) $t['project_id'])) {
      $valid = array_map('intval', DB::column('SELECT id FROM tasks WHERE project_id=? AND status=? AND parent_id IS NULL AND id IN '.DB::in($order), [(int) $t['project_id'], $status, ...$order]));
      DB::transaction(static function () use ($order, $valid) {
        $pos = 0;
        foreach ($order as $tid) { if (in_array($tid, $valid, true)) { DB::update('tasks', ['position' => ++$pos], 'id=?', [$tid]); } } }); }
    elseif (($i = array_search($id, $order, true)) !== false) {
      $prev = $i > 0 ? (int) DB::value('SELECT position FROM tasks WHERE id=? AND project_id=?', [$order[$i - 1], (int) $t['project_id']]) : 0;
      DB::update('tasks', ['position' => $prev + 1], 'id=?', [$id]); }
    return $this->json(['ok' => true, 'message' => 'Moved to '.PS::TASK_STATUSES[$status], 'progress' => (int) DB::value('SELECT progress FROM projects WHERE id=?', [(int) $t['project_id']])]); }

  public function destroy(int $id): Response {
    $t = $this->managed($id);
    $files = DB::column("SELECT id FROM files WHERE module='projects' AND entity_type='task' AND (entity_id=? OR entity_id IN (SELECT id FROM tasks WHERE parent_id=?))", [$id, $id]);
    DB::transaction(static function () use ($id, $files) {
      foreach ($files as $f) { Storage::remove((int) $f); }
      DB::delete('tasks', 'id=?', [$id]); });
    PS::recalcProgress((int) $t['project_id']);
    Audit::log('projects.task.delete', 'task', $id, ['title' => $t['title'], 'project_id' => $t['project_id']]);
    $this->flash('Task deleted.');
    return $this->redirect($t['parent_id'] ? '/tasks/'.$t['parent_id'] : '/projects/'.$t['project_id'].'?tab=board'); }

  public function comment(int $id): Response {
    TW::comment($this->editable($id), $this->request->str('body'), $this->user());
    if ($this->request->wantsJson()) { return $this->json(['ok' => true, 'message' => 'Sent']); }
    $this->flash('Comment added.');
    return $this->redirect('/tasks/'.$id.'#comments'); }

  public function deleteComment(int $id, int $commentId): Response {
    $t = $this->task($id);
    $c = DB::first('SELECT * FROM task_comments WHERE id=? AND task_id=?', [$commentId, $id]) ?? $this->abort(404, 'Comment not found.');
    if ((int) $c['user_id'] !== $this->uid() && !PA::canManageTasks($this->user(), (int) $t['project_id'])) { $this->abort(403, 'You can only delete your own comments.'); }
    DB::delete('task_comments', 'id=?', [$commentId]);
    Audit::log('projects.task.comment_delete', 'task', $id, ['comment_id' => $commentId]);
    $this->flash('Comment deleted.');
    return $this->redirect('/tasks/'.$id.'#comments'); }

  public function subtask(int $id): Response {
    $t = $this->editable($id);
    if ($t['parent_id']) { return $this->fail('Subtasks cannot have their own subtasks.', '/tasks/'.$id); }
    $d = $this->validate(['title' => 'required|max:255', 'assignee_id' => 'nullable|integer', 'due_date' => 'nullable|date'], ['assignee_id' => 'Assignee']);
    $manage = PA::canManageTasks($this->user(), (int) $t['project_id']);
    $assignee = $manage && $d['assignee_id'] && isset(PS::team((int) $t['project_id'])[$d['assignee_id']]) ? $d['assignee_id'] : ($t['assignee_id'] ? (int) $t['assignee_id'] : null);
    $now = date('Y-m-d H:i:s');
    $sid = DB::insert('tasks', ['project_id' => $t['project_id'], 'parent_id' => $id, 'milestone_id' => $t['milestone_id'], 'title' => $d['title'], 'status' => 'todo', 'priority' => $t['priority'], 'assignee_id' => $assignee, 'due_date' => $d['due_date'], 'billable' => $t['billable'], 'position' => (int) DB::value('SELECT IFNULL(MAX(position),0)+1 FROM tasks WHERE parent_id=?', [$id]), 'created_by' => $this->uid(), 'created_at' => $now, 'updated_at' => $now]);
    if ($assignee && $assignee !== (int) $t['assignee_id']) { PS::notifyAssignee(['id' => $sid, 'title' => $d['title'], 'project_id' => $t['project_id'], 'assignee_id' => $assignee, 'due_date' => $d['due_date']], $this->uid()); }
    Audit::log('projects.task.subtask', 'task', $id, ['subtask_id' => $sid]);
    $this->flash('Subtask added.');
    return $this->redirect('/tasks/'.$id); }

  /** Would adding "task depends on dep" create a cycle? Walk dep's dependency chain within the project. */
  private function createsCycle(int $taskId, int $depId, int $projectId): bool {
    $edges = [];
    foreach (DB::all('SELECT td.task_id, td.depends_on_id FROM task_dependencies td JOIN tasks t ON t.id=td.task_id WHERE t.project_id=?', [$projectId]) as $e) { $edges[(int) $e['task_id']][] = (int) $e['depends_on_id']; }
    $stack = [$depId]; $seen = [];
    while ($stack) {
      $n = array_pop($stack);
      if ($n === $taskId) { return true; }
      if (isset($seen[$n])) { continue; }
      $seen[$n] = true;
      foreach ($edges[$n] ?? [] as $m) { $stack[] = $m; } }
    return false; }

  public function addDependency(int $id): Response {
    $t = $this->managed($id);
    $dep = $this->request->int('depends_on_id');
    if ($dep === $id || !DB::value('SELECT 1 FROM tasks WHERE id=? AND project_id=?', [$dep, (int) $t['project_id']])) { return $this->fail('Pick another task from the same project.', '/tasks/'.$id); }
    if ($this->createsCycle($id, $dep, (int) $t['project_id'])) { return $this->fail('That would create a circular dependency.', '/tasks/'.$id); }
    DB::query('INSERT IGNORE INTO task_dependencies (task_id, depends_on_id) VALUES (?,?)', [$id, $dep]);
    Audit::log('projects.task.dependency_add', 'task', $id, ['depends_on' => $dep]);
    $this->flash('Dependency added.');
    return $this->redirect('/tasks/'.$id); }

  public function removeDependency(int $id, int $depId): Response {
    $this->managed($id);
    DB::delete('task_dependencies', 'task_id=? AND depends_on_id=?', [$id, $depId]);
    Audit::log('projects.task.dependency_remove', 'task', $id, ['depends_on' => $depId]);
    $this->flash('Dependency removed.');
    return $this->redirect('/tasks/'.$id); }

  public function upload(int $id): Response {
    $this->editable($id);
    $f = $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose a file to upload.']);
    Storage::attach($f, 'projects', 'task', $id, 'attachment');
    $this->flash('Attachment uploaded.');
    return $this->redirect('/tasks/'.$id.'#files'); }

  public function show(int $id): Response {
    $u = $this->user();
    $t = $this->task($id);
    $t += DB::first('SELECT a.name AS assignee, a.avatar AS assignee_avatar, c.name AS creator, m.title AS milestone, pt.title AS parent_title FROM tasks t LEFT JOIN users a ON a.id=t.assignee_id LEFT JOIN users c ON c.id=t.created_by LEFT JOIN milestones m ON m.id=t.milestone_id LEFT JOIN tasks pt ON pt.id=t.parent_id WHERE t.id=?', [$id]);
    $subs = DB::all('SELECT s.id, s.title, s.status, s.due_date, s.assignee_id, s.project_id, u.name AS assignee, u.avatar FROM tasks s LEFT JOIN users u ON u.id=s.assignee_id WHERE s.parent_id=? ORDER BY s.position, s.id', [$id]);
    $deps = DB::all('SELECT d.id, d.title, d.status, d.due_date FROM task_dependencies td JOIN tasks d ON d.id=td.depends_on_id WHERE td.task_id=? ORDER BY d.title', [$id]);
    $blocking = DB::all('SELECT d.id, d.title, d.status FROM task_dependencies td JOIN tasks d ON d.id=td.task_id WHERE td.depends_on_id=? ORDER BY d.title', [$id]);
    $comments = DB::all('SELECT c.*, u.name, u.avatar FROM task_comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.task_id=? ORDER BY c.id', [$id]);
    $sec = PS::on('time') ? PS::taskSeconds([$id, ...array_map('intval', array_column($subs, 'id'))]) : [];
    $own = $sec[$id] ?? ['total' => 0, 'billable' => 0];
    $subSec = array_sum(array_map(static fn ($s) => $s['total'], array_diff_key($sec, [$id => 1])));
    $canEdit = PA::canEditTask($u, $t);
    $canManage = PA::canManageTasks($u, (int) $t['project_id']);
    $data = ['title' => $t['title'], 't' => $t, 'subs' => $subs, 'deps' => $deps, 'blocking' => $blocking, 'comments' => $comments, 'files' => Storage::files('task', $id), 'sec' => $own, 'subSec' => $subSec,
      'canEdit' => $canEdit, 'canManage' => $canManage, 'styles' => ['css/projects.css', 'css/todos.css'], 'scripts' => ['js/projects.js']];
    if ($data['clientReq'] = class_exists(\Modules\Crm\Services\ClientRequests::class) ? \Modules\Crm\Services\ClientRequests::forTask($id) : null) { $data['styles'][] = 'css/files.css'; $data['scripts'][] = 'js/files.js'; }
    if ($canManage) {
      $data['candidates'] = DB::pairs('SELECT id, title FROM tasks WHERE project_id=? AND id<>? AND id NOT IN (SELECT depends_on_id FROM task_dependencies WHERE task_id=?) ORDER BY parent_id IS NOT NULL, title LIMIT 300', [(int) $t['project_id'], $id, $id]);
      $data['assignees'] = PS::team((int) $t['project_id']);
      $data['milestoneOpts'] = DB::pairs('SELECT id, title FROM milestones WHERE project_id=? ORDER BY due_date IS NULL, due_date, position', [(int) $t['project_id']]);
      $s = DB::first('SELECT s.frequency, s.workdays_only, s.weekdays, s.month_day FROM todo_series_tasks l JOIN todo_series s ON s.id=l.series_id WHERE l.task_id=?', [$id]);
      $data['routine'] = $s ? \Modules\Todos\Services\Todos::repeatLabel($s) : null; }
    return $this->view('projects::tasks/show', $data); }

  /** My Tasks (assigned to me) or Team view (projects I manage / all for unrestricted users). */
  public function mine(): Response {
    $u = $this->user(); $uid = $this->uid();
    $teamAllowed = PA::unrestricted($u) || (bool) DB::value('SELECT 1 FROM projects WHERE manager_id=? LIMIT 1', [$uid]);
    $mode = $teamAllowed && $this->request->str('view') === 'team' ? 'team' : 'mine';
    [$w, $wp] = PA::scope($u, 'p.id');
    $sql = "SELECT t.id, t.title, t.status, t.priority, t.due_date, t.assignee_id, t.project_id, t.parent_id, p.name AS project, p.color, u.name AS assignee, u.avatar, pt.title AS parent_title FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN users u ON u.id=t.assignee_id LEFT JOIN tasks pt ON pt.id=t.parent_id WHERE $w AND t.status<>'done' AND p.status<>'inactive' AND ".PS::activeSql('p');
    $p = $wp;
    $assignee = $this->request->int('assignee');
    $project = $this->request->int('project');
    if ($mode === 'mine') { $sql .= ' AND t.assignee_id=?'; $p[] = $uid; }
    else {
      if (!PA::unrestricted($u)) { $sql .= ' AND p.manager_id=?'; $p[] = $uid; }
      if ($assignee) { $sql .= ' AND t.assignee_id=?'; $p[] = $assignee; } }
    if ($project) { $sql .= ' AND t.project_id=?'; $p[] = $project; }
    $tasks = DB::all($sql." ORDER BY t.due_date IS NULL, t.due_date, FIELD(t.priority,'urgent','high','medium','low'), t.id LIMIT 400", $p);
    $groups = ['overdue' => [], 'today' => [], 'week' => [], 'later' => [], 'none' => []];
    foreach ($tasks as $t) { $t['editable'] = PA::canEditTask($u, $t) || ($t['parent_id'] && (int) $t['assignee_id'] === $uid); $groups[PS::bucket($t['due_date'], $t['status'])][] = $t; }
    $mon = date('Y-m-d', strtotime('monday this week'));
    $week = [];
    for ($i = 0; $i < 7; $i++) { $week[date('Y-m-d', strtotime("$mon +$i day"))] = 0; }
    foreach ($tasks as $t) { if ($t['due_date'] && isset($week[$t['due_date']])) { $week[$t['due_date']]++; } }
    $doneWeek = (int) DB::value('SELECT COUNT(*) FROM tasks t JOIN projects p ON p.id=t.project_id WHERE '.$w.' AND t.status=\'done\' AND t.completed_at>=?'.($mode === 'mine' ? ' AND t.assignee_id=?' : ''), [...$wp, $mon.' 00:00:00', ...($mode === 'mine' ? [$uid] : [])]);
    $projects = DB::pairs("SELECT p.id, p.name FROM projects p WHERE $w AND p.status NOT IN ('completed','inactive') AND ".PS::activeSql('p').($mode === 'team' && !PA::unrestricted($u) ? ' AND p.manager_id='.(int) $uid : '').' ORDER BY p.name', $wp);
    $people = $mode === 'team' ? DB::pairs('SELECT DISTINCT u.id, u.name FROM users u JOIN tasks t ON t.assignee_id=u.id JOIN projects p ON p.id=t.project_id WHERE '.$w.(PA::unrestricted($u) ? '' : ' AND p.manager_id='.(int) $uid)." AND t.status<>'done' ORDER BY u.name", $wp) : [];
    return $this->view('projects::tasks/mine', ['title' => $mode === 'team' ? 'Team tasks' : 'My tasks', 'groups' => $groups, 'total' => count($tasks), 'week' => $week, 'doneWeek' => $doneWeek, 'mode' => $mode, 'teamAllowed' => $teamAllowed, 'projects' => $projects, 'people' => $people, 'project' => $project, 'assignee' => $assignee, 'styles' => ['css/projects.css', 'css/todos.css'], 'scripts' => ['js/projects.js', 'js/taskdialog.js']]); } }
