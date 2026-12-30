<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response, Storage, ValidationException};
use Modules\Projects\Services\{Folders, ProjectAccess as PA, ProjectBrief, ProjectService as PS, ProjectWrite as PW, ReadyTasks, ServiceCatalog as SC};

/** Projects: list, create/edit, detail tabs (overview, brief, board, list, milestones, change requests, files). */
final class ProjectController extends Controller {
  /** Load a project the current user may see, or 404 (never reveal projects outside scope). */
  private function visible(int $id): array {
    $p = DB::first('SELECT p.*, c.name AS client_name, c.company AS client_company, c.logo AS client_logo, c.status AS client_status, m.name AS manager_name, m.avatar AS manager_avatar FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id WHERE p.id=?', [$id]);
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
    /* ?service=<id> keeps projects linked to that service in any slot, none those without services; it narrows the list and the tab
       counts (services read once: filter, pills and the New project dialog) */
    $services = SC::all(); $svcIds = array_column($services, 'id');
    $service = $this->request->str('service');
    if ($service !== 'none' && !in_array((int) $service, array_map('intval', $svcIds), true)) { $service = ''; }
    $w .= $service === 'none' ? ' AND NOT EXISTS (SELECT 1 FROM project_service_links sl WHERE sl.project_id=p.id)' : ($service !== '' ? ' AND EXISTS (SELECT 1 FROM project_service_links sl WHERE sl.project_id=p.id AND sl.service_id='.(int) $service.')' : '');
    $tw = $w.' AND '.$cond[$tab];
    $sql = "SELECT p.id, p.name, p.code, p.status, p.priority, p.deadline, p.start_date, p.color, p.progress, p.budget, p.billing_type, p.hourly_rate, p.estimated_hours, p.client_id, p.service_id, c.name AS client_name, m.name AS manager_name, m.avatar AS manager_avatar FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id WHERE $tw";
    $p = $wp;
    if ($overdue) { $sql .= ' AND p.deadline<?'; $p[] = date('Y-m-d'); }
    if ($client) { $sql .= ' AND p.client_id=?'; $p[] = $client; }
    if ($q !== '') { $sql .= ' AND (p.name LIKE ? OR p.code LIKE ? OR c.name LIKE ?)'; array_push($p, DB::like($q), DB::like($q), DB::like($q)); }
    $page = DB::paginate($sql." ORDER BY FIELD(p.status,'active','on_hold','inactive','completed'), p.deadline IS NULL, p.deadline, p.id DESC", $p, per_page($view === 'table' ? 20 : 12, 'projects'));
    $ids = array_column($page['items'], 'id');
    $members = []; $counts = []; $sec = PS::projectsSeconds($ids); $linked = $services ? SC::linked($ids) : [];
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
    return $this->view('projects::projects/index', ['title' => 'Projects', 'p' => $page, 'services' => $services, 'service' => $service, 'linked' => $linked, 'np' => $manage ? ['client' => $client, 'service' => (int) $service] + SC::newProject($services) : null, 'scripts' => ['js/projects.js'], 'members' => $members, 'counts' => $counts, 'stats' => $stats, 'overdue' => $overdueN, 'clients' => $clients, 'sec' => $sec, 'viewMode' => $view, 'tab' => $tab,
      'tabCounts' => array_map('intval', array_intersect_key($tabs, $cond)), 'allTotal' => (int) $tabs['total'], 'overdueOnly' => $overdue, 'styles' => ['css/projects.css']]); }

  /** Form lookups; an inactive client or manager and archived services stay selectable on their own projects (saving must not detach them). */
  private function lookups(?int $id, ?int $client = null, array $services = [], ?int $manager = null): array {
    $cl = SC::clients($client);
    return ['clients' => array_map(static fn ($c) => $c['label'], $cl), 'clientNames' => array_map(static fn ($c) => $c['name'], $cl), 'services' => SC::options($services), 'ready' => $id ? [] : ReadyTasks::totals(), 'scripts' => ['js/projects.js'],
      'users' => $users = PS::users(), 'managers' => $users + ($manager && !isset($users[$manager]) ? DB::pairs("SELECT id, CONCAT(name, ' (inactive)') FROM users WHERE id=?", [$manager]) : []), 'memberIds' => $id ? array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$id])) : [], 'styles' => ['css/projects.css']]; }

  /** Full form ("More options" in the New project dialog); ?service_id=&client_id= fills the name "<Client> – <Service>", colour and description, ?name= keeps a typed one. */
  public function create(): Response {
    $cid = $this->request->int('client_id'); $sid = $this->request->int('service_id');
    $lk = $this->lookups(null);
    $pr = ['id' => null, 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => array_rand(PS::SWATCHES), 'manager_id' => $this->uid(), 'client_id' => $cid ?: null, 'service_ids' => [], 'start_date' => date('Y-m-d')];
    if ($s = $lk['services'][$sid] ?? null) { $pr = ['service_ids' => [$sid], 'color' => $s['color'], 'description' => $s['description'], 'name' => SC::uniqueNames([SC::projectName($lk['clientNames'][$cid] ?? null, $s['name'])])[0]] + $pr; }
    if (($n = mb_substr($this->request->str('name'), 0, 190)) !== '') { $pr['name'] = $n; }
    return $this->view('projects::projects/form', ['title' => 'New project', 'pr' => $pr] + $lk); }

  /** One-click status change from the list (cards and table) or the project header. */
  public function status(int $id): Response {
    $pr = $this->manageable($id);
    $to = $this->request->str('status');
    if (!isset(PS::STATUSES[$to])) { throw new ValidationException(['status' => 'Choose a valid status.']); }
    $ret = $this->request->str('return');
    $back = preg_match('#^/projects(?:[/?][^\s]*)?$#', $ret) && !str_contains($ret, '//') ? $ret : '/projects/'.$id;
    if ($to === $pr['status']) { return $this->redirect($back); }
    DB::update('projects', ['status' => $to, 'completed_on' => $to === 'completed' ? date('Y-m-d') : null, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    Audit::log('project.status', 'project', $id, ['before' => $pr['status'], 'after' => $to]);
    $this->flash($pr['name'].' is now '.PS::STATUSES[$to].'.');
    return $this->redirect($back); }

  public function edit(int $id): Response {
    $pr = $this->manageable($id);
    $pr['service_ids'] = SC::linkedIds($id) ?: ($pr['service_id'] ? [(int) $pr['service_id']] : []);
    return $this->view('projects::projects/form', ['title' => 'Edit '.$pr['name'], 'pr' => $pr] + $this->lookups($id, $pr['client_id'] ? (int) $pr['client_id'] : null, $pr['service_ids'], (int) $pr['manager_id'])); }

  /** Form input; service_ids[] lists the services (main first), a lone service_id (older links and forms) counts as the only one. */
  private function input(): array {
    $in = $this->request->all();
    if (!$this->request->has('service_ids') && $this->request->has('service_id')) { $in['service_ids'] = [$this->request->int('service_id')]; }
    return $in; }

  /** The dialog sends client, service and name only (quick=1); the rest starts with defaults, the colour comes from the service. */
  public function store(): Response {
    $in = $this->input();
    if ($this->request->str('quick') === '1') {
      $color = DB::value('SELECT color FROM services WHERE id=?', [(int) (((array) ($in['service_ids'] ?? []))[0] ?? 0)]);
      $in += ['status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'start_date' => date('Y-m-d'), 'manager_id' => $this->uid(), 'color' => in_array($color, PS::COLORS, true) ? $color : array_rand(PS::SWATCHES)]; }
    $id = PW::create($in, $this->uid());
    $n = !empty($in['service_ids']) ? (int) DB::value('SELECT COUNT(*) FROM tasks WHERE project_id=?', [$id]) : 0;
    $this->flash('Project created'.($n ? ' with '.plural($n, 'task') : '').'.');
    return $this->redirect('/projects/'.$id); }

  public function update(int $id): Response {
    PW::update($this->manageable($id), $this->input(), $this->uid());
    $this->flash('Project updated.');
    return $this->redirect('/projects/'.$id); }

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

  /** One file (file; JSON for the uploader and the brief editor) or several at once (files[]) into the project or one of its folders. */
  public function upload(int $id): Response {
    $this->visible($id);
    if (!PA::canUpload($this->user(), $id)) { $this->abort(403, 'You cannot upload files to this project.'); }
    $list = ($one = $this->request->file('file')) ? [$one] : $this->request->files('files');
    if (!$list) { throw new ValidationException(['file' => 'Choose a file to upload.']); }
    $folder = Folders::chosen($id, $this->request->int('folder_id'));
    $cat = in_array($c = $this->request->str('category'), ['general', 'brief', 'design', 'contract', 'deliverable'], true) ? $c : 'general';
    $done = []; $bad = [];
    foreach ($list as $f) {
      try {
        Folders::checkRoom((int) $f['size']);
        $done[] = Storage::attach($f, 'projects', 'project', $id, $cat, Storage::PROJECT, Storage::mediaMax(), ['folder_id' => $folder ? (int) $folder['id'] : null]); }
      catch (ValidationException $e) { if (count($list) === 1) { throw $e; } $bad[] = str_limit((string) $f['name'], 60).': '.implode(' ', $e->errors); } }
    if ($this->request->wantsJson()) {
      $row = DB::find('files', $done[0] ?? 0) ?? throw new ValidationException(['file' => implode(' ', $bad)]);
      return $this->json(['id' => (int) $row['id'], 'name' => $row['original_name'], 'size' => (int) $row['size'], 'image' => Storage::kind((string) $row['mime']) === 'image', 'url' => url('/files/'.$row['id'].'/view'), 'download' => url('/files/'.$row['id'])]); }
    $this->flash(($done ? (count($done) === 1 ? 'File uploaded.' : count($done).' files uploaded.') : '').($bad ? ($done ? ' Not uploaded: ' : '').implode(' ', $bad) : ''), $bad ? 'error' : 'success');
    return $this->redirect('/projects/'.$id.'?tab='.($this->request->str('return') === 'brief' ? 'brief' : 'files'.($folder ? '&folder='.$folder['id'] : ''))); }

  /** Files tab: folders, one page of files (?folder=, ?q=, ?type=media|files) and the attachments of tasks. */
  private function filesTab(array $pr): array {
    $id = (int) $pr['id']; $u = $this->user();
    $folders = Folders::all($id);
    $folder = array_column($folders, null, 'id')[$this->request->int('folder')] ?? null;
    $q = mb_substr($this->request->str('q'), 0, 100); $kind = in_array($k = $this->request->str('type'), ['media', 'files'], true) ? $k : '';
    $root = !$folder && $q === '' && $kind === '';
    return ['folders' => $folders, 'folder' => $folder, 'fq' => $q, 'fkind' => $kind, 'fp' => Folders::files($id, $folder, $q, $kind), 'folderManage' => PA::canManageTasks($u, $id) || PA::canManageProject($u, $id),
      'clientPage' => $pr['client_id'] && feature_on('client_links'), 'taskFiles' => $root ? DB::all("SELECT f.id, f.original_name, f.mime, f.size, f.created_at, t.id AS task_id, t.title AS task_title FROM files f JOIN tasks t ON t.id=f.entity_id WHERE f.module='projects' AND f.entity_type='task' AND t.project_id=? ORDER BY f.id DESC LIMIT 50", [$id]) : []]; }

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
    $data = ['title' => $pr['name'], 'pr' => $pr, 'prServices' => SC::linked([$id])[$id] ?? [], 'tab' => $tab, 'team' => $team, 'sc' => $sc, 'nums' => array_map('intval', $nums), 'logView' => $logView, 'logWrite' => $logWrite,
      'styles' => ['css/projects.css', 'css/todos.css', ...(in_array($tab, ['files', 'overview'], true) ? ['css/files.css'] : []), ...($isBrief ? ['css/editor.css'] : []), ...($logView ? ['css/crm.css'] : []), ...($logWrite && feature_on('meetings') ? ['css/meetings.css'] : [])], 'scripts' => ['js/projects.js', 'js/taskdialog.js', ...(in_array($tab, ['files', 'overview'], true) ? ['js/files.js'] : []), ...($isBrief ? ['js/editor.js'] : []), ...($logWrite ? ['js/crm.js'] : []), ...($logWrite && feature_on('meetings') ? ['js/meetings.js'] : [])],
      'canManage' => PA::canManageProject($u, $id), 'canTasks' => PA::canManageTasks($u, $id), 'canCr' => $this->can('projects.change_requests.manage'), 'canDelete' => $this->can('projects.delete')];
    /* tasks of the services' lists that are not here yet: offered on the board and the list */
    $data['ready'] = $data['canTasks'] && $data['prServices'] && in_array($tab, ['board', 'list'], true) && in_array($pr['status'], ['active', 'on_hold'], true) ? ReadyTasks::missing($id, array_column($data['prServices'], 'id')) : [0, 0, 0];
    $data += match ($tab) {
      'overview' => $this->overview($pr),
      'brief' => ProjectBrief::tab($pr, $this->request, PA::canManageProject($u, $id)),
      'board' => $this->board($id),
      'list' => $this->taskList($id),
      'milestones' => ['milestones' => $this->milestones($id)],
      'changes' => ['crs' => DB::all('SELECT cr.*, d.name AS decided_name, c.name AS creator FROM change_requests cr LEFT JOIN users d ON d.id=cr.decided_by LEFT JOIN users c ON c.id=cr.created_by WHERE cr.project_id=? ORDER BY cr.id DESC', [$id])],
      'log' => \Modules\Crm\Services\ProjectLog::tab($pr, $this->request, $logWrite),
      'files' => $this->filesTab($pr) };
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
    $rq = feature_on('client_links') && class_exists(\Modules\Crm\Services\ClientRequests::class) ? \Modules\Crm\Services\ClientRequests::page($this->user(), ['project' => $id, 'recent' => true], 3) : null;
    return ['requests' => $rq, 'brief' => $brief, 'milestones' => $this->milestones($id), 'sec' => $sec, 'load' => $load, 'estTasks' => $estTasks, 'upcoming' => $upcoming]; }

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
