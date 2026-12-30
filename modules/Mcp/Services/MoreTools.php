<?php
namespace Modules\Mcp\Services;
use Core\{Audit, Auth, DB, Html, HttpException, RateLimiter, ValidationException, Validator};
use Modules\Ai\Services\Scope;
use Modules\Attendance\Controllers\TimeController;
use Modules\Crm\Controllers\{InvoiceController, JourneyController, QuotationController};
use Modules\Crm\Services\{ClientLink, ClientRequests, Clients, Finance};
use Modules\Hr\Services\LeaveChanges;
use Modules\Mcp\Services\ActionTools as A;
use Modules\Meetings\Controllers\MeetingController;
use Modules\Meetings\Services\{MeetingAccess, Schedule};
use Modules\Notes\Services\NoteStore;
use Modules\Notices\Controllers\NoticeController;
use Modules\Notices\Services\Notices;
use Modules\Projects\Controllers\TaskController;
use Modules\Projects\Services\{ProjectAccess as PA, ProjectBrief, ProjectService as PS, ProjectWrite as PW};
use Modules\Todos\Controllers\TodoController;
use Modules\Todos\Services\Todos;

/**
 * Third set of write tools: subtasks, project brief, changing to-dos, routines, planned meetings, own leave and time, answers to quotations,
 * converting them, payments, personal and team notes. Same rules as WriteTools and ActionTools: the service of the web app, or the controller
 * action itself where the logic lives there (ActionTools::call), always as the person. Cancelling, deciding, sending and money are two-step.
 * Results may carry, for the card in Goraiya's chat: '_card' => [[label, old value or null, new value]], '_subject' => name of the record,
 * '_refs' => [argument => id it turned out to be]. They and '_entity' never reach an AI app.
 */
final class MoreTools {
  /** Two-step tools: without confirm=true they only preview (no limit hit, no audit row). */
  public const CONFIRM = ['cancel_meeting', 'cancel_leave', 'mark_quotation', 'convert_quotation', 'record_payment', 'create_team_note', 'assign_people', 'answer_client_request'];
  /** Clients and projects per assign_people, so that every one fits on the card. */
  public const MAX_ASSIGN = 40;

  /** name => [title, description, properties, required, available fn(array $u): bool, destructive] */
  private static function defs(): array {
    $str = static fn (string $d, int $max = 190) => ['type' => 'string', 'maxLength' => $max, 'description' => $d];
    $date = static fn (string $d) => ['type' => 'string', 'description' => $d.' (YYYY-MM-DD).'];
    $names = static fn (string $d) => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string'], 'description' => $d];
    $confirm = ['type' => 'boolean', 'default' => false, 'description' => 'false (default): preview only, nothing changes. true: do it. Use true only after the user approved the preview.'];
    $step = ' Step 1 (confirm=false) previews; step 2 (confirm=true) does it.';
    $prio = ['type' => 'string', 'enum' => array_keys(Todos::PRIORITIES)]; $hours = ['type' => ['number', 'null'], 'minimum' => 0];
    $todo = static fn (array $u) => feature_on('todos') && (Scope::can('todos.use', $u) || Scope::can('todos.assign', $u) || Scope::can('todos.assign_all', $u));
    $meet = static fn (array $u) => feature_on('meetings') && Scope::can('meetings.use', $u);
    $quote = static fn (array $u) => feature_on('quotations') && Scope::can('crm.quotations.view', $u) && Scope::can('crm.quotations.manage', $u);
    $inv = static fn (array $u) => feature_on('invoices') && Scope::can('crm.finance.view', $u) && Scope::can('crm.finance.manage', $u);
    $crm = static fn (array $u) => feature_on('clients') && Scope::can('crm.clients.view', $u) && Scope::can('crm.clients.manage', $u);
    $proj = static fn (array $u) => feature_on('projects') && Scope::can('projects.manage', $u);
    $meeting = $str('Meeting id (see upcoming_meetings) or its exact title.');
    return [
      'assign_people' => ['Assign people', 'Assign colleagues to clients (their account team) and/or projects (their team, or as project manager), or take them off; several at once. The others stay. People added are told.'.$step, ['people' => $names('Colleagues: names, e-mails or "me".'), 'clients' => $names('Clients (ids, names or companies) whose account team changes. At most '.self::MAX_ASSIGN.' clients and projects together.'), 'projects' => $names('Projects (ids, codes or names).'), 'action' => ['type' => 'string', 'enum' => ['add', 'remove'], 'description' => 'Default add.'], 'project_role' => ['type' => 'string', 'enum' => ['member', 'manager'], 'description' => 'For projects: member (default), or manager = make this one person the project manager.'], 'confirm' => $confirm], ['people'], static fn (array $u) => $crm($u) || $proj($u), true],
      'answer_client_request' => ['Answer client request', 'Answer a request a client sent through their private page (see client_requests): make a task of it, mark it as done, or decline it. The client sees the new state, and the note of a declined one.'.$step, ['request' => $str('Request id.', 20), 'answer' => ['type' => 'string', 'enum' => ['task', 'done', 'decline']], 'project' => $str('For a task: project id, code or name (default: the project of the request).'), 'title' => $str('For a task: title (default: the first words of the request).', 255), 'assignee' => $str('For a task: project member (name, e-mail or "me").'), 'due_date' => $date('For a task: due date'), 'note' => $str('When declining: a text the client reads.', 500), 'confirm' => $confirm], ['request', 'answer'], static fn (array $u) => ClientLink::on() && ($crm($u) || (feature_on('projects') && Scope::can('projects.tasks.manage', $u))), true],
      'save_client_contact' => ['Save contact person', 'Add a contact person to a client, or change the one with this name. Only the fields given change.', ['client' => $str('Client id, name or company.'), 'name' => $str('Name of the contact person.', 150), 'new_name' => $str('Only to rename an existing contact person.', 150), 'designation' => $str('Job title.', 120), 'email' => $str('E-mail.'), 'phone' => $str('Phone, e.g. +91 98765 43210.', 30), 'main' => ['type' => 'boolean', 'description' => 'The main contact of the client.']], ['client', 'name'], $crm, true],
      'add_subtask' => ['Add subtask', 'Add a subtask to a project task the user may work on. Someone else than the assignee of the task can only be chosen by people who manage the project\'s tasks.', ['task' => $str('Id or exact title of the task it belongs to.', 255), 'title' => $str('Title of the subtask.', 255), 'assignee' => $str('Project member: name, email or "me" (default: the assignee of the task).'), 'due_date' => $date('Due date')], ['task', 'title'], static fn (array $u) => feature_on('projects') && (Scope::can('projects.tasks.manage', $u) || Scope::can('projects.tasks.update_own', $u)), false],
      'add_to_brief' => ['Add to project brief', 'Add text below the brief of a project (its shared document). What is there stays, and the earlier version is kept in its history.', ['project' => $str('Project id, code or name.'), 'text' => $str('Plain text; an empty line starts a new paragraph.', 10000)], ['project', 'text'], static fn (array $u) => feature_on('projects') && Scope::can('projects.manage', $u), false],
      'update_todo' => ['Update to-do', 'Change a to-do (Tasks & routines) the user created or manages. Only the fields given change; an empty value clears dates and estimate. The day of a routine\'s to-do cannot be moved.', ['todo' => $str('To-do id or exact title.', 255), 'title' => $str('New title.', 255), 'description' => $str('Replaces the description.', 5000), 'assignee' => $str('"me", or a name or email.'), 'due_date' => $date('Due date'), 'start_date' => $date('Start date'), 'priority' => $prio, 'status' => ['type' => 'string', 'enum' => array_keys(PS::TASK_STATUSES)], 'estimated_hours' => $hours], ['todo'], $todo, true],
      'reopen_todo' => ['Reopen to-do', 'Open a finished to-do again.', ['todo' => $str('To-do id or exact title.', 255)], ['todo'], $todo, false],
      'create_routine' => ['Create routine', 'Create a repeating task: daily, weekly or monthly, for the user or someone they may assign tasks to; with a project it becomes a task of that project each time.', ['title' => $str('Title.', 255), 'repeat' => ['type' => 'string', 'enum' => array_keys(Todos::FREQ)], 'weekdays' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Todos::DAYS)], 'description' => 'For weekly.'], 'month_day' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 31, 'description' => 'For monthly.'], 'workdays_only' => ['type' => 'boolean', 'description' => 'For daily: skip weekly days off. Default true.'], 'description' => $str('Description.', 5000), 'assignee' => $str('"me" (default), or a name or email.'), 'project' => $str('Optional project (id, code or name).'), 'start_date' => $date('First day, default today'), 'end_date' => $date('Optional last day'), 'priority' => $prio, 'estimated_hours' => $hours], ['title', 'repeat'], $todo, false],
      'pause_routine' => ['Pause routine', 'Pause a routine the user manages (no new tasks are created), or resume it.', ['routine' => $str('Routine id or exact title.', 255), 'action' => ['type' => 'string', 'enum' => ['pause', 'resume'], 'description' => 'Default pause.']], ['routine'], $todo, true],
      'update_meeting' => ['Update meeting', 'Change or move a planned meeting. Attendees hear about a new time and new attendees are invited. Only the fields given change.', ['meeting' => $meeting, 'title' => $str('New title.'), 'date' => ['type' => 'string', 'description' => 'New start, YYYY-MM-DD HH:MM (24 h).'], 'duration_min' => ['type' => 'integer', 'enum' => array_keys(Schedule::DURATIONS)], 'agenda' => $str('Replaces the agenda.', 5000), 'join_url' => $str('Link to join (https://...).', 1000), 'add_attendees' => $names('Team members to invite (names or e-mails).'), 'remove_attendees' => $names('Team members to take off.')], ['meeting'], $meet, true],
      'cancel_meeting' => ['Cancel meeting', 'Cancel a planned meeting and tell its attendees.'.$step, ['meeting' => $meeting, 'note' => $str('Optional note to the attendees.', 500), 'confirm' => $confirm], ['meeting'], $meet, true],
      'respond_meeting' => ['Answer meeting invitation', 'Say whether the user comes to a meeting they are invited to. The organiser hears about a "no".', ['meeting' => $meeting, 'answer' => ['type' => 'string', 'enum' => ['yes', 'maybe', 'no']]], ['meeting', 'answer'], static fn (array $u) => feature_on('meetings'), false],
      'assign_meeting' => ['Sort meeting notes', 'Put meeting notes that wait in To sort on a client or a project.', ['meeting' => $str('Id of the notes (see meetings, to_sort) or their exact title.'), 'client' => $str('Client id, name or company.'), 'project' => $str('Project id, code or name (its client is then known).')], ['meeting'], $meet, false],
      'cancel_leave' => ['Cancel own leave', 'Withdraw the user\'s own pending leave request, or ask HR to cancel approved leave that has not started (needs a reason).'.$step, ['request' => $str('Leave request id (see leave_requests).', 20), 'reason' => $str('Reason, needed for approved leave.', 500), 'confirm' => $confirm], ['request'], static fn (array $u) => feature_on('leave') && Scope::can('hr.leave.request', $u), true],
      'update_time_entry' => ['Correct time entry', 'Correct an own, finished time entry: times, project, task, note or billable. Closed weeks are refused; changed times count as manual time and may wait for approval.', ['entry' => $str('Id of the entry.', 20), 'date' => $date('Day of the entry (instead of the id, with at)'), 'at' => $str('HH:MM, any time within the entry.', 5), 'start_time' => $str('New start, HH:MM.', 5), 'end_time' => $str('New end, HH:MM.', 5), 'project' => $str('Project id, code or name, or "none".'), 'task' => $str('Task id or exact title, or "none".', 255), 'description' => $str('Replaces the note.', 500), 'billable' => ['type' => 'boolean']], [], static fn (array $u) => feature_on('time') && Scope::can('attendance.track', $u), true],
      'mark_quotation' => ['Record answer to quotation', 'Mark a quotation as accepted or rejected by the client.'.$step, ['quotation' => $str('Quotation id or number.'), 'status' => ['type' => 'string', 'enum' => ['accepted', 'rejected']], 'confirm' => $confirm], ['quotation', 'status'], $quote, true],
      'convert_quotation' => ['Convert quotation to invoice', 'Create a draft invoice from an accepted quotation. Nothing is sent.'.$step, ['quotation' => $str('Quotation id or number.'), 'confirm' => $confirm], ['quotation'], static fn (array $u) => $quote($u) && $inv($u), true],
      'record_payment' => ['Record payment', 'Record money received for an invoice.'.$step, ['invoice' => $str('Invoice id or number.'), 'amount' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Default: the whole balance due.'], 'paid_on' => $date('Day it was paid, default today'), 'method' => ['type' => 'string', 'enum' => array_keys(Finance::METHODS)], 'reference' => $str('Optional receipt or transaction number. Never bank account details.', 120), 'note' => $str('Optional note.', 500), 'confirm' => $confirm], ['invoice', 'method'], $inv, true],
      'create_note' => ['Create personal note', 'Write a private note for the user. Only they can read it.', ['title' => $str('Title.'), 'text' => $str('Plain text; an empty line starts a new paragraph.', 20000)], ['title', 'text'], static fn (array $u) => feature_on('notes') && Scope::can('notes.use', $u), false],
      'create_team_note' => ['Create team note', 'Publish a note (notice, SOP, guidelines) for the user\'s team, chosen people, or everyone (administrators), who are told about it.'.$step, ['title' => $str('Title.'), 'text' => $str('Plain text; an empty line starts a new paragraph.', 20000), 'audience' => ['type' => 'string', 'enum' => ['team', 'people', 'all']], 'people' => $names('With audience people: names or e-mails.'), 'pinned' => ['type' => 'boolean', 'description' => 'Keep it on top.'], 'notify' => ['type' => 'boolean', 'description' => 'Default true.'], 'confirm' => $confirm], ['title', 'text', 'audience'], static fn (array $u) => feature_on('notices') && (Scope::can('notices.team', $u) || Scope::can('notices.manage', $u)), true],
    ]; }

  public static function exists(string $name): bool { return isset(self::defs()[$name]); }

  /** MCP tool definitions available to $u (hidden when the module / feature is off or the permission is missing). */
  public static function forUser(array $u): array {
    $out = [];
    foreach (self::defs() as $name => [$title, $desc, $props, $req, $ok, $destructive]) {
      if (!$ok($u)) { continue; }
      $out[] = ['name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $req, 'additionalProperties' => false],
        'annotations' => ['title' => $title, 'readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => str_starts_with($name, 'update_'), 'openWorldHint' => false]]; }
    return $out; }

  /** Run a tool. Returns [json text, is error]. */
  public static function run(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    $preview = in_array($name, self::CONFIRM, true) && !A::confirmed($args);
    if (!$d || !$d[4]($u)) { $r = ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    elseif (!$preview && !RateLimiter::hit('mcp-write:'.$u['id'], Mcp::perHour(), 3600)) { $r = ['error' => 'Limit reached: AI apps may make '.Mcp::perHour().' changes per hour for you. Try again later.']; }
    else { $r = self::exec($u, $name, $args); }
    $ok = !isset($r['error']);
    [$type, $id] = $r['_entity'] ?? [null, null];
    if (!$preview) { Audit::log('mcp.write', $type, $id, ['tool' => $name, 'source' => 'mcp', 'client' => mb_substr((string) ($u['mcp_client'] ?? ''), 0, 100), 'ok' => $ok] + ($ok ? [] : ['error' => mb_substr((string) $r['error'], 0, 300)]), (int) $u['id']); }
    return [(string) json_encode(array_filter($r, static fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION), !$ok]; }

  /** The change itself with its permission check, without limit and audit (see WriteTools::exec). */
  public static function exec(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    if (!$d || !$d[4]($u)) { return ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    $m = 'm_'.$name;
    try { return self::$m($u, array_intersect_key($args, $d[2])); }
    catch (ValidationException $e) { return ['error' => implode(' ', array_map('strval', $e->errors))]; }
    catch (HttpException $e) { return ['error' => $e->getMessage() ?: 'The request was refused.']; }
    catch (\Core\AlreadyDone $e) { return ['ok' => true, 'already_done' => $e->getMessage()]; }
    catch (\DomainException|\InvalidArgumentException|\LengthException $e) { return ['error' => $e->getMessage()]; }
    /* _unexpected: part of it may be saved already, so the chat offers no retry */
    catch (\Throwable $e) { $ref = substr(bin2hex(random_bytes(4)), 0, 8); error_log("[$ref] MCP $name: ".$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); return ['error' => 'The change could not be completed (reference '.$ref.'). Check it in Niyanta before trying again.', '_unexpected' => true]; } }

  /** Run a controller action as the person; its refusal becomes ours. Returns its message. */
  private static function act(array $handler, array $params, array $input): string {
    $r = A::call($handler, $params, $input);
    return isset($r['error']) ? throw new \DomainException($r['error']) : $r['message']; }

  private static function next(string $tool): array { return ['next' => 'Call '.$tool.' again with the same arguments and confirm=true once the user agrees.']; }
  /** Is argument $k missing, empty or "none"? */
  private static function blank(array $a, string $k): bool { return in_array(strtolower(A::s($a, $k, 255)), ['', 'none', 'no', 'null'], true); }

  /* ---------- clients and people ---------- */

  private static function m_assign_people(array $u, array $a): array {
    $crm = feature_on('clients') && Scope::can('crm.clients.manage', $u); $add = A::s($a, 'action') !== 'remove'; $boss = A::s($a, 'project_role') === 'manager';
    $who = $cl = $pr = $l = $jobs = []; $order = static fn (array $ids): string => $ids ? implode(', ', DB::column('SELECT name FROM users WHERE id IN '.DB::in($ids).' ORDER BY name', array_values($ids))) : 'none';
    foreach (A::listArg($a, 'people') as $x) { $p = A::person($u, $x); $who[(int) $p['id']] = $p; }
    if (!$who) { throw new \DomainException('Name the people.'); }
    foreach (A::listArg($a, 'clients') as $x) { $c = A::client($u, $x); $cl[(int) $c['id']] = $c['name']; }
    foreach (A::listArg($a, 'projects') as $x) { $p = A::project($u, $x); $pr[(int) $p['id']] = $p['name']; }
    if (!$cl && !$pr) { throw new \DomainException('Name the clients or projects.'); }
    if (count($cl) + count($pr) > self::MAX_ASSIGN) { throw new \DomainException('At most '.self::MAX_ASSIGN.' clients and projects at once.'); }
    if ($cl && !$crm) { throw new \DomainException('You cannot change the account team of clients: it needs permission to manage clients.'); }
    if ($pr && $boss && (!$add || count($who) !== 1)) { throw new \DomainException('A project has one manager: name one person to make project manager.'); }
    if ($pr && $boss) { A::projectManager($u, (string) array_key_first($who)); }
    $ids = array_map('strval', array_keys($who)); $names = implode(', ', array_column($who, 'name'));
    foreach ($cl as $id => $n) {
      $now = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$id])); $new = A::accountTeam($u, $now, [$add ? 'add_team' : 'remove_team' => $ids]);
      if (array_diff($new, $now) || array_diff($now, $new)) { $jobs[] = static fn () => Clients::setTeam($u, $id, $new); $l[] = [$n, $order($now), $order($new)]; } }
    foreach ($pr as $id => $n) {
      if (!PA::canManageProject($u, $id)) { throw new \DomainException('You cannot change the team of '.$n.'.'); }
      $row = DB::find('projects', $id); $in = PW::input($row); $was = $boss ? array_filter([(int) $row['manager_id']]) : $in['members'];
      $new = $boss ? array_keys($who) : array_values(array_unique($add ? [...$was, ...array_keys($who)] : array_diff($was, array_keys($who))));
      if (!array_diff($new, $was) && !array_diff($was, $new)) { continue; }
      if ($boss) { $in['manager_id'] = (string) $new[0]; } else { $in['members'] = $new; }
      PW::data($id, $in, $in['service_ids']); $jobs[] = static fn () => PW::update($row, $in, (int) $u['id']); $l[] = [$n.($boss ? ' (project manager)' : ($cl ? ' (project)' : '')), $order($was), $order($new)]; }
    if (!$l) { return ['ok' => true, 'already_done' => 'Nothing to change: '.$names.($add ? ' already there.' : ' not there.')]; }
    $what = implode(' and ', array_filter([$cl ? plural(count($cl), 'client') : '', $pr ? plural(count($pr), 'project') : '']));
    $r = ['changes' => array_map(static fn ($x) => ['name' => $x[0], 'before' => $x[1], 'after' => $x[2]], $l), '_subject' => $names, '_refs' => ['people' => $ids, 'clients' => array_map('strval', array_keys($cl)), 'projects' => array_map('strval', array_keys($pr))], '_card' => [[$add ? 'Assign' : 'Take off', null, $names], ...$l]];
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => ($add ? 'Assign ' : 'Take off ').$names.': '.$what.($boss && $pr ? ' (as project manager)' : '').', '.count($l).' of them change.'] + $r + self::next('assign_people'); }
    DB::transaction(static function () use ($jobs): void { foreach ($jobs as $j) { $j(); } });
    $url = $cl ? (count($cl) === 1 ? '/clients/'.array_key_first($cl) : '/clients') : (count($pr) === 1 ? '/projects/'.array_key_first($pr) : '/projects');
    return ['ok' => true, 'message' => $names.($add ? ' assigned: ' : ' taken off: ').plural(count($l), 'record').' changed.', 'url' => absolute_url($url)] + $r + (count($cl) + count($pr) === 1 ? ['_entity' => [$cl ? 'client' : 'project', (int) array_key_first($cl ?: $pr)]] : []); }

  private static function m_answer_client_request(array $u, array $a): array {
    $r = ClientRequests::find($u, (int) A::s($a, 'request', 20)) ?? throw new \DomainException('No client request with this id among those you can see.');
    $id = (int) $r['id']; $how = A::s($a, 'answer'); $note = A::s($a, 'note', 600);
    if (!in_array($how, ['task', 'done', 'decline'], true)) { throw new \DomainException('answer must be task, done or decline.'); }
    if ($r['state'] !== 'new') { return ['ok' => true, 'already_done' => 'This request was already answered.']; }
    $card = [['Client', null, (string) ($r['company'] ?: $r['client'])], ['Request', null, trim((string) $r['body']) ?: 'Files only']]; $in = [];
    if ($how === 'task') {
      $may = ClientRequests::projects($u, $r); $pid = self::blank($a, 'project') ? (isset($may[(int) $r['project_id']]) ? (int) $r['project_id'] : (count($may) === 1 ? (int) array_key_first($may) : 0)) : (int) A::project($u, $a['project'])['id'];
      if (!isset($may[$pid]) || !PA::canManageTasks($u, $pid)) { throw new \DomainException($may ? 'Choose the project for the task: '.implode(', ', array_slice($may, 0, 20)).'.' : 'There is no project of this client you can add a task to.'); }
      $due = A::s($a, 'due_date', 20); if ($due !== '' && !Validator::isDate($due)) { throw new \DomainException('due_date must be a date, YYYY-MM-DD.'); }
      $as = self::blank($a, 'assignee') ? 0 : WriteTools::member($u, $pid, $a['assignee']);
      $in = ['title' => A::s($a, 'title', 255) ?: ClientRequests::title($r), 'project_id' => $pid, 'assignee_id' => $as ? (string) $as : '', 'due_date' => $due];
      array_push($card, ['Task', null, $in['title']], ['Project', null, $may[$pid]], ['Assigned to', null, $as ? (string) DB::value('SELECT name FROM users WHERE id=?', [$as]) : 'Nobody yet'], ['Due', null, $due !== '' ? fdate($due) : ''], ['The client sees', null, 'In progress']); }
    elseif (!ClientRequests::canAnswer($u, $r)) { throw new \DomainException('You cannot answer this request.'); }
    else { array_push($card, ['The client sees', null, $how === 'done' ? 'Done' : 'Declined'], ['Note to the client', null, $how === 'decline' ? $note : '']); }
    $out = ['_entity' => ['client', (int) $r['client_id']], '_subject' => $r['company'] ?: $r['client'], '_card' => $card] + ($in ? ['_refs' => ['project' => $in['project_id']]] : []);
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => ['task' => 'Make the task "'.($in['title'] ?? '').'" of the request.', 'done' => 'Mark the request as done.', 'decline' => 'Decline the request.'][$how]] + $out + self::next('answer_client_request'); }
    if ($how !== 'task') { ClientRequests::close($u, $r, $how === 'done' ? 'done' : 'declined', $note); return ['ok' => true, 'message' => $how === 'done' ? 'Request marked as done.' : 'Request declined.', 'url' => absolute_url('/client-requests')] + $out; }
    $tid = ClientRequests::makeTask($u, $r, $in);
    return ['ok' => true, 'message' => 'Task created. The client sees the request as "In progress".', 'task' => ['id' => $tid, 'title' => $in['title'], 'url' => absolute_url('/tasks/'.$tid)]] + ['_entity' => ['task', $tid]] + $out; }

  private static function m_save_client_contact(array $u, array $a): array {
    $c = A::client($u, $a['client'] ?? ''); $cid = (int) $c['id']; $name = A::s($a, 'name', 160);
    if ($name === '') { throw new \DomainException('Give the name of the contact person.'); }
    $rows = DB::all('SELECT * FROM client_contacts WHERE client_id=? AND name=? ORDER BY id LIMIT 2', [$cid, $name]); $old = $rows[0] ?? null;
    if (count($rows) > 1) { throw new \DomainException('There are several contact persons called '.$name.' at this client. Change them on the page of the client.'); }
    if (!$old && A::s($a, 'new_name') !== '') { throw new \DomainException('No contact person called '.$name.' at this client.'); }
    $in = ['name' => A::s($a, 'new_name', 160) ?: $name]; foreach (['designation' => 130, 'email' => 200, 'phone' => 40] as $k => $n) { $in[$k] = array_key_exists($k, $a) ? A::s($a, $k, $n) : (string) ($old[$k] ?? ''); }
    $in['is_primary'] = array_key_exists('main', $a) ? A::flag($a['main']) : (string) (int) ($old['is_primary'] ?? 0);
    $card = [['Client', null, $c['name']]]; if ($old && $in['name'] === $old['name']) { $card[] = ['Contact person', null, $old['name']]; }
    $yes = static fn (mixed $v): string => (int) $v ? 'Yes' : 'No';
    foreach (['name' => 'Contact person', 'designation' => 'Job title', 'email' => 'Email', 'phone' => 'Phone', 'is_primary' => 'Main contact'] as $k => $label) {
      [$x, $y] = $k === 'is_primary' ? [$old ? $yes($old[$k]) : '', $yes($in[$k])] : [(string) ($old[$k] ?? ''), $in[$k]];
      if ($old ? $x !== $y : ($y !== '' && $y !== 'No')) { $card[] = [$label, $old ? ($x ?: 'none') : null, $y ?: 'none']; $any = true; } }
    if (empty($any)) { return ['ok' => true, 'already_done' => 'Nothing to change: the contact person already has these values.']; }
    self::act([JourneyController::class, 'saveContact'], $old ? [$cid, (int) $old['id']] : [$cid], $in);
    return ['ok' => true, 'message' => $old ? 'Contact person changed.' : 'Contact person added.', 'client' => ['id' => $cid, 'name' => $c['name'], 'url' => absolute_url('/clients/'.$cid)], '_entity' => ['client', $cid], '_refs' => ['client' => $cid], '_subject' => $in['name'], '_card' => $card]; }

  /* ---------- projects ---------- */

  private static function m_add_subtask(array $u, array $a): array {
    $t = WriteTools::task($u, $a['task'] ?? ''); $id = (int) $t['id']; $pid = (int) $t['project_id']; $who = '';
    if (!self::blank($a, 'assignee')) {
      if (!PA::canManageTasks($u, $pid)) { throw new \DomainException('Only people who manage the tasks of this project can choose who does a subtask.'); }
      $who = (string) WriteTools::member($u, $pid, $a['assignee']); }
    self::act([TaskController::class, 'subtask'], [$id], ['title' => A::s($a, 'title', 300), 'assignee_id' => $who, 'due_date' => A::s($a, 'due_date', 20)]);
    $s = DB::first('SELECT s.id, s.title, s.status, s.due_date, u.name AS assignee FROM tasks s LEFT JOIN users u ON u.id=s.assignee_id WHERE s.parent_id=? ORDER BY s.id DESC LIMIT 1', [$id]);
    return ['ok' => true, 'message' => 'Subtask added to "'.$t['title'].'".', 'task' => $s + ['parent_id' => $id, 'project' => $t['project'], 'url' => absolute_url('/tasks/'.$s['id'])], '_entity' => ['task', (int) $s['id']], '_refs' => ['task' => $id], '_subject' => $s['title'],
      '_card' => [['Subtask', null, $s['title']], ['Part of', null, $t['title']], ['Project', null, $t['project']], ['Assigned to', null, $s['assignee'] ?? 'Nobody yet'], ['Due', null, $s['due_date'] ? fdate($s['due_date']) : '']]]; }

  private static function m_add_to_brief(array $u, array $a): array {
    $p = A::project($u, $a['project'] ?? ''); $pid = (int) $p['id'];
    if (!PA::canManageProject($u, $pid)) { throw new \DomainException('You cannot change the brief of '.$p['name'].'.'); }
    $text = A::s($a, 'text', 10100);
    if ($text === '') { throw new \DomainException('Give the text to add.'); }
    $now = ProjectBrief::get($pid)['body_html'] ?? ProjectBrief::prefill(DB::find('projects', $pid));
    ProjectBrief::save($pid, $now.Html::paragraphs($text), (int) $u['id']);
    return ['ok' => true, 'message' => 'Added to the brief of '.$p['name'].'.', 'url' => absolute_url('/projects/'.$pid.'?tab=brief'), '_entity' => ['project', $pid], '_refs' => ['project' => $pid], '_subject' => $p['name'], '_card' => [['Project', null, $p['name']], ['Added to the brief', null, $text]]]; }

  /* ---------- to-dos and routines ---------- */

  private static function m_update_todo(array $u, array $a): array {
    $t = A::todo($u, $a['todo'] ?? ''); $id = (int) $t['id'];
    $given = array_keys(array_diff_key($a, ['todo' => 1]));
    if (!$given) { throw new \DomainException('Nothing to change: give title, description, assignee, due_date, start_date, priority, status or estimated_hours.'); }
    if (!Todos::canManage($u, $t)) { throw new \DomainException('Only the person who assigned this to-do can change it. You can complete or reopen it.'); }
    if (($t['series_id'] || $t['occurrence']) && array_key_exists('due_date', $a)) { throw new \DomainException('This to-do belongs to a routine, so its day cannot be moved.'); }
    $in = ['title' => $t['title'], 'description' => (string) $t['description'], 'priority' => $t['priority'], 'status' => $t['status'] === 'done' ? 'done' : ($t['stage'] ?: 'todo'), 'assignee_id' => (string) $t['assignee_id'], 'due_date' => (string) $t['due_date'], 'start_date' => (string) $t['start_date'], 'estimated_hours' => (string) $t['estimate_hours']];
    foreach (['title' => 300, 'description' => 5100, 'priority' => 20, 'status' => 20, 'due_date' => 20, 'start_date' => 20, 'estimated_hours' => 20] as $k => $max) { if (array_key_exists($k, $a)) { $in[$k] = A::s($a, $k, $max); } }
    if (array_key_exists('assignee', $a)) { $in['assignee_id'] = (string) A::assignee($u, $a['assignee']); }
    self::act([TodoController::class, 'update'], [$id], $in);
    return ['ok' => true, 'message' => 'Updated '.implode(', ', $given).'.', 'todo' => A::todoOut($id), '_entity' => ['todo', $id]]; }

  private static function m_reopen_todo(array $u, array $a): array {
    $t = A::todo($u, $a['todo'] ?? '', 'done'); $id = (int) $t['id'];
    if ($t['status'] === 'open') { throw new \DomainException('This to-do is still open.'); }
    self::act([TodoController::class, 'reopen'], [$id], []);
    return ['ok' => true, 'message' => 'To-do opened again.', 'todo' => A::todoOut($id), '_entity' => ['todo', $id]]; }

  private static function m_create_routine(array $u, array $a): array {
    $p = self::blank($a, 'project') ? null : A::project($u, $a['project']); $pid = (int) ($p['id'] ?? 0);
    if ($p && !PA::canManageTasks($u, $pid)) { throw new \DomainException('You cannot add tasks to '.$p['name'].'.'); }
    $rep = A::s($a, 'repeat');
    if (!isset(Todos::FREQ[$rep])) { throw new \DomainException('repeat must be daily, weekly or monthly.'); }
    $days = array_flip(array_map('strtolower', Todos::DAYS)); $on = [];
    foreach (A::listArg($a, 'weekdays') as $d) { $on[] = $days[substr(strtolower($d), 0, 3)] ?? throw new \DomainException('"'.$d.'" is not a weekday.'); }
    $who = $p ? (self::blank($a, 'assignee') ? '' : WriteTools::member($u, $pid, $a['assignee'])) : A::assignee($u, $a['assignee'] ?? '');
    $last = (int) DB::value('SELECT MAX(id) FROM todo_series');
    self::act([TodoController::class, 'store'], [], ['title' => A::s($a, 'title', 300), 'description' => A::s($a, 'description', 5100), 'priority' => A::s($a, 'priority') ?: 'medium', 'status' => 'todo', 'assignee_id' => (string) $who, 'project_id' => $pid ? (string) $pid : '', 'repeat' => $rep, 'weekdays' => array_map('strval', $on), 'month_day' => A::s($a, 'month_day', 5),
      'workdays_only' => isset($a['workdays_only']) ? A::flag($a['workdays_only']) : '1', 'start_date' => A::s($a, 'start_date', 20), 'end_date' => A::s($a, 'end_date', 20), 'estimated_hours' => A::s($a, 'estimated_hours', 20), 'billable' => $p && DB::value('SELECT billing_type FROM projects WHERE id=?', [$pid]) !== 'non_billable' ? '1' : '0']);
    $s = DB::first('SELECT s.*, a.name AS assignee FROM todo_series s LEFT JOIN users a ON a.id=s.assignee_id WHERE s.created_by=? AND s.id>? ORDER BY s.id DESC LIMIT 1', [(int) $u['id'], $last]); $id = (int) $s['id'];
    $next = Todos::nextOccurrence($s);
    return ['ok' => true, 'message' => 'Routine created.', 'routine' => ['id' => $id, 'title' => $s['title'], 'repeats' => Todos::repeatLabel($s), 'assignee' => $s['assignee'], 'project' => $p['name'] ?? null, 'next' => $next, 'until' => $s['end_date'], 'url' => absolute_url('/todos?view=routines')], '_entity' => ['todo_series', $id], '_refs' => $p ? ['project' => $pid] : [], '_subject' => $s['title'],
      '_card' => [['Routine', null, $s['title']], ['Repeats', null, Todos::repeatLabel($s)], ['Assigned to', null, $s['assignee'] ?? 'Nobody yet'], ['Project', null, $p['name'] ?? ''], ['First one', null, $next ? fdate($next) : ''], ['Until', null, $s['end_date'] ? fdate($s['end_date']) : ''], ['Priority', null, $s['priority'] === 'medium' ? '' : Todos::PRIORITIES[$s['priority']]], ['Estimate', null, A::s($a, 'estimated_hours', 20) === '' ? '' : A::s($a, 'estimated_hours', 20).' h'], ['Description', null, (string) $s['description']]]]; }

  private static function m_pause_routine(array $u, array $a): array {
    $q = mb_substr(trim(A::s($a, 'routine', 255), ' #'), 0, 255); [$w, $p] = Todos::scope($u, 's');
    $rows = $q === '' ? [] : array_values(array_filter(DB::all('SELECT s.*, a.name AS assignee FROM todo_series s LEFT JOIN users a ON a.id=s.assignee_id WHERE '.(ctype_digit($q) ? 's.id=?' : 's.title=?')." AND $w ORDER BY s.id DESC LIMIT 8", [$q, ...$p]), static fn ($r) => Todos::canManage($u, $r)));
    if (count($rows) !== 1) { throw new \DomainException($rows ? 'More than one routine is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.Todos::repeatLabel($r).($r['assignee'] ? ' for '.$r['assignee'] : ''), $rows)).'.' : 'No routine "'.$q.'" that you may change.'); }
    $s = $rows[0]; $id = (int) $s['id']; $on = A::s($a, 'action') === 'resume';
    if ((bool) (int) $s['active'] === $on) { throw new \DomainException($on ? 'This routine is running.' : 'This routine is already paused.'); }
    self::act([TodoController::class, 'toggleSeries'], [$id], []);
    return ['ok' => true, 'message' => $on ? 'Routine resumed.' : 'Routine paused, no new tasks will be created.', 'routine' => ['id' => $id, 'title' => $s['title'], 'repeats' => Todos::repeatLabel($s), 'state' => $on ? 'active' : 'paused', 'url' => absolute_url('/todos?view=routines')], '_entity' => ['todo_series', $id], '_refs' => ['routine' => $id], '_subject' => $s['title'],
      '_card' => [['Routine', null, $s['title']], ['Repeats', null, Todos::repeatLabel($s)], ['Assigned to', null, (string) $s['assignee']], ['Status', $on ? 'Paused' : 'Active', $on ? 'Active' : 'Paused']]]; }

  /* ---------- meetings ---------- */

  /** A planned meeting the user can see, by id or exact title (of several the ones still to come). */
  private static function meeting(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the meeting (id or exact title).'); }
    if (!ctype_digit($q)) {
      [$w, $p] = Schedule::scope($u, 'a');
      $rows = DB::all("SELECT a.id, a.occurred_at FROM client_activities a WHERE a.type='meeting' AND a.meeting_status IS NOT NULL AND a.title=? AND $w ORDER BY a.occurred_at DESC LIMIT 20", [$q, ...$p]);
      if (count($rows) > 1 && ($soon = array_values(array_filter($rows, static fn ($r) => $r['occurred_at'] > date('Y-m-d H:i:s'))))) { $rows = $soon; }
      if (count($rows) !== 1) { throw new \DomainException($rows ? 'More than one meeting is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.fdatetime($r['occurred_at']), array_slice($rows, 0, 8))).'.' : 'No meeting "'.$q.'" that you can see.'); }
      $q = $rows[0]['id']; }
    $m = Schedule::find((int) $q);
    return $m && Schedule::canSee($u, $m) ? $m : throw new \DomainException('No meeting #'.$q.' that you can see.'); }

  private static function editable(array $u, mixed $ref): array {
    $m = self::meeting($u, $ref);
    if (!Schedule::canEdit($u, $m)) { throw new \DomainException('You cannot change this meeting.'); }
    if ($m['meeting_status'] === 'cancelled') { throw new \DomainException('This meeting is cancelled.'); }
    return $m; }

  private static function team(int $id): array { return array_column(array_filter(Schedule::attendees($id), static fn ($p) => $p['kind'] === 'user'), 'name', 'id'); }
  private static function meetingOut(array $m): array { return ['id' => (int) $m['id'], 'title' => $m['title'], 'start' => $m['occurred_at'], 'end' => $m['ends_at'], 'client' => $m['client_name'], 'project' => $m['project_name'], 'attendees' => array_values(self::team((int) $m['id'])), 'url' => absolute_url('/meetings/event/'.$m['id'])]; }

  private static function m_update_meeting(array $u, array $a): array {
    $m = self::editable($u, $a['meeting'] ?? ''); $id = (int) $m['id'];
    if (count($a) < 2) { throw new \DomainException('Nothing to change: give title, date, duration_min, agenda, join_url, add_attendees or remove_attendees.'); }
    $was = $users = self::team($id);
    foreach (A::listArg($a, 'add_attendees') as $x) { $p = A::person($u, $x); $users[(int) $p['id']] = $p['name']; }
    foreach (A::listArg($a, 'remove_attendees') as $x) {
      $hit = array_filter($users, static fn ($n, $k) => (string) $k === $x || strcasecmp($n, $x) === 0 || stripos($n, $x.' ') === 0, ARRAY_FILTER_USE_BOTH);
      if (count($hit) !== 1) { $hit = array_intersect_key($users, [(int) A::person($u, $x)['id'] => 1]); }
      if (!$hit) { throw new \DomainException('"'.$x.'" is not invited to this meeting.'); }
      $users = array_diff_key($users, $hit); }
    $min = $m['ends_at'] ? (int) round((strtotime($m['ends_at']) - strtotime($m['occurred_at'])) / 60) : 30;
    $d = Schedule::fields(['title' => array_key_exists('title', $a) ? A::s($a, 'title', 200) : $m['title'], 'occurred_at' => array_key_exists('date', $a) ? A::s($a, 'date', 20) : $m['occurred_at'], 'duration_min' => (int) ($a['duration_min'] ?? $min), 'body' => array_key_exists('agenda', $a) ? A::s($a, 'agenda', 5100) : (string) $m['body'], 'follow_up_at' => (string) $m['follow_up_at'],
      'join_url' => array_key_exists('join_url', $a) ? A::s($a, 'join_url', 1000) : ($m['join_auto'] ? '' : (string) $m['join_url'])]);
    if (!isset($a['duration_min'])) { $d['ends_at'] = $m['ends_at'] ? date('Y-m-d H:i:00', strtotime($d['occurred_at']) + $min * 60) : $d['ends_at']; } /* any length may have come from a calendar */
    $contacts = array_column(array_filter(Schedule::attendees($id), static fn ($p) => $p['kind'] === 'contact'), 'id');
    [$moved, $added] = Schedule::update($id, $d + ['client_id' => $m['client_id'], 'project_id' => $m['project_id'], 'users' => array_keys($users), 'contacts' => $contacts, 'google' => (bool) $m['google_user_id'], 'invite_team' => $m['invite_team'], 'invite_contacts' => $m['invite_contacts']], $u);
    $n = Schedule::find($id); $now = self::team($id); $card = [];
    foreach (['Title' => [$m['title'], $n['title']], 'When' => [Schedule::when($m), Schedule::when($n)], 'Agenda' => [(string) $m['body'], (string) $n['body']], 'Link to join' => [(string) $m['join_url'], (string) $n['join_url']]] as $k => [$x, $y]) { if ($x !== $y) { $card[] = [$k, $x ?: 'none', $y ?: 'none']; } }
    if ($x = array_diff_key($now, $was)) { $card[] = ['Invited', null, implode(', ', $x)]; }
    if ($x = array_diff_key($was, $now)) { $card[] = ['Taken off', null, implode(', ', $x)]; }
    return ['ok' => true, 'message' => $card ? ($moved ? 'Meeting moved to '.Schedule::when($n).'.' : 'Meeting updated.').($added ? ' '.plural(count($added), 'new attendee').' told.' : '') : 'No change: the meeting already had these values.', 'meeting' => self::meetingOut($n), '_entity' => ['meeting_log', $id], '_refs' => ['meeting' => $id], '_subject' => $n['title'], '_card' => $card]; }

  private static function m_cancel_meeting(array $u, array $a): array {
    $m = self::editable($u, $a['meeting'] ?? ''); $id = (int) $m['id']; $note = A::s($a, 'note', 500);
    if (strtotime($m['ends_at'] ?: $m['occurred_at']) <= time()) { throw new \DomainException('This meeting is over.'); }
    $r = ['meeting' => self::meetingOut($m), '_entity' => ['meeting_log', $id], '_refs' => ['meeting' => $id], '_subject' => $m['title'], '_card' => [['Meeting', null, $m['title']], ['When', null, Schedule::when($m)], ['Told', null, implode(', ', array_diff_key(self::team($id), [(int) $u['id'] => 1]))], ['Note', null, $note]]];
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => 'Cancel "'.$m['title'].'" ('.Schedule::when($m).') and tell its attendees.'] + $r + self::next('cancel_meeting'); }
    Schedule::cancel($id, $note, $u);
    return ['ok' => true, 'message' => 'Meeting cancelled. Attendees were told.'] + $r; }

  private static function m_respond_meeting(array $u, array $a): array {
    $m = self::meeting($u, $a['meeting'] ?? ''); $id = (int) $m['id']; $ans = A::s($a, 'answer');
    if (!in_array($ans, ['yes', 'maybe', 'no'], true)) { throw new \DomainException('answer must be yes, maybe or no.'); }
    if (!Schedule::isAttendee($id, (int) $u['id'])) { throw new \DomainException('You are not invited to this meeting.'); }
    if ($m['meeting_status'] === 'cancelled') { throw new \DomainException('This meeting is cancelled.'); }
    Schedule::respond($m, $u, $ans);
    return ['ok' => true, 'message' => ['yes' => 'Answered: going.', 'maybe' => 'Answered: maybe.', 'no' => 'Answered: not coming. The organiser was told.'][$ans], 'url' => absolute_url('/meetings/event/'.$id), '_entity' => ['meeting_log', $id], '_refs' => ['meeting' => $id], '_subject' => $m['title'],
      '_card' => [['Meeting', null, $m['title']], ['When', null, Schedule::when($m)], ['Your answer', null, ['yes' => 'Going', 'maybe' => 'Maybe', 'no' => "Can't join"][$ans]]]]; }

  private static function m_assign_meeting(array $u, array $a): array {
    $q = trim(A::s($a, 'meeting', 190), ' #'); [$w, $p] = MeetingAccess::scope($u, 'mt');
    $rows = $q === '' ? [] : DB::all("SELECT mt.* FROM meeting_transcripts mt WHERE mt.status='to_sort' AND ".(ctype_digit($q) ? 'mt.id=?' : 'mt.title=?')." AND $w ORDER BY mt.id DESC LIMIT 8", [$q, ...$p]);
    if (count($rows) !== 1) { throw new \DomainException($rows ? 'More than one is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.fdate($r['meeting_at'] ?: $r['created_at']), $rows)).'.' : 'No meeting notes "'.$q.'" to sort that you can see.'); }
    $id = (int) $rows[0]['id'];
    $c = self::blank($a, 'client') ? null : A::client($u, $a['client']); $pr = self::blank($a, 'project') ? null : A::project($u, $a['project']);
    if (!$c && !$pr) { throw new \DomainException('Name the client or the project.'); }
    $msg = self::act([MeetingController::class, 'assign'], [$id], ['client_id' => (string) ($c['id'] ?? ''), 'project_id' => (string) ($pr['id'] ?? '')]);
    $t = DB::first("SELECT mt.title, mt.meeting_at, COALESCE(NULLIF(c.company,''), c.name) AS client, p.name AS project FROM meeting_transcripts mt LEFT JOIN clients c ON c.id=mt.client_id LEFT JOIN projects p ON p.id=mt.project_id WHERE mt.id=?", [$id]);
    return ['ok' => true, 'message' => $msg, 'meeting' => ['id' => $id] + $t + ['url' => absolute_url('/meetings/'.$id)], '_entity' => ['meeting', $id], '_refs' => ['meeting' => $id] + ($c ? ['client' => (int) $c['id']] : []) + ($pr ? ['project' => (int) $pr['id']] : []), '_subject' => $t['title'],
      '_card' => [['Meeting notes', null, $t['title']], ['Date', null, $t['meeting_at'] ? fdatetime($t['meeting_at']) : ''], ['Client', null, (string) $t['client']], ['Project', null, (string) $t['project']]]]; }

  /* ---------- own leave and time ---------- */

  private static function m_cancel_leave(array $u, array $a): array {
    $id = (int) trim(A::s($a, 'request', 20), ' #'); $lr = $id ? LeaveChanges::find($id) : null;
    if (!$lr || (int) $lr['user_id'] !== (int) $u['id']) { throw new \DomainException('You have no leave request #'.$id.'.'); }
    if (!in_array($lr['status'], ['pending', 'approved'], true)) { throw new \DomainException('This request is already '.$lr['status'].'.'); }
    $now = $lr['status'] === 'pending' || (!(int) $lr['needs_approval'] && $lr['start_date'] > date('Y-m-d')); $why = A::s($a, 'reason', 500);
    if (!$now) {
      if ($lr['start_date'] <= date('Y-m-d')) { throw new \DomainException('Leave that has already started cannot be cancelled here. Ask HR to correct it.'); }
      if ($lr['cancel_requested_at']) { throw new \DomainException('You already asked to cancel this leave.'); }
      if ($why === '') { throw new \DomainException('This leave is approved. Give the reason for HR.'); } }
    $dates = LeaveChanges::range($lr['start_date'], $lr['end_date'], (bool) $lr['half_day']);
    $r = ['request' => ['id' => $id, 'type' => $lr['type_name'], 'dates' => $dates, 'days' => (float) $lr['days'], 'status' => $lr['status'], 'url' => absolute_url(LeaveChanges::url($id))], '_entity' => ['leave_request', $id], '_refs' => ['request' => $id], '_subject' => $lr['type_name'],
      '_card' => [['Leave', null, $lr['type_name']], ['Dates', null, $dates], ['Status now', null, ucfirst($lr['status'])], ['Reason', null, $now ? '' : $why], ['What happens', null, $now ? 'It is cancelled at once.' : 'HR is asked. The leave stays approved until they agree.']]];
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => ($now ? 'Cancel your ' : 'Ask HR to cancel your ').$lr['type_name'].' ('.$dates.').'] + $r + self::next('cancel_leave'); }
    if ($now) { $msg = LeaveChanges::cancelOwn($id, $u); Audit::log('hr.leave.cancel', 'leave_request', $id); $r['request']['status'] = 'cancelled'; }
    else { LeaveChanges::requestCancel($id, $why, $u); $msg = 'Cancellation requested. Your leave stays approved until HR agrees.'; }
    return ['ok' => true, 'message' => $msg] + $r; }

  private static function m_update_time_entry(array $u, array $a): array {
    $uid = (int) $u['id']; $eid = (int) trim(A::s($a, 'entry', 20), ' #');
    if (!$eid) {
      $day = A::s($a, 'date', 20) ?: date('Y-m-d'); $at = A::s($a, 'at', 5);
      if (!\Core\Validator::isDate($day)) { throw new \DomainException('date must be a day (YYYY-MM-DD).'); }
      $rows = DB::all('SELECT te.id, te.started_at, te.ended_at, p.name AS project FROM time_entries te LEFT JOIN projects p ON p.id=te.project_id WHERE te.user_id=? AND te.is_running=0 AND te.started_at>=? AND te.started_at<? ORDER BY te.started_at LIMIT 60', [$uid, $day.' 00:00:00', date('Y-m-d', strtotime($day.' +1 day')).' 00:00:00']);
      $hit = preg_match('/^\d{2}:\d{2}$/', $at) ? array_values(array_filter($rows, static fn ($r) => substr($r['started_at'], 0, 16) <= "$day $at" && $r['ended_at'] > "$day $at:00")) : $rows;
      if (count($hit) !== 1) { throw new \DomainException($rows ? 'Which entry of '.fdate($day).'? '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.substr($r['started_at'], 11, 5).'-'.substr((string) $r['ended_at'], 11, 5).($r['project'] ? ' '.$r['project'] : ''), $rows)).'.' : 'You have no finished time entry on '.fdate($day).'.'); }
      $eid = (int) $hit[0]['id']; }
    $get = static fn () => DB::first('SELECT te.*, p.name AS project, t.title AS task FROM time_entries te LEFT JOIN projects p ON p.id=te.project_id LEFT JOIN tasks t ON t.id=te.task_id WHERE te.id=? AND te.user_id=?', [$eid, $uid]);
    $e = $get() ?? throw new \DomainException('You have no time entry #'.$eid.'.');
    if ($e['is_running'] || !$e['ended_at']) { throw new \DomainException('This entry is still being tracked. End or pause tracking in the desktop app first.'); }
    if (!array_diff_key($a, ['entry' => 1, 'date' => 1, 'at' => 1])) { throw new \DomainException('Nothing to change: give start_time, end_time, project, task, description or billable.'); }
    $pid = (string) $e['project_id']; $tid = (string) $e['task_id'];
    if (array_key_exists('project', $a)) { $new = self::blank($a, 'project') ? '' : (string) A::project($u, $a['project'])['id']; if ($new !== $pid) { $tid = ''; } $pid = $new; }
    if (array_key_exists('task', $a)) { if (self::blank($a, 'task')) { $tid = ''; } else { $t = WriteTools::task($u, $a['task']); $tid = (string) $t['id']; $pid = (string) $t['project_id']; } }
    $msg = self::act([TimeController::class, 'updateEntry'], [$eid], ['date' => substr($e['started_at'], 0, 10), 'start_time' => A::s($a, 'start_time', 5) ?: substr($e['started_at'], 11, 5), 'end_time' => A::s($a, 'end_time', 5) ?: substr($e['ended_at'], 11, 5), 'duration' => '', 'project_id' => $pid, 'task_id' => $tid,
      'description' => array_key_exists('description', $a) ? A::s($a, 'description', 600) : (string) $e['description'], 'billable' => isset($a['billable']) ? A::flag($a['billable']) : (string) (int) $e['billable']]);
    $n = $get(); $card = []; $time = static fn (array $x): string => ftime($x['started_at']).' to '.ftime($x['ended_at']);
    foreach (['Time' => [$time($e), $time($n)], 'Project' => [$e['project'], $n['project']], 'Task' => [$e['task'], $n['task']], 'Note' => [$e['description'], $n['description']], 'Billable' => [$e['billable'] ? 'Yes' : 'No', $n['billable'] ? 'Yes' : 'No']] as $k => [$x, $y]) { if ((string) $x !== (string) $y) { $card[] = [$k, $x ?: 'none', $y ?: 'none']; } }
    if ($card && $n['status'] === 'pending') { $card[] = ['Approval', null, 'Waits for approval']; }
    return ['ok' => true, 'message' => $msg, 'entry' => ['id' => $eid, 'start' => $n['started_at'], 'end' => $n['ended_at'], 'hours' => round($n['duration_seconds'] / 3600, 2), 'project' => $n['project'], 'task' => $n['task'], 'status' => $n['status'] === 'pending' ? 'waiting for approval' : 'counted'], 'url' => absolute_url('/time/daily?date='.substr($n['started_at'], 0, 10)), '_entity' => ['time_entry', $eid], '_refs' => ['entry' => $eid], '_subject' => fdate($e['started_at']).', '.$time($e), '_card' => $card]; }

  /* ---------- quotations and payments ---------- */

  private static function m_mark_quotation(array $u, array $a): array {
    $d = A::doc($u, 'quotation', $a['quotation'] ?? ''); $id = (int) $d['id']; $st = A::s($a, 'status');
    if (!in_array($st, ['accepted', 'rejected'], true)) { throw new \DomainException('status must be accepted or rejected.'); }
    if ($d['invoice_id']) { throw new \DomainException('Quotation '.$d['number'].' is already converted to an invoice.'); }
    if ($d['status'] === $st) { throw new \DomainException('Quotation '.$d['number'].' is already '.$st.'.'); }
    $r = self::docCard($d, 'quotation', [['Status', ucfirst($d['status']), ucfirst($st)]]);
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => 'Mark quotation '.$d['number'].' as '.$st.'. Nobody is e-mailed.', 'quotation' => A::docOut($u, 'quotation', $id, false)] + $r + self::next('mark_quotation'); }
    self::act([QuotationController::class, 'status'], [$id], ['status' => $st]);
    return ['ok' => true, 'message' => 'Quotation '.$d['number'].' marked as '.$st.'.', 'quotation' => A::docOut($u, 'quotation', $id, false)] + $r; }

  private static function m_convert_quotation(array $u, array $a): array {
    $d = A::doc($u, 'quotation', $a['quotation'] ?? ''); $id = (int) $d['id'];
    if ($d['invoice_id']) { throw new \DomainException('Quotation '.$d['number'].' is already converted to an invoice.'); }
    if ($d['status'] !== 'accepted') { throw new \DomainException('Only accepted quotations can be converted to an invoice. Mark '.$d['number'].' as accepted first.'); }
    $r = self::docCard($d, 'quotation', [['What happens', null, 'A draft invoice is created. Nothing is sent.']]);
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => 'Create a draft invoice of '.A::amount($d['total'], $d['currency']).' from quotation '.$d['number'].'. Nothing is sent.', 'quotation' => A::docOut($u, 'quotation', $id, false)] + $r + self::next('convert_quotation'); }
    self::act([QuotationController::class, 'convert'], [$id], []);
    $inv = (int) DB::value('SELECT invoice_id FROM quotations WHERE id=?', [$id]);
    return ['ok' => true, 'message' => 'Draft invoice created from quotation '.$d['number'].'. Review it before you send it.', 'invoice' => A::docOut($u, 'invoice', $inv, false), '_entity' => ['invoice', $inv]] + $r; }

  private static function m_record_payment(array $u, array $a): array {
    $d = A::doc($u, 'invoice', $a['invoice'] ?? ''); $id = (int) $d['id'];
    $bal = round((float) $d['total'] - (float) $d['amount_paid'], 2); $day = A::s($a, 'paid_on', 20) ?: date('Y-m-d'); $how = A::s($a, 'method');
    if ($d['status'] === 'cancelled') { throw new \DomainException('Invoice '.$d['number'].' is cancelled.'); }
    if ($bal <= 0) { throw new \DomainException('Invoice '.$d['number'].' is already paid.'); }
    $amt = isset($a['amount']) ? (is_numeric($a['amount']) ? round((float) $a['amount'], 2) : 0.0) : $bal;
    if ($amt <= 0 || $amt > $bal + 0.004) { throw new \DomainException('The amount must be between 0.01 and the balance due of '.A::amount($bal, $d['currency']).'.'); }
    if (!isset(Finance::METHODS[$how])) { throw new \DomainException('method must be one of: '.implode(', ', array_keys(Finance::METHODS)).'.'); }
    if (!\Core\Validator::isDate($day) || $day > date('Y-m-d')) { throw new \DomainException('Give the day of the payment, not in the future (YYYY-MM-DD).'); }
    $ref = A::s($a, 'reference', 120); $note = A::s($a, 'note', 500);
    $r = self::docCard($d, 'invoice', [['Received', null, A::amount($amt, $d['currency'])], ['Paid on', null, fdate($day)], ['Method', null, Finance::METHODS[$how]], ['Reference', null, $ref], ['Note', null, $note], ['Still due after', null, A::amount($bal - $amt, $d['currency'])]]);
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => 'Record '.A::amount($amt, $d['currency']).' received on '.fdate($day).' for invoice '.$d['number'].'. '.A::amount($bal - $amt, $d['currency']).' stays due.', 'invoice' => A::docOut($u, 'invoice', $id, false)] + $r + self::next('record_payment'); }
    self::act([InvoiceController::class, 'recordPayment'], [$id], ['amount' => (string) $amt, 'paid_on' => $day, 'method' => $how, 'reference' => $ref, 'note' => $note]);
    $out = A::docOut($u, 'invoice', $id, false);
    return ['ok' => true, 'message' => 'Payment of '.A::amount($amt, $d['currency']).' recorded. Invoice '.$d['number'].' is now '.str_replace('_', ' ', (string) $out['status']).'.', 'invoice' => $out] + $r; }

  private static function docCard(array $d, string $kind, array $lines): array {
    return ['_entity' => [$kind, (int) $d['id']], '_refs' => [$kind => (int) $d['id']], '_subject' => $d['number'], '_card' => [[ucfirst($kind), null, $d['number']], ['Client', null, (string) ($d['client_company'] ?: $d['client_name'])], ['Total', null, A::amount($d['total'], $d['currency'])], ...$lines]]; }

  /* ---------- notes ---------- */

  private static function m_create_note(array $u, array $a): array {
    if (Auth::impersonator()) { throw new \DomainException('Personal notes can only be written by the person themselves.'); }
    [$title, $text] = self::text($a);
    [$id] = NoteStore::create((int) $u['id'], $title, Html::paragraphs($text));
    return ['ok' => true, 'message' => 'Note saved. Only you can read it.', 'note' => ['id' => $id, 'title' => $title, 'url' => absolute_url('/notes/'.$id)], '_entity' => ['note', $id], '_subject' => $title, '_card' => [['Note', null, $title], ['Text', null, $text], ['Who can read it', null, 'Only you']]]; }

  private static function m_create_team_note(array $u, array $a): array {
    [$title, $text] = self::text($a); $aud = A::s($a, 'audience'); $all = Notices::people($u); $to = [];
    if (!in_array($aud, ['team', 'people', 'all'], true)) { throw new \DomainException('audience must be team, people or all.'); }
    if ($aud === 'all' && !Notices::manages($u)) { throw new \DomainException('You can write team notes for your own team only.'); }
    if ($aud === 'people') {
      foreach (A::listArg($a, 'people') as $x) {
        $hit = array_filter($all, static fn ($n, $k) => (string) $k === $x || strcasecmp($n, $x) === 0, ARRAY_FILTER_USE_BOTH) ?: array_filter($all, static fn ($n) => stripos($n, $x) === 0 || stripos($n, ' '.$x) !== false);
        if (!$hit && str_contains($x, '@') && $all) { $hit = array_intersect_key($all, [(int) DB::value('SELECT id FROM users WHERE email=?', [$x]) => 1]); }
        if (count($hit) !== 1) { throw new \DomainException($hit ? 'More than one person matches "'.$x.'": '.implode(', ', array_slice($hit, 0, 8)).'.' : 'You cannot write a team note for "'.$x.'".'); }
        $to += $hit; }
      if (!$to) { throw new \DomainException('Name the people the note is for.'); } }
    else {
      $ids = array_diff(Notices::recipients(['id' => 0, 'audience' => $aud, 'created_by' => (int) $u['id']]), [(int) $u['id']]);
      if (!$ids) { throw new \DomainException('Nobody would get this note.'); }
      $to = DB::pairs('SELECT id, name FROM users WHERE id IN '.DB::in($ids).' ORDER BY name', array_values($ids)); }
    $tell = !array_key_exists('notify', $a) || A::flag($a['notify']) === '1'; $pin = A::flag($a['pinned'] ?? false) === '1';
    $for = $aud === 'all' ? 'Everyone ('.count($to).')' : implode(', ', array_slice($to, 0, 20)).(count($to) > 20 ? ' and '.(count($to) - 20).' more' : '');
    $r = ['_subject' => $title, '_card' => [['Team note', null, $title], ['For', null, $for], ['Text', null, $text], ['Pinned', null, $pin ? 'Yes' : ''], ['Notification', null, $tell ? '' : 'Nobody is told']]];
    if (!A::confirmed($a)) { return ['preview' => true, 'will' => 'Publish the team note "'.$title.'" for '.$for.($tell ? ' and tell them.' : ', without telling them.'), 'recipients' => count($to)] + $r + self::next('create_team_note'); }
    $last = (int) DB::value('SELECT MAX(id) FROM notices');
    $msg = self::act([NoticeController::class, 'store'], [], ['title' => $title, 'audience' => $aud, 'body' => Html::paragraphs($text), 'people' => $aud === 'people' ? array_map('strval', array_keys($to)) : [], 'pinned' => $pin ? '1' : '', 'notify' => $tell ? '1' : '']);
    $id = (int) DB::value('SELECT MAX(id) FROM notices WHERE created_by=? AND id>?', [(int) $u['id'], $last]);
    return ['ok' => true, 'message' => $msg, 'team_note' => ['id' => $id, 'title' => $title, 'url' => absolute_url('/notices/'.$id)], '_entity' => ['notice', $id]] + $r; }

  /** [title, text] of a note, both needed. */
  private static function text(array $a): array {
    $t = A::s($a, 'title', 190); $x = A::s($a, 'text', 20100);
    if ($t === '' || $x === '') { throw new \DomainException('Give a title and the text.'); }
    return [$t, $x]; } }
