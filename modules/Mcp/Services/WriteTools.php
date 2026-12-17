<?php
namespace Modules\Mcp\Services;
use Core\{Audit, DB, HttpException, RateLimiter, Request, Response, ValidationException};
use Modules\Ai\Services\{Scope, Tools};
use Modules\Attendance\Controllers\TimeController;
use Modules\Crm\Controllers\JourneyController;
use Modules\Projects\Controllers\TaskController;
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS, ServiceCatalog as SC};

/**
 * Write tools of the MCP server. Each runs the same controller action (or service) as the web app, as the signed-in token's
 * user, so validation, record-level access, notifications, audit and limits (manual time approval, closed weeks, task
 * dependencies) are exactly those of the browser. Deletes, payroll, HR records, settings and user management are not offered.
 * Every call: permission check, per-user limit (PER_HOUR), an mcp.write audit row with source "mcp", links to the record.
 */
final class WriteTools {
  public const PER_HOUR = 60;
  private const NOTE_TYPES = ['note', 'call', 'email', 'discussion', 'requirement', 'follow_up', 'other'];

  /** name => [title, description, properties, required, available fn(array $u): bool, destructive] */
  private static function defs(): array {
    $task = ['type' => 'string', 'description' => 'Task id (e.g. 42) or its exact title.'];
    $project = ['type' => 'string', 'description' => 'Project id, code or name.'];
    $date = static fn (string $d) => ['type' => 'string', 'description' => $d.' (YYYY-MM-DD).'];
    $edit = static fn (array $u) => Scope::can('projects.tasks.manage', $u) || Scope::can('projects.tasks.update_own', $u);
    return [
      'create_task' => ['Create task', 'Create a task in a project the user may add tasks to. Returns the task with its link.', ['project' => $project, 'title' => ['type' => 'string', 'maxLength' => 255], 'description' => ['type' => 'string', 'maxLength' => 20000], 'assignee' => ['type' => 'string', 'description' => 'Name or email of a project member, or "me".'], 'due_date' => $date('Due date'), 'start_date' => $date('Start date'), 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)], 'status' => ['type' => 'string', 'enum' => array_keys(PS::TASK_STATUSES)], 'estimated_hours' => ['type' => 'number', 'minimum' => 0], 'billable' => ['type' => 'boolean', 'description' => 'Default: billable unless the project is non-billable.']], ['project', 'title'], static fn (array $u) => Scope::can('projects.tasks.manage', $u), false],
      'update_task' => ['Update task', 'Change a task: status (anyone the task is assigned to), or assignee, due date, title, description, priority (people who manage the project\'s tasks). Only the fields given change; an empty due_date clears it.', ['task' => $task, 'status' => ['type' => 'string', 'enum' => array_keys(PS::TASK_STATUSES)], 'assignee' => ['type' => 'string', 'description' => 'Name or email of a project member, "me", or "none" to unassign.'], 'due_date' => $date('New due date, or empty to clear'), 'start_date' => $date('New start date, or empty to clear'), 'title' => ['type' => 'string', 'maxLength' => 255], 'description' => ['type' => 'string', 'maxLength' => 20000], 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)]], ['task'], $edit, true],
      'add_task_comment' => ['Comment on task', 'Add a comment to a task (notifies the assignee and creator).', ['task' => $task, 'body' => ['type' => 'string', 'maxLength' => 5000]], ['task', 'body'], $edit, false],
      'log_time' => ['Log time', 'Add a manual time entry for the current user (their own timesheet only). Give end_time or duration. Time over the monthly manual limit waits for approval; closed weeks and finalized payroll months are refused.', ['date' => $date('Day of the work, default today'), 'start_time' => ['type' => 'string', 'description' => 'HH:MM (24 h).'], 'end_time' => ['type' => 'string', 'description' => 'HH:MM (24 h).'], 'duration' => ['type' => 'string', 'description' => 'Instead of end_time: 1:30 or 1.5 (hours).'], 'project' => $project, 'task' => $task, 'description' => ['type' => 'string', 'maxLength' => 500], 'billable' => ['type' => 'boolean']], ['start_time'], static fn (array $u) => Scope::can('attendance.track', $u), false],
      'add_client_note' => ['Add client note', 'Add an entry to a client\'s journey (activity log): an internal note by default, or a call, email, discussion, requirement or follow-up.', ['client' => ['type' => 'string', 'description' => 'Client id, name or company.'], 'title' => ['type' => 'string', 'maxLength' => 190], 'body' => ['type' => 'string', 'maxLength' => 5000], 'type' => ['type' => 'string', 'enum' => self::NOTE_TYPES, 'description' => 'Default note (internal).'], 'occurred_at' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM, default now.'], 'follow_up_at' => ['type' => 'string', 'description' => 'Optional follow-up reminder, YYYY-MM-DD HH:MM.'], 'project' => ['type' => 'string', 'description' => 'Optional project of this client (id or name).']], ['client', 'title'], static fn (array $u) => Scope::can('crm.clients.view', $u) && Scope::can('crm.clients.manage', $u), false],
      'create_project_from_service' => ['Create project from service', 'Create a project for a client from the services catalogue ("<Client> – <Service>", the user as project manager). Skipped when that client already has an open project for the service.', ['service' => ['type' => 'string', 'description' => 'Service id or name.'], 'client' => ['type' => 'string', 'description' => 'Client id, name or company.']], ['service', 'client'], static fn (array $u) => Scope::can('projects.manage', $u) && Scope::can('crm.clients.view', $u) && feature_on('clients'), false],
    ]; }

  public static function exists(string $name): bool { return isset(self::defs()[$name]); }

  /** MCP tool definitions available to $u. */
  public static function forUser(array $u): array {
    $out = [];
    foreach (self::defs() as $name => [$title, $desc, $props, $req, $ok, $destructive]) {
      if (!$ok($u)) { continue; }
      $out[] = ['name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $req, 'additionalProperties' => false],
        'annotations' => ['title' => $title, 'readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => $name === 'update_task', 'openWorldHint' => false]]; }
    return $out; }

  /** Run a write tool. Returns [json text, is error]. */
  public static function run(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    if (!$d || !$d[4]($u)) { $r = ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    elseif (!RateLimiter::hit('mcp-write:'.$u['id'], self::PER_HOUR, 3600)) { $r = ['error' => 'Limit reached: AI apps may make '.self::PER_HOUR.' changes per hour for you. Try again later.']; }
    else {
      $m = 'w_'.$name;
      try { $r = self::$m($u, array_intersect_key($args, $d[2])); }
      catch (\DomainException $e) { $r = ['error' => $e->getMessage()]; }
      catch (\Throwable $e) { $ref = substr(bin2hex(random_bytes(4)), 0, 8); error_log("[$ref] MCP $name: ".$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); $r = ['error' => 'The change could not be completed (reference '.$ref.'). Check it in Niyanta before trying again.']; } }
    $ok = !isset($r['error']);
    [$type, $id] = $r['_entity'] ?? [null, null]; unset($r['_entity']);
    Audit::log('mcp.write', $type, $id, ['tool' => $name, 'source' => 'mcp', 'client' => mb_substr((string) ($u['mcp_client'] ?? ''), 0, 100), 'ok' => $ok] + ($ok ? [] : ['error' => mb_substr((string) $r['error'], 0, 300)]), (int) $u['id']);
    return [Tools::fit($r), !$ok]; }

  /* ---------- tools ---------- */

  private static function w_create_task(array $u, array $a): array {
    $p = self::project($u, $a['project'] ?? '');
    if (!PA::canManageTasks($u, (int) $p['id'])) { throw new \DomainException('You cannot add tasks to '.$p['name'].'.'); }
    $in = ['title' => self::s($a, 'title', 300), 'description' => self::s($a, 'description', 20100), 'status' => self::s($a, 'status') ?: 'todo', 'priority' => self::s($a, 'priority') ?: 'medium', 'assignee_id' => in_array(strtolower(self::s($a, 'assignee')), ['', 'none', 'nobody', 'unassigned'], true) ? '' : (string) self::member($u, (int) $p['id'], $a['assignee']),
      'milestone_id' => '', 'start_date' => self::s($a, 'start_date'), 'due_date' => self::s($a, 'due_date'), 'estimated_hours' => self::s($a, 'estimated_hours'), 'billable' => isset($a['billable']) ? self::flag($a['billable']) : ($p['billing_type'] !== 'non_billable' ? '1' : '0')];
    $r = self::call([TaskController::class, 'store'], [(int) $p['id']], $in);
    if (isset($r['error'])) { return $r; }
    $tid = (int) DB::value('SELECT id FROM tasks WHERE project_id=? AND created_by=? ORDER BY id DESC LIMIT 1', [(int) $p['id'], (int) $u['id']]);
    return ['ok' => true, 'message' => 'Task created in '.$p['name'].'.', 'task' => self::taskOut($tid), '_entity' => ['task', $tid]]; }

  private static function w_update_task(array $u, array $a): array {
    $t = self::task($u, $a['task'] ?? '');
    $id = (int) $t['id'];
    $fields = array_intersect_key($a, array_flip(['title', 'description', 'assignee', 'due_date', 'start_date', 'priority']));
    $status = isset($a['status']) ? self::s($a, 'status') : null;
    if ($status === null && !$fields) { throw new \DomainException('Nothing to change: give status, assignee, due_date, start_date, title, description or priority.'); }
    if ($fields && !PA::canManageTasks($u, (int) $t['project_id'])) { throw new \DomainException('You can change the status of tasks assigned to you and comment on them; editing '.implode(', ', array_keys($fields)).' needs permission to manage the tasks of this project.'); }
    $done = [];
    if ($status !== null && $status !== $t['status']) {
      $r = self::call([TaskController::class, 'status'], [$id], ['status' => $status]);
      if (isset($r['error'])) { return $r; }
      $done[] = 'status'; }
    if ($fields) {
      $cur = DB::first('SELECT title, description, status, priority, assignee_id, milestone_id, start_date, due_date, estimated_hours, billable FROM tasks WHERE id=?', [$id]);
      $in = array_map(static fn ($v) => $v === null ? '' : (string) $v, $cur);
      foreach (['title' => 300, 'description' => 20100, 'due_date' => 20, 'start_date' => 20, 'priority' => 20] as $k => $max) { if (array_key_exists($k, $fields)) { $in[$k] = self::s($a, $k, $max); } }
      if (array_key_exists('assignee', $fields)) { $in['assignee_id'] = in_array(strtolower(self::s($a, 'assignee')), ['', 'none', 'nobody', 'unassigned'], true) ? '' : (string) self::member($u, (int) $t['project_id'], $a['assignee']); }
      $r = self::call([TaskController::class, 'update'], [$id], $in);
      if (isset($r['error'])) { return $r + ($done ? ['note' => 'The status was already changed.'] : []); }
      array_push($done, ...array_keys($fields)); }
    return ['ok' => true, 'message' => $done ? 'Updated '.implode(', ', $done).'.' : 'No change: the task already had that status.', 'task' => self::taskOut($id), '_entity' => ['task', $id]]; }

  private static function w_add_task_comment(array $u, array $a): array {
    $t = self::task($u, $a['task'] ?? '');
    if (!PA::canEditTask($u, $t)) { throw new \DomainException('You can only comment on tasks assigned to you.'); }
    $r = self::call([TaskController::class, 'comment'], [(int) $t['id']], ['body' => self::s($a, 'body', 5100)]);
    if (isset($r['error'])) { return $r; }
    return ['ok' => true, 'message' => 'Comment added to "'.$t['title'].'".', 'url' => absolute_url('/tasks/'.$t['id'].'#comments'), '_entity' => ['task', (int) $t['id']]]; }

  private static function w_log_time(array $u, array $a): array {
    $task = isset($a['task']) && self::s($a, 'task') !== '' ? self::task($u, $a['task']) : null;
    $pid = $task ? (int) $task['project_id'] : (isset($a['project']) && self::s($a, 'project') !== '' ? (int) self::project($u, $a['project'])['id'] : 0);
    $date = self::s($a, 'date') ?: date('Y-m-d');
    $in = ['date' => $date, 'start_time' => self::s($a, 'start_time'), 'end_time' => self::s($a, 'end_time'), 'duration' => self::s($a, 'duration'), 'project_id' => $pid ? (string) $pid : '', 'task_id' => $task ? (string) $task['id'] : '', 'description' => self::s($a, 'description', 600), 'billable' => isset($a['billable']) ? self::flag($a['billable']) : '1'];
    $r = self::call([TimeController::class, 'storeEntry'], [], $in);
    if (isset($r['error'])) { return $r; }
    $e = DB::first("SELECT id, started_at, ended_at, duration_seconds, status FROM time_entries WHERE user_id=? AND source='manual' ORDER BY id DESC LIMIT 1", [(int) $u['id']]);
    return ['ok' => true, 'message' => $r['message'], 'entry' => $e ? ['id' => (int) $e['id'], 'start' => $e['started_at'], 'end' => $e['ended_at'], 'hours' => round($e['duration_seconds'] / 3600, 2), 'status' => $e['status'] === 'pending' ? 'waiting for approval' : 'counted'] : null, 'url' => absolute_url('/time/daily?date='.rawurlencode($date)), '_entity' => ['time_entry', $e ? (int) $e['id'] : null]]; }

  private static function w_add_client_note(array $u, array $a): array {
    $c = self::client($u, $a['client'] ?? '');
    $type = self::s($a, 'type') ?: 'note';
    if (!in_array($type, self::NOTE_TYPES, true)) { throw new \DomainException('type must be one of: '.implode(', ', self::NOTE_TYPES).'.'); }
    $pid = '';
    if (isset($a['project']) && self::s($a, 'project') !== '') {
      $q = self::s($a, 'project', 190);
      $pid = (string) (int) (ctype_digit($q) ? DB::value('SELECT id FROM projects WHERE id=? AND client_id=?', [(int) $q, (int) $c['id']]) : DB::value('SELECT id FROM projects WHERE client_id=? AND (name=? OR code=?) LIMIT 1', [(int) $c['id'], $q, $q]));
      if ($pid === '0') { throw new \DomainException('No project "'.$q.'" for '.$c['name'].'.'); } }
    $in = ['type' => $type, 'title' => self::s($a, 'title', 200), 'body' => self::s($a, 'body', 5100), 'occurred_at' => self::s($a, 'occurred_at') ?: date('Y-m-d H:i'), 'follow_up_at' => self::s($a, 'follow_up_at'), 'is_internal' => $type === 'note' ? '1' : '0', 'project_id' => $pid];
    $r = self::call([JourneyController::class, 'saveActivity'], [(int) $c['id']], $in);
    if (isset($r['error'])) { return $r; }
    $aid = (int) DB::value('SELECT MAX(id) FROM client_activities WHERE client_id=? AND user_id=?', [(int) $c['id'], (int) $u['id']]);
    return ['ok' => true, 'message' => 'Added to the journey of '.$c['name'].'.', 'activity_id' => $aid, 'url' => absolute_url('/clients/'.$c['id'].'#journey'), '_entity' => ['client', (int) $c['id']]]; }

  private static function w_create_project_from_service(array $u, array $a): array {
    $q = self::s($a, 'service', 120);
    $rows = DB::all("SELECT id, name FROM services WHERE status='active' AND (id=? OR name=? OR name LIKE ?) ORDER BY name LIMIT 6", [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q)]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['name'], $q) === 0));
    $s = $exact[0] ?? (count($rows) === 1 ? $rows[0] : null);
    if (!$s) { throw new \DomainException($rows ? 'More than one service matches "'.$q.'": '.implode(', ', array_map(static fn ($r) => $r['name'].' (#'.$r['id'].')', $rows)).'.' : 'No active service called "'.$q.'".'); }
    $c = self::client($u, $a['client'] ?? '');
    ['created' => $ids] = SC::bulkCreate([(int) $s['id']], [(int) $c['id']], (int) $u['id']);
    if (!$ids) {
      $open = DB::value('SELECT id FROM projects WHERE service_id=? AND client_id=? AND status IN '.SC::OPEN.' ORDER BY id DESC LIMIT 1', [(int) $s['id'], (int) $c['id']]);
      return ['error' => $open ? $c['name'].' already has an open '.$s['name'].' project.' : 'No project was created (the client is inactive).'] + ($open ? ['project' => absolute_url('/projects/'.(int) $open)] : []); }
    $p = DB::first('SELECT id, name, status FROM projects WHERE id=?', [$ids[0]]);
    return ['ok' => true, 'message' => 'Project created.', 'project' => ['id' => (int) $p['id'], 'name' => $p['name'], 'status' => $p['status'], 'url' => absolute_url('/projects/'.$p['id'])], '_entity' => ['project', (int) $p['id']]]; }

  /* ---------- helpers ---------- */

  /** A scalar argument as trimmed text (at most $max characters). */
  private static function s(array $a, string $k, int $max = 50): string { $v = $a[$k] ?? ''; return is_scalar($v) ? mb_substr(trim(is_bool($v) ? ($v ? '1' : '0') : (string) $v), 0, $max) : ''; }
  private static function flag(mixed $v): string { return in_array($v, [true, 1, '1', 'true', 'yes', 'on'], true) ? '1' : '0'; }

  /**
   * Run a web controller action in-process as the token's user (Auth::actAs was called by the endpoint), with $input as the
   * POST body and a JSON Accept header. Returns ['message' => ...] or ['error' => ...]. Flash messages and the request are restored.
   */
  private static function call(array $handler, array $params, array $input): array {
    $keep = [$_GET, $_POST, $_SERVER['HTTP_ACCEPT'] ?? null, $_SERVER['REQUEST_METHOD'] ?? 'GET'];
    if (!isset($_SESSION) || !is_array($_SESSION)) { $_SESSION = []; }
    $flash = $_SESSION['_flash_next'] ?? [];
    [$_GET, $_POST, $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD']] = [[], $input, 'application/json', 'POST'];
    $_SESSION['_flash_next'] = [];
    try {
      $res = (new $handler[0](Request::capture()))->{$handler[1]}(...$params);
      $toast = $_SESSION['_flash_next']['toast'] ?? null;
      $json = $res instanceof Response && str_contains((string) ($res->headers()['Content-Type'] ?? ''), 'json') ? json_decode($res->body(), true) : null;
      if ($res instanceof Response && $res->status() >= 400) { return ['error' => self::plain((string) ($json['error'] ?? 'The request was refused ('.$res->status().').'))]; }
      if (is_array($toast) && ($toast['type'] ?? '') === 'error') { return ['error' => self::plain((string) $toast['msg'])]; }
      return ['message' => self::plain((string) ($json['message'] ?? $toast['msg'] ?? 'Done.'))]; }
    catch (ValidationException $e) { return ['error' => implode(' ', array_map('strval', $e->errors))]; }
    catch (HttpException $e) { return ['error' => $e->getMessage() ?: 'The request was refused.']; }
    finally {
      [$_GET, $_POST, $accept, $_SERVER['REQUEST_METHOD']] = $keep;
      if ($accept === null) { unset($_SERVER['HTTP_ACCEPT']); } else { $_SERVER['HTTP_ACCEPT'] = $accept; }
      $_SESSION['_flash_next'] = $flash;
      Request::capture(); } }

  private static function plain(string $s): string { return trim(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')); }

  /** A visible project by id, code or name. */
  private static function project(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the project (id, code or name).'); }
    $p = []; $w = Scope::where(Scope::projectIds($u), 'p.id', $p);
    $rows = DB::all('SELECT p.id, p.name, p.code, p.status, p.billing_type FROM projects p WHERE (p.id=? OR p.code=? OR p.name LIKE ?)'.$w.' ORDER BY p.name LIKE ? DESC, p.name LIMIT 8', [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q), ...$p, $q]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp((string) $r['code'], $q) === 0 || strcasecmp($r['name'], $q) === 0));
    if (count($exact) === 1 || (!$exact && count($rows) === 1)) { return $exact[0] ?? $rows[0]; }
    throw new \DomainException($rows ? 'More than one project matches "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.$r['name'], $rows)).'.' : 'No project "'.$q.'" among the projects you can see.'); }

  /** A task in a visible project by id or exact title. */
  private static function task(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 255) : '';
    if ($q === '') { throw new \DomainException('Name the task (id or exact title).'); }
    $p = []; $w = Scope::where(Scope::projectIds($u), 't.project_id', $p);
    $rows = DB::all('SELECT t.id, t.project_id, t.parent_id, t.title, t.status, t.assignee_id, t.created_by, p.name AS project FROM tasks t JOIN projects p ON p.id=t.project_id WHERE '.(ctype_digit($q) ? 't.id=?' : 't.title=?').$w.' ORDER BY t.id DESC LIMIT 6', [ctype_digit($q) ? (int) $q : $q, ...$p]);
    if (count($rows) === 1) { return $rows[0]; }
    throw new \DomainException($rows ? 'More than one task is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' in '.$r['project'], $rows)).'.' : 'No task "'.$q.'" in the projects you can see.'); }

  /** A visible client by id, name or company. */
  private static function client(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the client (id, name or company).'); }
    $p = []; $w = Scope::where(Scope::clientIds($u), 'c.id', $p);
    $rows = DB::all('SELECT c.id, c.name, c.company FROM clients c WHERE (c.id=? OR c.name LIKE ? OR c.company LIKE ?)'.$w.' ORDER BY c.name LIMIT 8', [ctype_digit($q) ? (int) $q : 0, DB::like($q), DB::like($q), ...$p]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['name'], $q) === 0 || strcasecmp((string) $r['company'], $q) === 0));
    if (count($exact) === 1 || (!$exact && count($rows) === 1)) { return $exact[0] ?? $rows[0]; }
    throw new \DomainException($rows ? 'More than one client matches "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.$r['name'].($r['company'] ? ' ('.$r['company'].')' : ''), $rows)).'.' : 'No client "'.$q.'" among the clients you can see.'); }

  /** A member of the project's team ("me", email or name). */
  private static function member(array $u, int $pid, mixed $ref): int {
    $q = is_scalar($ref) ? strtolower(trim((string) $ref)) : '';
    $team = PS::team($pid);
    if (in_array($q, ['me', 'myself', 'i'], true)) { $q = (string) $u['id']; }
    if (ctype_digit($q) && isset($team[(int) $q])) { return (int) $q; }
    $emails = $team ? DB::pairs('SELECT id, LOWER(email) FROM users WHERE id IN '.DB::in(array_keys($team)), array_keys($team)) : [];
    $hits = array_keys(array_filter($team, static fn ($n, $id) => strtolower($n) === $q || ($emails[$id] ?? '') === $q, ARRAY_FILTER_USE_BOTH));
    if (!$hits && $q !== '') { $hits = array_keys(array_filter($team, static fn ($n) => str_starts_with(strtolower($n), $q) || str_contains(strtolower($n), ' '.$q))); }
    if (count($hits) === 1) { return (int) $hits[0]; }
    throw new \DomainException(($hits ? 'More than one project member matches "'.$q.'"' : 'No project member "'.$q.'"').'. Team: '.(implode(', ', $team) ?: 'nobody yet').'.'); }

  private static function taskOut(int $id): array {
    $t = DB::first('SELECT t.id, t.title, t.status, t.priority, t.due_date, p.name AS project, a.name AS assignee FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN users a ON a.id=t.assignee_id WHERE t.id=?', [$id]) ?? ['id' => $id];
    return $t + ['url' => absolute_url('/tasks/'.$id)]; } }
