<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Notify, Response, Storage, ValidationException};
use Modules\Projects\Services\{ProjectAccess as PA, ProjectBrief, ProjectService as PS, ServiceCatalog as SC};

/** Projects: list, create/edit, detail tabs (overview, brief, board, list, milestones, change requests, files). */
final class ProjectController extends Controller {
  /** Load a project the current user may see, or 404 (never reveal projects outside scope). */
  private function visible(int $id): array {
    $p = DB::first('SELECT p.*, c.name AS client_name, c.company AS client_company, c.status AS client_status, m.name AS manager_name, m.avatar AS manager_avatar, s.name AS service_name, s.color AS service_color FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id LEFT JOIN services s ON s.id=p.service_id WHERE p.id=?', [$id]);
    if (!$p || !PA::canSee($this->user(), $id)) { $this->abort(404, 'Project not found.'); }
    return $p; }

  private function manageable(int $id): array {
    $p = $this->visible($id);
    if (!PA::canManageProject($this->user(), $id)) { $this->abort(403, 'You cannot edit this project.'); }
    return $p; }

  public function index(): Response {
    $u = $this->user();
    [$w, $wp] = PA::scope($u, 'p.id'); $w0 = $w;
    $client = $this->request->int('client'); $q = $this->request->str('q'); $overdue = $this->request->str('due') === 'overdue';
    $view = ui_pref('projects', 'view', ['cards', 'table'], 'cards');
    /* One tab per status, Active first (the default); ?status= from older links opens that tab. A project of an inactive client
       is listed under Inactive unless it is completed (derived from the client, see PS::activeSql). */
    $tab = $this->request->str('tab') ?: $this->request->str('status');
    if (!isset(PS::STATUSES[$tab])) { $tab = 'active'; }
    $act = PS::activeSql('p'); $in = PS::inactiveSql('p');
    $cond = ['active' => "p.status='active' AND $act", 'on_hold' => "p.status='on_hold' AND $act", 'inactive' => "(p.status='inactive' OR (p.status<>'completed' AND $in))", 'completed' => "p.status='completed'"];
    /* ?service=<id>|none narrows the list and the tab counts (services read once: filter, pills and the bulk dialog) */
    $services = SC::all(); $svcIds = array_column($services, 'id');
    $service = $this->request->str('service');
    if ($service !== 'none' && !in_array((int) $service, array_map('intval', $svcIds), true)) { $service = ''; }
    $w .= $service === 'none' ? ' AND p.service_id IS NULL' : ($service !== '' ? ' AND p.service_id='.(int) $service : '');
    $tw = $w.' AND '.$cond[$tab];
    $sql = "SELECT p.id, p.name, p.code, p.status, p.priority, p.deadline, p.start_date, p.color, p.progress, p.budget, p.billing_type, p.hourly_rate, p.estimated_hours, p.client_id, p.service_id, c.name AS client_name, s.name AS service_name, s.color AS service_color, m.name AS manager_name, m.avatar AS manager_avatar FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN services s ON s.id=p.service_id LEFT JOIN users m ON m.id=p.manager_id WHERE $tw";
    $p = $wp;
    if ($overdue) { $sql .= ' AND p.deadline<?'; $p[] = date('Y-m-d'); }
    if ($client) { $sql .= ' AND p.client_id=?'; $p[] = $client; }
    if ($q !== '') { $sql .= ' AND (p.name LIKE ? OR p.code LIKE ? OR c.name LIKE ?)'; array_push($p, DB::like($q), DB::like($q), DB::like($q)); }
    $page = DB::paginate($sql." ORDER BY FIELD(p.status,'active','on_hold','inactive','completed'), p.deadline IS NULL, p.deadline, p.id DESC", $p, per_page($view === 'table' ? 20 : 12, 'projects'));
    $ids = array_column($page['items'], 'id');
    $members = []; $counts = []; $sec = PS::projectsSeconds($ids);
    if ($ids) {
      foreach (DB::all('SELECT pm.project_id, u.name, u.avatar FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id IN '.DB::in($ids).' ORDER BY u.name', $ids) as $m) { $members[$m['project_id']][] = $m; }
      $counts = DB::all("SELECT project_id, COUNT(*) AS total, SUM(status='done') AS done FROM tasks WHERE parent_id IS NULL AND project_id IN ".DB::in($ids).' GROUP BY project_id', $ids);
      $counts = array_column($counts, null, 'project_id'); }
    /* KPI tiles count active work only, whichever tab is open */
    $stats = DB::pairs("SELECT p.status, COUNT(*) FROM projects p WHERE $w0 AND $act GROUP BY p.status", $wp);
    $overdueN = (int) DB::value("SELECT COUNT(*) FROM projects p WHERE $w0 AND $act AND p.deadline<? AND p.status NOT IN ('completed','inactive')", [...$wp, date('Y-m-d')]);
    $tabs = DB::first('SELECT COUNT(*) AS total, '.implode(', ', array_map(static fn ($k, $c) => "COALESCE(SUM($c),0) AS $k", array_keys($cond), $cond)).' FROM projects p WHERE '.$w, $wp);
    $clients = DB::pairs("SELECT DISTINCT c.id, c.name FROM clients c JOIN projects p ON p.client_id=c.id WHERE $tw ORDER BY c.name", $wp);
    $manage = $this->can('projects.manage');
    $bulk = $manage && feature_on('clients') && array_filter($services, static fn ($s) => $s['status'] === 'active');
    return $this->view('projects::projects/index', ['title' => 'Projects', 'p' => $page, 'services' => $services, 'service' => $service, 'bulkClients' => $bulk ? SC::clients() : [], 'scripts' => ['js/projects.js'], 'members' => $members, 'counts' => $counts, 'stats' => $stats, 'overdue' => $overdueN, 'clients' => $clients, 'sec' => $sec, 'viewMode' => $view, 'tab' => $tab,
      'tabCounts' => array_map('intval', array_intersect_key($tabs, $cond)), 'allTotal' => (int) $tabs['total'], 'overdueOnly' => $overdue, 'styles' => ['css/projects.css']]); }

  /** Form lookups; an inactive client or archived service stays selectable on its own projects (saving must not detach them). */
  private function lookups(?int $id, ?int $client = null, ?int $service = null): array {
    $cl = SC::clients($client);
    return ['clients' => array_map(static fn ($c) => $c['label'], $cl), 'clientNames' => array_map(static fn ($c) => $c['name'], $cl), 'services' => SC::options($service), 'scripts' => ['js/projects.js'],
      'users' => PS::users(), 'memberIds' => $id ? array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$id])) : [], 'styles' => ['css/projects.css']]; }

  /** New project; ?service_id=&client_id= (from a service or client page) fills the name "<Client> – <Service>", colour and description. */
  public function create(): Response {
    $cid = $this->request->int('client_id'); $sid = $this->request->int('service_id');
    $lk = $this->lookups(null);
    $pr = ['id' => null, 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => PS::COLORS[random_int(0, 5)], 'manager_id' => $this->uid(), 'client_id' => $cid ?: null, 'service_id' => null, 'start_date' => date('Y-m-d')];
    if ($s = $lk['services'][$sid] ?? null) { $pr = ['service_id' => $sid, 'color' => $s['color'], 'description' => $s['description'], 'name' => SC::uniqueNames([SC::projectName($lk['clientNames'][$cid] ?? null, $s['name'])])[0]] + $pr; }
    return $this->view('projects::projects/form', ['title' => 'New project', 'pr' => $pr] + $lk); }

  /** One-click status change from the list (cards and table) or the project header. */
  public function status(int $id): Response {
    $pr = $this->manageable($id);
    $to = $this->request->str('status');
    if (!isset(PS::STATUSES[$to])) { throw new ValidationException(['status' => 'Choose a valid status.']); }
    $ret = $this->request->str('return');
    $back = preg_match('#^/projects(?:[/?][^\s]*)?$#', $ret) && !str_contains($ret, '//') ? $ret : '/projects/'.$id;
    if ($to === $pr['status']) { return $this->redirect($back); }
    DB::update('projects', ['status' => $to, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    Audit::log('project.status', 'project', $id, ['before' => $pr['status'], 'after' => $to]);
    $this->flash($pr['name'].' is now '.PS::STATUSES[$to].'.');
    return $this->redirect($back); }

  public function edit(int $id): Response {
    $pr = $this->manageable($id);
    return $this->view('projects::projects/form', ['title' => 'Edit '.$pr['name'], 'pr' => $pr] + $this->lookups($id, $pr['client_id'] ? (int) $pr['client_id'] : null, $pr['service_id'] ? (int) $pr['service_id'] : null)); }

  /** Validated project fields. With a service the name may be left empty: it becomes "<Client> – <Service>" (numbered when taken). */
  private function data(?int $id, ?array $old = null): array {
    $d = $this->validate(['name' => ($this->request->int('service_id') ? 'nullable' : 'required').'|max:190', 'service_id' => 'nullable|integer', 'code' => 'nullable|max:30|regex:/^[A-Za-z0-9._-]+$/|unique:projects,code'.($id ? ",$id" : ''), 'client_id' => 'nullable|integer|exists:clients,id',
      'description' => 'nullable|max:20000', 'scope' => 'nullable|max:20000', 'deliverables' => 'nullable|max:20000', 'status' => 'required|in:'.implode(',', array_keys(PS::STATUSES)), 'priority' => 'required|in:'.implode(',', array_keys(PS::PRIORITIES)),
      'start_date' => 'nullable|date', 'deadline' => 'nullable|date', 'budget' => 'nullable|numeric|min:0|max:999999999999', 'billing_type' => 'required|in:'.implode(',', array_keys(PS::BILLING)), 'hourly_rate' => 'nullable|numeric|min:0|max:99999999',
      'estimated_hours' => 'nullable|numeric|min:0|max:99999999', 'color' => 'required|in:'.implode(',', PS::COLORS), 'manager_id' => 'nullable|integer|exists:users,id'], ['client_id' => 'Client', 'manager_id' => 'Project manager']);
    if ($d['start_date'] && $d['deadline'] && $d['deadline'] < $d['start_date']) { throw new ValidationException(['deadline' => 'Deadline must be on or after the start date.']); }
    if ($d['code'] !== null) { $d['code'] = strtoupper($d['code']); }
    if ($d['service_id']) {
      $svc = DB::first('SELECT s.name, s.description, s.status, (SELECT c.name FROM clients c WHERE c.id=?) AS client_name FROM services s WHERE s.id=?', [(int) $d['client_id'], $d['service_id']]);
      if (!$svc || ($svc['status'] !== 'active' && $d['service_id'] !== (int) ($old['service_id'] ?? 0))) { throw new ValidationException(['service_id' => 'Choose an active service.']); }
      $auto = SC::projectName($svc['client_name'], $svc['name']);
      if ($d['name'] === null || (!$id && $d['name'] === $auto)) { $d['name'] = $id ? $auto : SC::uniqueNames([$auto])[0]; }
      if (!$id && $d['description'] === null) { $d['description'] = $svc['description']; } }
    elseif ($d['name'] === null) { throw new ValidationException(['name' => 'Project name is required.']); }
    return $d; }

  /** Validated member ids (active users only). */
  private function memberIds(): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $this->request->arr('members')))));
    return $ids ? array_map('intval', DB::column("SELECT id FROM users WHERE status='active' AND id IN ".DB::in($ids), $ids)) : []; }

  public function store(): Response {
    $d = $this->data(null);
    $members = $this->memberIds();
    $now = date('Y-m-d H:i:s');
    $id = DB::transaction(function () use ($d, $members, $now) {
      $id = DB::insert('projects', $d + ['created_by' => $this->uid(), 'created_at' => $now, 'updated_at' => $now]);
      DB::insertMany('project_members', array_map(static fn ($m) => ['project_id' => $id, 'user_id' => $m, 'role' => null], $members));
      return $id; });
    PA::flush();
    Audit::log('projects.project.create', 'project', $id, ['name' => $d['name'], 'members' => count($members)] + ($d['service_id'] ? ['service' => $d['service_id']] : []));
    $this->notifyAdded($id, $d['name'], array_unique([...$members, (int) $d['manager_id']]));
    $this->flash('Project created.');
    return $this->redirect('/projects/'.$id); }

  public function update(int $id): Response {
    $old = $this->manageable($id);
    $d = $this->data($id, $old);
    $members = $this->memberIds();
    $before = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$id]));
    DB::transaction(function () use ($id, $d, $members, $before) {
      DB::update('projects', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      if ($gone = array_values(array_diff($before, $members))) { DB::query('DELETE FROM project_members WHERE project_id=? AND user_id IN '.DB::in($gone), [$id, ...$gone]); }
      DB::insertMany('project_members', array_map(static fn ($m) => ['project_id' => $id, 'user_id' => $m, 'role' => null], array_values(array_diff($members, $before)))); });
    PA::flush();
    $added = array_diff($members, $before);
    if ((int) $d['manager_id'] && (int) $d['manager_id'] !== (int) $old['manager_id']) { $added[] = (int) $d['manager_id']; }
    $this->notifyAdded($id, $d['name'], array_unique($added));
    Audit::log('projects.project.update', 'project', $id, ['changed' => array_keys(array_diff_assoc(array_map('strval', $d), array_map('strval', array_intersect_key($old, $d)))), 'members_added' => array_values(array_diff($members, $before)), 'members_removed' => array_values(array_diff($before, $members))]);
    $this->flash('Project updated.');
    return $this->redirect('/projects/'.$id); }

  private function notifyAdded(int $id, string $name, array $uids): void {
    foreach ($uids as $uid) { if ($uid && $uid !== $this->uid()) { Notify::user($uid, 'You were added to project '.$name, 'Open the project to see tasks and milestones.', '/projects/'.$id, false, 'folder'); } } }

  public function destroy(int $id): Response {
    $p = $this->visible($id);
    $files = DB::column("SELECT id FROM files WHERE module='projects' AND ((entity_type='project' AND entity_id=?) OR (entity_type='task' AND entity_id IN (SELECT id FROM tasks WHERE project_id=?)))", [$id, $id]);
    DB::transaction(static function () use ($id, $files) {
      foreach ($files as $f) { Storage::remove((int) $f); }
      DB::delete('client_activities', 'project_id=? AND client_id IS NULL', [$id]); /* the log of an internal project goes with it; client logs stay on the client */
      DB::delete('projects', 'id=?', [$id]); });
    Audit::log('projects.project.delete', 'project', $id, ['name' => $p['name']]);
    $this->flash('Project deleted.');
    return $this->redirect('/projects'); }

  public function upload(int $id): Response {
    $this->visible($id);
    if (!$this->can('projects.manage') && !$this->can('projects.tasks.manage') && !$this->can('projects.tasks.update_own')) { $this->abort(403, 'You cannot upload files to this project.'); }
    $f = $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose a file to upload.']);
    $cat = in_array($c = $this->request->str('category'), ['general', 'brief', 'design', 'contract', 'deliverable'], true) ? $c : 'general';
    $fid = Storage::attach($f, 'projects', 'project', $id, $cat);
    if ($this->request->wantsJson()) { /* the brief editor uploads pasted / dropped files and inserts an image or a link */
      $row = DB::find('files', $fid);
      return $this->json(['id' => $fid, 'name' => $row['original_name'], 'size' => (int) $row['size'], 'image' => in_array($row['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true), 'url' => url('/files/'.$fid.'/view'), 'download' => url('/files/'.$fid)]); }
    $this->flash('File uploaded.');
    return $this->redirect('/projects/'.$id.'?tab='.($this->request->str('return') === 'brief' ? 'brief' : 'files')); }

  public function show(int $id): Response {
    $u = $this->user();
    $pr = $this->visible($id);
    [$logView, $logWrite] = class_exists(\Modules\Crm\Services\ProjectLog::class) ? \Modules\Crm\Services\ProjectLog::access($u, $pr) : [false, false];
    $tab = in_array($t = $this->request->str('tab', 'overview'), ['overview', 'brief', 'board', 'list', 'milestones', 'changes', 'files', ...($logView ? ['log'] : [])], true) ? $t : 'overview';
    $team = DB::all('SELECT u.id, u.name, u.avatar, u.designation, pm.role FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=? ORDER BY u.name', [$id]);
    $sc = DB::pairs('SELECT status, COUNT(*) FROM tasks WHERE project_id=? AND parent_id IS NULL GROUP BY status', [$id]);
    $nums = DB::first("SELECT (SELECT COUNT(*) FROM milestones WHERE project_id=?) AS ms, (SELECT COUNT(*) FROM milestones WHERE project_id=? AND status='completed') AS ms_done, (SELECT COUNT(*) FROM change_requests WHERE project_id=? AND status='pending') AS cr, (SELECT COUNT(*) FROM files WHERE module='projects' AND entity_type='project' AND entity_id=?) AS files", [$id, $id, $id, $id]);
    $nums['log'] = $logView ? \Modules\Crm\Services\ProjectLog::count($id) : 0;
    $isBrief = $tab === 'brief';
    $data = ['title' => $pr['name'], 'pr' => $pr, 'tab' => $tab, 'team' => $team, 'sc' => $sc, 'nums' => array_map('intval', $nums), 'logView' => $logView, 'logWrite' => $logWrite,
      'styles' => ['css/projects.css', 'css/todos.css', ...($isBrief ? ['css/editor.css'] : []), ...($logView ? ['css/crm.css'] : []), ...($logWrite && feature_on('meetings') ? ['css/meetings.css'] : [])], 'scripts' => ['js/projects.js', 'js/taskdialog.js', ...($isBrief ? ['js/editor.js'] : []), ...($logWrite ? ['js/crm.js'] : []), ...($logWrite && feature_on('meetings') ? ['js/meetings.js'] : [])],
      'canManage' => PA::canManageProject($u, $id), 'canTasks' => PA::canManageTasks($u, $id), 'canCr' => $this->can('projects.change_requests.manage'), 'canDelete' => $this->can('projects.delete')];
    $data += match ($tab) {
      'overview' => $this->overview($pr),
      'brief' => ProjectBrief::tab($pr, $this->request, PA::canManageProject($u, $id)),
      'board' => $this->board($id),
      'list' => $this->taskList($id),
      'milestones' => ['milestones' => $this->milestones($id)],
      'changes' => ['crs' => DB::all('SELECT cr.*, d.name AS decided_name, c.name AS creator FROM change_requests cr LEFT JOIN users d ON d.id=cr.decided_by LEFT JOIN users c ON c.id=cr.created_by WHERE cr.project_id=? ORDER BY cr.id DESC', [$id])],
      'log' => \Modules\Crm\Services\ProjectLog::tab($pr, $this->request, $logWrite),
      'files' => ['files' => Storage::files('project', $id), 'taskFiles' => DB::all("SELECT f.id, f.original_name, f.size, f.created_at, t.id AS task_id, t.title AS task_title FROM files f JOIN tasks t ON t.id=f.entity_id WHERE f.module='projects' AND f.entity_type='task' AND t.project_id=? ORDER BY f.id DESC LIMIT 50", [$id])] };
    return $this->view('projects::projects/show', $data); }

  private function milestones(int $id): array {
    return DB::all("SELECT m.*, COUNT(t.id) AS total, IFNULL(SUM(t.status='done'),0) AS done FROM milestones m LEFT JOIN tasks t ON t.milestone_id=m.id AND t.parent_id IS NULL WHERE m.project_id=? GROUP BY m.id ORDER BY m.due_date IS NULL, m.due_date, m.position, m.id", [$id]); }

  private function overview(array $pr): array {
    $id = (int) $pr['id'];
    $sec = PS::on('time') ? PS::projectSeconds($id) : ['total' => 0, 'billable' => 0];
    $load = DB::pairs("SELECT assignee_id, COUNT(*) FROM tasks WHERE project_id=? AND status<>'done' AND assignee_id IS NOT NULL GROUP BY assignee_id", [$id]);
    $estTasks = (float) DB::value('SELECT IFNULL(SUM(estimated_hours),0) FROM tasks WHERE project_id=? AND parent_id IS NULL', [$id]);
    $upcoming = DB::all("SELECT t.id, t.title, t.due_date, t.status, t.priority, u.name AS assignee, u.avatar FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id WHERE t.project_id=? AND t.status<>'done' AND t.due_date IS NOT NULL ORDER BY t.due_date LIMIT 6", [$id]);
    $brief = DB::first('SELECT b.body_html, b.updated_at, u.name AS updated_name FROM project_briefs b LEFT JOIN users u ON u.id=b.updated_by WHERE b.project_id=?', [$id]);
    return ['brief' => $brief, 'milestones' => $this->milestones($id), 'sec' => $sec, 'load' => $load, 'estTasks' => $estTasks, 'upcoming' => $upcoming]; }

  private function board(int $id): array {
    $tasks = DB::all("SELECT t.id, t.title, t.status, t.priority, t.due_date, t.assignee_id, t.position, t.project_id, u.name AS assignee, u.avatar, IFNULL(s.total,0) AS sub_total, IFNULL(s.done,0) AS sub_done, IFNULL(c.n,0) AS comments, IFNULL(d.open_deps,0) AS open_deps
      FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id
      LEFT JOIN (SELECT parent_id, COUNT(*) AS total, SUM(status='done') AS done FROM tasks WHERE project_id=? AND parent_id IS NOT NULL GROUP BY parent_id) s ON s.parent_id=t.id
      LEFT JOIN (SELECT tc.task_id, COUNT(*) AS n FROM task_comments tc JOIN tasks x ON x.id=tc.task_id WHERE x.project_id=? GROUP BY tc.task_id) c ON c.task_id=t.id
      LEFT JOIN (SELECT td.task_id, COUNT(*) AS open_deps FROM task_dependencies td JOIN tasks dt ON dt.id=td.depends_on_id AND dt.status<>'done' JOIN tasks x ON x.id=td.task_id WHERE x.project_id=? GROUP BY td.task_id) d ON d.task_id=t.id
      WHERE t.project_id=? AND t.parent_id IS NULL ORDER BY t.position, t.id", [$id, $id, $id, $id]);
    $cols = array_fill_keys(array_keys(PS::TASK_STATUSES), []);
    foreach ($tasks as $t) { $t['editable'] = PA::canEditTask($this->user(), $t); $cols[$t['status']][] = $t; }
    return ['cols' => $cols]; }

  private function taskList(int $id): array {
    $f = ['assignee' => $this->request->str('assignee'), 'priority' => $this->request->str('priority'), 'status' => $this->request->str('status'), 'due' => $this->request->str('due'), 'q' => $this->request->str('q')];
    $sorts = ['title' => 't.title', 'status' => "FIELD(t.status,'todo','in_progress','review','done')", 'priority' => "FIELD(t.priority,'urgent','high','medium','low')", 'due' => 't.due_date IS NULL, t.due_date', 'assignee' => 'u.name', 'created' => 't.id'];
    $sort = isset($sorts[$s = $this->request->str('sort', 'due')]) ? $s : 'due';
    $dir = $this->request->str('dir') === 'desc' ? 'DESC' : 'ASC';
    $sql = "SELECT t.id, t.title, t.status, t.priority, t.due_date, t.estimated_hours, t.billable, t.assignee_id, t.project_id, u.name AS assignee, u.avatar, m.title AS milestone, (SELECT COUNT(*) FROM tasks s WHERE s.parent_id=t.id) AS subs FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id LEFT JOIN milestones m ON m.id=t.milestone_id WHERE t.project_id=? AND t.parent_id IS NULL";
    $p = [$id];
    if ($f['assignee'] === 'none') { $sql .= ' AND t.assignee_id IS NULL'; } elseif (ctype_digit($f['assignee'])) { $sql .= ' AND t.assignee_id=?'; $p[] = (int) $f['assignee']; }
    if (isset(PS::PRIORITIES[$f['priority']])) { $sql .= ' AND t.priority=?'; $p[] = $f['priority']; }
    if (isset(PS::TASK_STATUSES[$f['status']])) { $sql .= ' AND t.status=?'; $p[] = $f['status']; } elseif ($f['status'] === 'open') { $sql .= " AND t.status<>'done'"; }
    $today = date('Y-m-d');
    if ($f['due'] === 'overdue') { $sql .= " AND t.due_date<? AND t.status<>'done'"; $p[] = $today; }
    elseif ($f['due'] === 'week') { $sql .= ' AND t.due_date BETWEEN ? AND ?'; array_push($p, $today, date('Y-m-d', strtotime('sunday this week'))); }
    elseif ($f['due'] === 'none') { $sql .= ' AND t.due_date IS NULL'; }
    if ($f['q'] !== '') { $sql .= ' AND t.title LIKE ?'; $p[] = DB::like($f['q']); }
    $order = $sort === 'due' ? ($dir === 'DESC' ? 't.due_date IS NULL, t.due_date DESC' : 't.due_date IS NULL, t.due_date') : $sorts[$sort].' '.$dir;
    $page = DB::paginate("$sql ORDER BY $order, t.id", $p, 25);
    foreach ($page['items'] as &$t) { $t['editable'] = PA::canEditTask($this->user(), $t); }
    unset($t);
    return ['tp' => $page, 'f' => $f, 'sort' => $sort, 'dir' => $dir, 'members' => PS::team($id)]; } }
