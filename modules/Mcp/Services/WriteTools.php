<?php
namespace Modules\Mcp\Services;
use Core\{Audit, DB, HttpException, Notify, RateLimiter, ValidationException, Validator};
use Modules\Ai\Services\{Scope, Tools};
use Modules\Attendance\Services\TimeService;
use Modules\Crm\Services\Journey;
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS, ProjectWrite as PW, ReadyTasks, ServiceCatalog as SC, TaskWrite as TW};

/**
 * Write tools of the MCP server. Each calls the same service code as the web app (TaskWrite, ProjectWrite, ServiceCatalog,
 * TimeService::addManual, Journey), as the signed-in token's user, so validation, record-level access, notifications, audit and limits
 * (manual time approval, closed weeks, task dependencies) are exactly those of the browser, and the saved record's id comes back from the
 * call itself. Deletes, payroll, HR records, settings and user management are not offered.
 * Every call: permission check, per-user limit (Mcp::perHour), an mcp.write audit row with source "mcp", links to the record.
 */
final class WriteTools {
  public const MAX_BULK = 100;
  private const NOTE_TYPES = ['note', 'call', 'email', 'discussion', 'requirement', 'follow_up', 'other'];

  /** name => [title, description, properties, required, available fn(array $u): bool, destructive] */
  private static function defs(): array {
    $task = ['type' => 'string', 'description' => 'Task id (e.g. 42) or its exact title.'];
    $project = ['type' => 'string', 'description' => 'Project id, code or name.'];
    $date = static fn (string $d) => ['type' => 'string', 'description' => $d.' (YYYY-MM-DD).'];
    $refs = static fn (string $d) => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 30, 'description' => $d];
    $more = ['type' => 'string', 'maxLength' => 10000, 'description' => 'Text to add below the current description (keeps what is there).'];
    $edit = static fn (array $u) => Scope::can('projects.tasks.manage', $u) || Scope::can('projects.tasks.update_own', $u);
    $pm = static fn (array $u) => Scope::can('projects.manage', $u) && feature_on('projects');
    $price = ['type' => ['number', 'null'], 'minimum' => 0, 'description' => 'Optional default price, for reference only: it does not flow into quotations or invoices. null clears it.'];
    $ms = ['type' => 'string', 'description' => 'Milestone of the project (id or exact title).'];
    $svc = ['name' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => 'string', 'maxLength' => 5000], 'default_price' => $price, 'color' => ['type' => 'string', 'enum' => PS::COLORS],
      'tasks' => ['type' => 'array', 'maxItems' => ReadyTasks::MAX, 'description' => 'Ready task list, in order: every new project of the service starts with these tasks. Replaces the whole list; [] removes it.', 'items' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'maxLength' => 255], 'details' => ['type' => 'string', 'maxLength' => 5000], 'person' => ['type' => 'string', 'description' => 'Name or email.'], 'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ReadyTasks::MAX_DAYS, 'description' => 'Working days (default 1).'], 'hours' => ['type' => 'number', 'minimum' => 0], 'after_previous' => ['type' => 'boolean', 'description' => 'true (default): starts after the tasks above. false: at the same time as the one above.']], 'required' => ['title'], 'additionalProperties' => false]]];
    return [
      'create_task' => ['Create task', 'Create a task in a project the user may add tasks to. Returns the task with its link.', ['project' => $project, 'title' => ['type' => 'string', 'maxLength' => 255], 'description' => ['type' => 'string', 'maxLength' => 20000], 'assignee' => ['type' => 'string', 'description' => 'Name or email of a project member, or "me".'], 'due_date' => $date('Due date'), 'start_date' => $date('Start date'), 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)], 'status' => ['type' => 'string', 'enum' => array_keys(PS::TASK_STATUSES)], 'estimated_hours' => ['type' => 'number', 'minimum' => 0], 'billable' => ['type' => 'boolean', 'description' => 'Default: billable unless the project is non-billable.'], 'milestone' => $ms], ['project', 'title'], static fn (array $u) => Scope::can('projects.tasks.manage', $u), false],
      'update_task' => ['Update task', 'Change a task: status (anyone the task is assigned to), or assignee, dates, title, description, priority, milestone, estimate, billable (people who manage the project\'s tasks). Status todo or in_progress opens a finished task again. Only the fields given change; an empty value clears dates, milestone and estimate.', ['task' => $task, 'status' => ['type' => 'string', 'enum' => array_keys(PS::TASK_STATUSES)], 'assignee' => ['type' => 'string', 'description' => 'Name or email of a project member, "me", or "none" to unassign.'], 'due_date' => $date('New due date, or empty to clear'), 'start_date' => $date('New start date, or empty to clear'), 'title' => ['type' => 'string', 'maxLength' => 255], 'description' => ['type' => 'string', 'maxLength' => 20000, 'description' => 'Replaces the whole description.'], 'add_to_description' => $more, 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)], 'milestone' => ['type' => 'string', 'description' => 'Milestone of the project (id or exact title), or "none".'], 'estimated_hours' => ['type' => ['number', 'null'], 'minimum' => 0], 'billable' => ['type' => 'boolean']], ['task'], $edit, true],
      'add_task_comment' => ['Comment on task', 'Add a comment to a task (notifies the assignee and creator).', ['task' => $task, 'body' => ['type' => 'string', 'maxLength' => 5000]], ['task', 'body'], $edit, false],
      'log_time' => ['Log time', 'Add a manual time entry for the current user (their own timesheet only). Give end_time or duration. Time over the monthly manual limit waits for approval; closed weeks and finalized payroll months are refused.', ['date' => $date('Day of the work, default today'), 'start_time' => ['type' => 'string', 'description' => 'HH:MM (24 h).'], 'end_time' => ['type' => 'string', 'description' => 'HH:MM (24 h).'], 'duration' => ['type' => 'string', 'description' => 'Instead of end_time: 1:30 or 1.5 (hours).'], 'project' => $project, 'task' => $task, 'description' => ['type' => 'string', 'maxLength' => 500], 'billable' => ['type' => 'boolean']], ['start_time'], static fn (array $u) => Scope::can('attendance.track', $u), false],
      'add_client_note' => ['Add client note', 'Add an entry to a client\'s journey (activity log): an internal note by default, or a call, email, discussion, requirement or follow-up.', ['client' => ['type' => 'string', 'description' => 'Client id, name or company.'], 'title' => ['type' => 'string', 'maxLength' => 190], 'body' => ['type' => 'string', 'maxLength' => 5000], 'type' => ['type' => 'string', 'enum' => self::NOTE_TYPES, 'description' => 'Default note (internal).'], 'occurred_at' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM, default now.'], 'follow_up_at' => ['type' => 'string', 'description' => 'Optional follow-up reminder, YYYY-MM-DD HH:MM.'], 'project' => ['type' => 'string', 'description' => 'Optional project of this client (id or name).']], ['client', 'title'], static fn (array $u) => Scope::can('crm.clients.view', $u) && Scope::can('crm.clients.manage', $u), false],
      'create_project_from_service' => ['Create project from service', 'Create a project for a client from the services catalogue ("<Client> – <Service>", the user as project manager). Skipped when that client already has an open project linked to the service. The ready tasks of the service are created too.', ['service' => ['type' => 'string', 'description' => 'Service id or name.'], 'client' => ['type' => 'string', 'description' => 'Client id, name or company.'], 'ready_tasks' => ['type' => 'boolean', 'description' => 'false: without the ready tasks.']], ['service', 'client'], static fn (array $u) => Scope::can('projects.manage', $u) && Scope::can('crm.clients.view', $u) && feature_on('clients'), false],
      'create_service' => ['Create service', 'Add a service to the catalogue (e.g. SEO). Names are unique ignoring case: an existing name is refused with its service id. Check list_services first.', $svc, ['name'], $pm, false],
      'update_service' => ['Update service', 'Change a service: name, description, default price, colour, ready task list, or archive / restore it (status). Only the fields given change.', ['service' => ['type' => 'string', 'description' => 'Service id or exact name.']] + $svc + ['status' => ['type' => 'string', 'enum' => array_keys(SC::STATUSES)]], ['service'], $pm, true],
      'update_project' => ['Update project', 'Change a project the user may edit (people who manage projects): name, client, status, dates, manager, team, priority, description, scope, deliverables, estimate, billing, and linked services. Only the fields given change. The first service is the main one. Never creates projects. For several projects or people at once use assign_people.', ['project' => $project, 'name' => ['type' => 'string', 'maxLength' => 190], 'status' => ['type' => 'string', 'enum' => array_keys(PS::STATUSES)], 'client' => ['type' => 'string', 'description' => 'Client id, name or company, or "none" for internal work.'], 'start_date' => $date('New start date, or empty to clear'), 'deadline' => $date('New deadline, or empty to clear'), 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)], 'description' => ['type' => 'string', 'maxLength' => 20000, 'description' => 'Replaces the whole description.'], 'add_to_description' => $more, 'scope' => ['type' => 'string', 'maxLength' => 20000, 'description' => 'Replaces the whole scope.'], 'deliverables' => ['type' => 'string', 'maxLength' => 20000, 'description' => 'Replaces the deliverables, one per line.'], 'estimated_hours' => ['type' => ['number', 'null'], 'minimum' => 0], 'billing_type' => ['type' => 'string', 'enum' => array_keys(PS::BILLING)], 'budget' => ['type' => ['number', 'null'], 'minimum' => 0], 'hourly_rate' => ['type' => ['number', 'null'], 'minimum' => 0], 'manager' => ['type' => 'string', 'description' => 'Name, email or id of the project manager, or "none".'], 'team' => $refs('The complete member list (names, emails or ids); replaces the current team. [] removes everyone.'), 'add_team' => $refs('People to add to the team; the others stay.'), 'remove_team' => $refs('People to take off the team.'), 'services' => $refs('The complete list of services (ids or names), main first; replaces the current ones. [] unlinks all.'), 'add_services' => $refs('Services (ids or names) to link.'), 'remove_services' => $refs('Services (ids or names) to unlink.')], ['project'], $pm, true],
      'link_services_bulk' => ['Link services to projects', 'Link services to many projects at once. mode add (default) keeps the current services, replace sets exactly service_ids. With confirm false (default) nothing is saved: the answer previews, per project, the current and resulting services, whether it changes and any error. Call again with confirm true to apply; the answer then gives ok or error per project. Every change is audited; project managers are told unless notify is false.', ['project_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::MAX_BULK], 'service_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 30], 'mode' => ['type' => 'string', 'enum' => ['add', 'replace']], 'confirm' => ['type' => 'boolean', 'description' => 'Default false: preview only.'], 'notify' => ['type' => 'boolean', 'description' => 'Default true. false (no notifications) only for people who manage projects.']], ['project_ids', 'service_ids'], $pm, true],
    ]; }

  public static function exists(string $name): bool { return isset(self::defs()[$name]); }

  /** MCP tool definitions available to $u. */
  public static function forUser(array $u): array {
    $out = [];
    foreach (self::defs() as $name => [$title, $desc, $props, $req, $ok, $destructive]) {
      if (!$ok($u)) { continue; }
      $out[] = ['name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $req, 'additionalProperties' => false],
        'annotations' => ['title' => $title, 'readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => in_array($name, ['update_task', 'update_service', 'update_project', 'link_services_bulk'], true), 'openWorldHint' => false]]; }
    return $out; }

  /** Run a write tool. Returns [json text, is error]. */
  public static function run(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    if (!$d || !$d[4]($u)) { $r = ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    elseif (!RateLimiter::hit('mcp-write:'.$u['id'], Mcp::perHour(), 3600)) { $r = ['error' => 'Limit reached: AI apps may make '.Mcp::perHour().' changes per hour for you. Try again later.']; }
    else { $r = self::exec($u, $name, $args); }
    $ok = !isset($r['error']);
    [$type, $id] = $r['_entity'] ?? [null, null]; unset($r['_entity'], $r['_unexpected']);
    Audit::log('mcp.write', $type, $id, ['tool' => $name, 'source' => 'mcp', 'client' => mb_substr((string) ($u['mcp_client'] ?? ''), 0, 100), 'ok' => $ok] + ($ok ? [] : ['error' => mb_substr((string) $r['error'], 0, 300)]), (int) $u['id']);
    return [Tools::fit($r, $name === 'link_services_bulk' ? 30000 : Tools::MAX_JSON), !$ok]; }

  /** The change itself with its permission check, without limit and audit (also used by Goraiya, Modules\Ai\Services\Actions). '_entity' => [type, id] names the record. */
  public static function exec(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    if (!$d || !$d[4]($u)) { return ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    $m = 'w_'.$name;
    try { return self::$m($u, array_intersect_key($args, $d[2])); }
    catch (ValidationException $e) { return ['error' => implode(' ', array_map('strval', $e->errors))]; }
    catch (\Core\AlreadyDone $e) { return ['ok' => true, 'already_done' => $e->getMessage()]; }
    catch (\DomainException $e) { return ['error' => $e->getMessage()]; }
    catch (HttpException $e) { return ['error' => $e->getMessage() ?: 'The request was refused.']; }
    /* _unexpected: part of it may be saved already, so the chat offers no retry */
    catch (\Throwable $e) { $ref = substr(bin2hex(random_bytes(4)), 0, 8); error_log("[$ref] MCP $name: ".$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); return ['error' => 'The change could not be completed (reference '.$ref.'). Check it in Niyanta before trying again.', '_unexpected' => true]; } }

  /* ---------- tasks, time, client notes ---------- */

  private static function w_create_task(array $u, array $a): array {
    $p = self::project($u, $a['project'] ?? '');
    if (!PA::canManageTasks($u, (int) $p['id'])) { throw new \DomainException('You cannot add tasks to '.$p['name'].'.'); }
    $in = ['title' => self::s($a, 'title', 300), 'description' => self::s($a, 'description', 20100), 'status' => self::s($a, 'status') ?: 'todo', 'priority' => self::s($a, 'priority') ?: 'medium', 'assignee_id' => self::none(self::s($a, 'assignee')) ? '' : (string) self::member($u, (int) $p['id'], $a['assignee']),
      'milestone_id' => self::milestone((int) $p['id'], $a['milestone'] ?? ''), 'start_date' => self::s($a, 'start_date'), 'due_date' => self::s($a, 'due_date'), 'estimated_hours' => self::s($a, 'estimated_hours'), 'billable' => isset($a['billable']) ? self::flag($a['billable']) : ($p['billing_type'] !== 'non_billable' ? '1' : '0')];
    $tid = TW::create((int) $p['id'], $in, (int) $u['id']);
    return ['ok' => true, 'message' => 'Task created in '.$p['name'].'.', 'task' => self::taskOut($tid), '_entity' => ['task', $tid]]; }

  private static function w_update_task(array $u, array $a): array {
    $t = TW::find((int) self::task($u, $a['task'] ?? '')['id']);
    $id = (int) $t['id'];
    $a = self::append($a, $t['description']);
    $fields = array_intersect_key($a, array_flip(['title', 'description', 'assignee', 'due_date', 'start_date', 'priority', 'milestone', 'estimated_hours', 'billable']));
    $status = isset($a['status']) ? self::s($a, 'status') : null;
    if ($status === null && !$fields) { throw new \DomainException('Nothing to change: give status, assignee, due_date, start_date, title, description, priority, milestone, estimated_hours or billable.'); }
    if ($fields && !PA::canManageTasks($u, (int) $t['project_id'])) { throw new \DomainException('You can change the status of tasks assigned to you and comment on them; editing '.implode(', ', array_keys($fields)).' needs permission to manage the tasks of this project.'); }
    $done = [];
    if ($status !== null && $status !== $t['status']) {
      $parent = $t['parent_id'] ? DB::first('SELECT id, project_id, assignee_id FROM tasks WHERE id=?', [(int) $t['parent_id']]) : null;
      if (!PA::canEditTask($u, $t) && !($parent && PA::canEditTask($u, $parent))) { throw new \DomainException('You can only update tasks assigned to you.'); }
      if ($err = TW::status($t, $status, (int) $u['id'])) { return ['error' => $err]; }
      $done[] = 'status'; $t = TW::find($id); }
    if ($fields) {
      $in = TW::input($t);
      foreach (['title' => 300, 'description' => 20100, 'due_date' => 20, 'start_date' => 20, 'priority' => 20, 'estimated_hours' => 20] as $k => $max) { if (array_key_exists($k, $fields)) { $in[$k] = self::s($a, $k, $max); } }
      if (array_key_exists('assignee', $fields)) { $in['assignee_id'] = self::none(self::s($a, 'assignee')) ? '' : (string) self::member($u, (int) $t['project_id'], $a['assignee']); }
      if (array_key_exists('milestone', $fields)) { $in['milestone_id'] = self::milestone((int) $t['project_id'], $a['milestone']); }
      if (array_key_exists('billable', $fields)) { $in['billable'] = self::flag($a['billable']); }
      try { $err = TW::update($t, $in, (int) $u['id']); }
      catch (ValidationException $e) { return ['error' => implode(' ', array_map('strval', $e->errors))] + ($done ? ['note' => 'The status was already changed.'] : []); }
      if ($err) { return ['error' => $err] + ($done ? ['note' => 'The status was already changed.'] : []); }
      array_push($done, ...array_keys($fields)); }
    return ['ok' => true, 'message' => $done ? 'Updated '.implode(', ', $done).'.' : 'No change: the task already had that status.', 'task' => self::taskOut($id), '_entity' => ['task', $id]]; }

  private static function w_add_task_comment(array $u, array $a): array {
    $t = TW::find((int) self::task($u, $a['task'] ?? '')['id']);
    if (!PA::canEditTask($u, $t)) { throw new \DomainException('You can only comment on tasks assigned to you.'); }
    $cid = TW::comment($t, self::s($a, 'body', 5100), $u);
    return ['ok' => true, 'message' => 'Comment added to "'.$t['title'].'".', 'comment_id' => $cid, 'url' => absolute_url('/tasks/'.$t['id'].'#comments'), '_entity' => ['task', (int) $t['id']]]; }

  private static function w_log_time(array $u, array $a): array {
    $task = isset($a['task']) && self::s($a, 'task') !== '' ? self::task($u, $a['task']) : null;
    $pid = $task ? (int) $task['project_id'] : (isset($a['project']) && self::s($a, 'project') !== '' ? (int) self::project($u, $a['project'])['id'] : 0);
    $date = self::s($a, 'date') ?: date('Y-m-d');
    $d = Validator::make(['date' => $date, 'start_time' => self::s($a, 'start_time'), 'end_time' => self::s($a, 'end_time'), 'duration' => self::s($a, 'duration'), 'project_id' => $pid ? (string) $pid : '', 'task_id' => $task ? (string) $task['id'] : '', 'description' => self::s($a, 'description', 600), 'billable' => isset($a['billable']) ? self::flag($a['billable']) : '1'], TimeService::entryRules());
    $r = TimeService::addManual($u, $u, $d); /* own timesheet only: ManualTime limit and approval apply */
    $e = DB::first('SELECT te.id, te.started_at, te.ended_at, te.duration_seconds, te.status, te.billable, p.name AS project, t.title AS task FROM time_entries te LEFT JOIN projects p ON p.id=te.project_id LEFT JOIN tasks t ON t.id=te.task_id WHERE te.id=?', [$r['id']]);
    return ['ok' => true, 'message' => $r['message'], 'entry' => ['id' => (int) $e['id'], 'start' => $e['started_at'], 'end' => $e['ended_at'], 'hours' => round($e['duration_seconds'] / 3600, 2), 'project' => $e['project'], 'task' => $e['task'], 'billable' => (bool) $e['billable'], 'status' => $e['status'] === 'pending' ? 'waiting for approval' : 'counted'], 'url' => absolute_url('/time/daily?date='.rawurlencode($date)), '_entity' => ['time_entry', (int) $e['id']]]; }

  private static function w_add_client_note(array $u, array $a): array {
    $c = self::client($u, $a['client'] ?? '');
    $type = self::s($a, 'type') ?: 'note';
    if (!in_array($type, self::NOTE_TYPES, true)) { throw new \DomainException('type must be one of: '.implode(', ', self::NOTE_TYPES).'.'); }
    $pid = '';
    if (isset($a['project']) && self::s($a, 'project') !== '') {
      $q = self::s($a, 'project', 190);
      [$w, $x] = PA::clientScope($u, 'id');
      $pid = (string) (int) DB::value('SELECT id FROM projects WHERE client_id=? AND '.(ctype_digit($q) ? 'id=?' : '(name=? OR code=?)')." AND $w LIMIT 1", [(int) $c['id'], ...(ctype_digit($q) ? [(int) $q] : [$q, $q]), ...$x]);
      if ($pid === '0') { throw new \DomainException('No project "'.$q.'" for '.$c['name'].'.'); } }
    $d = Journey::data((int) $c['id'], ['type' => $type, 'title' => self::s($a, 'title', 200), 'body' => self::s($a, 'body', 5100), 'occurred_at' => self::s($a, 'occurred_at') ?: date('Y-m-d H:i'), 'follow_up_at' => self::s($a, 'follow_up_at'), 'is_internal' => $type === 'note' ? '1' : '0', 'project_id' => $pid]);
    $aid = Journey::save((int) $c['id'], null, $d, (int) $u['id']);
    return ['ok' => true, 'message' => 'Added to the journey of '.$c['name'].'.', 'activity_id' => $aid, 'project' => $pid === '' ? null : DB::value('SELECT name FROM projects WHERE id=?', [(int) $pid]), 'url' => absolute_url('/clients/'.$c['id'].'#journey'), '_entity' => ['client', (int) $c['id']]]; }

  /* ---------- services and projects ---------- */

  private static function w_create_project_from_service(array $u, array $a): array {
    $s = self::service($a['service'] ?? '', true);
    $c = self::client($u, $a['client'] ?? '');
    ['created' => $ids] = SC::bulkCreate([(int) $s['id']], [(int) $c['id']], (int) $u['id'], ActionTools::flag($a['ready_tasks'] ?? true) === '1');
    if (!$ids) {
      $open = DB::value('SELECT p.id FROM project_service_links l JOIN projects p ON p.id=l.project_id WHERE l.service_id=? AND p.client_id=? AND p.status IN '.SC::OPEN.' ORDER BY p.id DESC LIMIT 1', [(int) $s['id'], (int) $c['id']]);
      return ['error' => $open ? $c['name'].' already has an open '.$s['name'].' project.' : 'No project was created (the client is inactive).'] + ($open && PA::canSee($u, (int) $open) ? ['project' => absolute_url('/projects/'.(int) $open)] : []); }
    return ['ok' => true, 'message' => 'Project created.', 'project' => self::projectOut($ids[0]) + ['tasks' => (int) DB::value('SELECT COUNT(*) FROM tasks WHERE project_id=?', [$ids[0]])], '_entity' => ['project', $ids[0]]]; }

  private static function w_create_service(array $u, array $a): array {
    $id = SC::save(null, ['name' => self::s($a, 'name', 130), 'description' => self::s($a, 'description', 5100), 'price' => self::price($a), 'color' => self::s($a, 'color') ?: PS::COLORS[0]] + self::readyTasks($u, $a), (int) $u['id']);
    return ['ok' => true, 'message' => 'Service created.', 'service' => self::serviceOut($id), '_entity' => ['service', $id]]; }

  private static function w_update_service(array $u, array $a): array {
    $s = DB::find('services', (int) self::service($a['service'] ?? '')['id']);
    $given = array_keys(array_intersect_key($a, array_flip(['name', 'description', 'default_price', 'color', 'tasks', 'status'])));
    if (!$given) { throw new \DomainException('Nothing to change: give name, description, default_price, color, tasks or status.'); }
    $in = ['name' => $s['name'], 'description' => (string) $s['description'], 'price' => (string) $s['price'], 'color' => $s['color']] + self::readyTasks($u, $a);
    foreach (['name' => 130, 'description' => 5100, 'color' => 20] as $k => $max) { if (array_key_exists($k, $a)) { $in[$k] = self::s($a, $k, $max); } }
    if (array_key_exists('default_price', $a)) { $in['price'] = self::price($a); }
    if (array_diff($given, ['status'])) { SC::save($s, $in, (int) $u['id']); }
    if (in_array('status', $given, true)) { SC::setStatus($s, self::s($a, 'status')); }
    return ['ok' => true, 'message' => 'Service updated ('.implode(', ', $given).').', 'service' => self::serviceOut((int) $s['id']), '_entity' => ['service', (int) $s['id']]]; }

  /** The tasks argument of a service as form rows (ReadyTasks::valid): ['tasks' => rows], or [] when it was not given. */
  private static function readyTasks(array $u, array $a): array {
    if (!isset($a['tasks'])) { return []; }
    if (!is_array($a['tasks'])) { throw new \DomainException('tasks must be a list of tasks with a title.'); }
    $who = []; $id = static function (string $p) use ($u, &$who): string { return $who[$p] ??= (string) ActionTools::person($u, $p)['id']; };
    return ['tasks' => array_map(static function ($t) use ($id): array {
      $t = is_array($t) ? $t : ['title' => $t]; $p = self::s($t, 'person', 190);
      if (self::s($t, 'title', 300) === '') { throw new \DomainException('Every task needs a title.'); }
      return ['title' => self::s($t, 'title', 300), 'description' => self::s($t, 'details', 5100), 'assignee_id' => self::none($p) ? '' : $id($p), 'days' => self::s($t, 'days'), 'hours' => self::s($t, 'hours'), 'after' => ActionTools::flag($t['after_previous'] ?? true)]; }, array_values($a['tasks']))]; }

  private static function w_update_project(array $u, array $a): array {
    $pid = (int) self::project($u, $a['project'] ?? '')['id'];
    $row = DB::find('projects', $pid);
    if (!PA::canManageProject($u, $pid)) { throw new \DomainException('You cannot edit '.$row['name'].': it needs permission to manage projects.'); }
    $a = self::append($a, $row['description']);
    $given = array_keys(array_diff_key($a, ['project' => 1]));
    if (!$given) { throw new \DomainException('Nothing to change: give name, client, status, start_date, deadline, priority, description, scope, deliverables, estimated_hours, billing_type, budget, hourly_rate, manager, team, add_team, remove_team, services, add_services or remove_services.'); }
    $in = PW::input($row);
    foreach (['name' => 200, 'status' => 20, 'deadline' => 20, 'priority' => 20, 'description' => 20100, 'scope' => 20100, 'deliverables' => 20100, 'start_date' => 20, 'estimated_hours' => 20, 'billing_type' => 20, 'budget' => 30, 'hourly_rate' => 30] as $k => $max) { if (array_key_exists($k, $a)) { $in[$k] = self::s($a, $k, $max); } }
    if (array_key_exists('client', $a)) { $in['client_id'] = self::none(self::s($a, 'client', 190)) ? '' : (string) ActionTools::anyClient($a['client'])['id']; }
    if (array_key_exists('manager', $a)) { $in['manager_id'] = self::none(self::s($a, 'manager')) ? '' : (string) ActionTools::projectManager($u, $a['manager'])['id']; }
    $ids = static fn (string $k): array => array_map(static fn ($x) => (int) ActionTools::person($u, $x)['id'], self::list($a[$k] ?? [], 200));
    if (array_key_exists('team', $a)) { $in['members'] = $ids('team'); }
    $in['members'] = array_values(array_unique(array_diff([...$in['members'], ...$ids('add_team')], $ids('remove_team'))));
    $sids = array_map('intval', $in['service_ids']);
    if (array_key_exists('services', $a)) { $sids = self::serviceIds($a['services']); }
    if (array_key_exists('add_services', $a)) { $sids = [...$sids, ...self::serviceIds($a['add_services'])]; }
    if (array_key_exists('remove_services', $a)) { $sids = array_diff($sids, self::serviceIds($a['remove_services'])); }
    $in['service_ids'] = array_values(array_unique($sids));
    $changed = PW::update($row, $in, (int) $u['id']);
    return ['ok' => true, 'message' => $changed ? 'Updated '.implode(', ', $changed).'.' : 'No change: the project already had these values.', 'project' => self::projectOut($pid), '_entity' => ['project', $pid]]; }

  private static function w_link_services_bulk(array $u, array $a): array {
    $pids = array_values(array_unique(array_filter(array_map('intval', array_filter((array) ($a['project_ids'] ?? []), 'is_scalar')))));
    $sids = array_values(array_unique(array_filter(array_map('intval', array_filter((array) ($a['service_ids'] ?? []), 'is_scalar')))));
    $mode = self::s($a, 'mode') ?: 'add';
    $confirm = self::flag($a['confirm'] ?? false) === '1';
    $notify = !array_key_exists('notify', $a) || self::flag($a['notify']) === '1';
    if (!$pids) { throw new \DomainException('Give project_ids (at most '.self::MAX_BULK.').'); }
    if (count($pids) > self::MAX_BULK) { throw new \DomainException('At most '.self::MAX_BULK.' projects per call.'); }
    if (!in_array($mode, ['add', 'replace'], true)) { throw new \DomainException('mode must be add or replace.'); }
    if (!$sids && $mode === 'add') { throw new \DomainException('Give service_ids to add.'); }
    if (!$notify && !Scope::isSuper($u) && !Scope::can('projects.manage', $u)) { throw new \DomainException('Only people who manage projects may switch notifications off.'); }
    $names = $sids ? DB::pairs('SELECT id, name FROM services WHERE id IN '.DB::in($sids), $sids) : [];
    if ($miss = array_diff($sids, array_keys($names))) { throw new \DomainException('No service with id '.implode(', ', $miss).'. See list_services.'); }
    $rows = array_column(DB::all('SELECT id, name, service_id, manager_id FROM projects WHERE id IN '.DB::in($pids), $pids), null, 'id');
    $linked = SC::linked(array_keys($rows));
    foreach ($linked as $l) { foreach ($l as $s) { $names[$s['id']] = $s['name']; } }
    $named = static fn (array $ids) => array_map(static fn ($i) => ['id' => $i, 'name' => $names[$i] ?? '#'.$i], array_values($ids));
    $out = []; $n = ['changes' => 0, 'saved' => 0, 'unchanged' => 0, 'errors' => 0];
    $apply = static function () use ($u, $pids, $rows, $linked, $sids, $mode, $confirm, $named, &$out, &$n): void {
      foreach ($pids as $pid) {
        $p = $rows[$pid] ?? null;
        if (!$p || !PA::canSee($u, $pid)) { $out[] = ['project_id' => $pid, 'error' => 'Not found among the projects you can see.']; $n['errors']++; continue; }
        $e = ['project_id' => $pid, 'name' => $p['name']];
        if (!PA::canManageProject($u, $pid)) { $out[] = $e + ['error' => 'No access: you cannot edit this project.']; $n['errors']++; continue; }
        $cur = array_column($linked[$pid] ?? [], 'id');
        $res = $mode === 'add' ? array_values(array_unique([...$cur, ...$sids])) : $sids;
        $e += ['current' => $named($cur), 'result' => $named($res), 'changes' => $res !== $cur];
        try {
          SC::validIds($res, [...$cur, (int) $p['service_id']]);
          if ($e['changes']) { $n['changes']++; }
          if ($confirm) { $saved = PW::linkServices($p, $res, (int) $u['id'], ['source' => $u['via'] ?? 'mcp', 'tool' => 'link_services_bulk', 'mode' => $mode]); $e += ['ok' => true, 'saved' => $saved]; $n[$saved ? 'saved' : 'unchanged']++; }
          elseif (!$e['changes']) { $n['unchanged']++; } }
        catch (ValidationException $x) { $e += ['error' => implode(' ', array_map('strval', $x->errors))]; $n['errors']++; }
        $out[] = $e; } };
    $notify ? $apply() : Notify::muted($apply);
    $one = count($pids) === 1 ? $pids[0] : null;
    if (!$confirm) { return ['confirmed' => false, 'message' => 'Preview only, nothing was saved: '.plural($n['changes'], 'project').' would change, '.$n['unchanged'].' unchanged, '.$n['errors'].' with errors. Call again with confirm true to apply.', 'mode' => $mode] + array_diff_key($n, ['saved' => 1]) + ['projects' => $out, '_entity' => ['project', $one]]; }
    return ['confirmed' => true, 'message' => 'Saved '.plural($n['saved'], 'project').', '.$n['unchanged'].' unchanged, '.$n['errors'].' with errors.', 'mode' => $mode, 'notified' => $notify] + array_diff_key($n, ['changes' => 1]) + ['projects' => $out, '_entity' => ['project', $one]]; }

  /* ---------- helpers ---------- */

  /** A scalar argument as trimmed text (at most $max characters). */
  private static function s(array $a, string $k, int $max = 50): string { $v = $a[$k] ?? ''; return is_scalar($v) ? mb_substr(trim(is_bool($v) ? ($v ? '1' : '0') : (string) $v), 0, $max) : ''; }
  /** add_to_description as a new description: the current text (or the one given with it) and the added one below. */
  private static function append(array $a, ?string $now): array {
    $add = self::s($a, 'add_to_description', 10100); unset($a['add_to_description']);
    if ($add !== '') { $a['description'] = ltrim(rtrim((string) ($a['description'] ?? $now))."\n\n".$add); }
    return $a; }
  private static function flag(mixed $v): string { return in_array($v, [true, 1, '1', 'true', 'yes', 'on'], true) ? '1' : '0'; }
  private static function none(string $v): bool { return in_array(strtolower($v), ['', 'none', 'nobody', 'unassigned'], true); }
  /** default_price as form input: '' clears. */
  private static function price(array $a): string { $v = $a['default_price'] ?? null; return $v === null || $v === '' ? '' : (is_scalar($v) ? trim((string) $v) : 'x'); }
  /** A list argument: scalars only, at most $max. */
  private static function list(mixed $v, int $max = 30): array { return array_slice(array_values(array_filter(is_array($v) ? $v : [$v], static fn ($x) => is_scalar($x) && trim((string) $x) !== '')), 0, $max); }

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
  public static function task(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 255) : '';
    if ($q === '') { throw new \DomainException('Name the task (id or exact title).'); }
    $p = []; $w = Scope::where(Scope::projectIds($u), 't.project_id', $p);
    $rows = DB::all('SELECT t.id, t.project_id, t.title, p.name AS project FROM tasks t JOIN projects p ON p.id=t.project_id WHERE '.(ctype_digit($q) ? 't.id=?' : 't.title=?').$w.' ORDER BY t.id DESC LIMIT 6', [ctype_digit($q) ? (int) $q : $q, ...$p]);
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

  /** A service by id or name (exact, ignoring case, else a single partial match). */
  private static function service(mixed $ref, bool $activeOnly = false): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 120) : '';
    if ($q === '') { throw new \DomainException('Name the service (id or name).'); }
    $rows = DB::all('SELECT id, name, status FROM services WHERE (id=? OR name=? OR name LIKE ?)'.($activeOnly ? " AND status='active'" : '').' ORDER BY name LIMIT 6', [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q)]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['name'], $q) === 0));
    if ($s = $exact[0] ?? (count($rows) === 1 ? $rows[0] : null)) { return $s; }
    throw new \DomainException($rows ? 'More than one service matches "'.$q.'": '.implode(', ', array_map(static fn ($r) => $r['name'].' (#'.$r['id'].')', $rows)).'.' : 'No '.($activeOnly ? 'active ' : '').'service called "'.$q.'". See list_services.'); }

  private static function serviceIds(mixed $refs): array { return array_map(static fn ($r) => (int) self::service($r)['id'], self::list($refs)); }

  /** Milestone id of project $pid by id or exact title as form input ('' for none). */
  private static function milestone(int $pid, mixed $ref): string {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if (self::none($q)) { return ''; }
    $rows = DB::pairs('SELECT id, title FROM milestones WHERE project_id=? AND '.(ctype_digit($q) ? 'id=?' : 'title=?').' LIMIT 2', [$pid, $q]);
    if (count($rows) === 1) { return (string) array_key_first($rows); }
    throw new \DomainException($rows ? 'More than one milestone is called "'.$q.'". Use its id.' : 'This project has no milestone "'.$q.'".'); }

  /** A member of the project's team ("me", email or name). */
  public static function member(array $u, int $pid, mixed $ref): int {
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
    $t = DB::first('SELECT t.id, t.title, t.status, t.priority, t.due_date, t.project_id, p.name AS project, a.name AS assignee FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN users a ON a.id=t.assignee_id WHERE t.id=?', [$id]) ?? ['id' => $id];
    return $t + ['url' => absolute_url('/tasks/'.$id)]; }

  private static function serviceOut(int $id): array {
    $s = DB::first('SELECT id, name, description, price, color, status FROM services WHERE id=?', [$id]);
    return ['id' => (int) $s['id'], 'name' => $s['name'], 'description' => $s['description'], 'default_price' => $s['price'] !== null ? (float) $s['price'] : null, 'color' => $s['color'], 'status' => $s['status'], 'ready_tasks' => (int) DB::value('SELECT COUNT(*) FROM service_tasks WHERE service_id=?', [$id]), 'url' => absolute_url('/projects?service='.$id)]; }

  private static function projectOut(int $id): array {
    $p = DB::first('SELECT p.id, p.name, p.status, p.priority, p.deadline, p.client_id, c.name AS contact, c.company, m.name AS manager FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id WHERE p.id=?', [$id]);
    return ['id' => (int) $p['id'], 'name' => $p['name'], 'status' => $p['status'], 'priority' => $p['priority'], 'deadline' => $p['deadline'], 'client_id' => $p['client_id'] ? (int) $p['client_id'] : null, 'client_company' => $p['client_id'] ? ($p['company'] ?: null) : null, 'client_contact' => $p['contact'], 'manager' => $p['manager'],
      'team' => DB::column('SELECT u.name FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=? ORDER BY u.name LIMIT 50', [$id]), 'services' => array_map(static fn ($s) => ['id' => $s['id'], 'name' => $s['name']], SC::linked([$id])[$id] ?? []), 'url' => absolute_url('/projects/'.$id)]; } }
