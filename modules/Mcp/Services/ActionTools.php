<?php
namespace Modules\Mcp\Services;
use Core\{Audit, DB, Gate, HttpException, RateLimiter, Request, Response, ValidationException};
use Modules\Ai\Services\Scope;
use Modules\Crm\Services\{ClientAccess, Clients, Documents, Finance};
use Modules\Hr\Services\{HrAccess, LeaveChanges, LeaveService};
use Modules\Meetings\Services\{MeetingAccess, MeetingService, Parser, Schedule};
use Modules\Projects\Services\{Milestones, ProjectAccess as PA, ProjectService as PS, ProjectWrite};
use Modules\Todos\Services\Todos;

/**
 * More write tools of the MCP server (projects, clients, milestones, draft quotations & invoices and sending them, to-dos, meetings, leave).
 * Each runs the service (or, for projects, the controller action) the web app uses, as the token's user, so permissions, record-level access,
 * validation, totals, notifications and module audit rows are exactly those of the browser. Sending documents and deciding leave are two-step:
 * confirm=false (default) previews and changes nothing. No deletes. Every change: permission check, the shared per-user MCP write limit,
 * an mcp.write audit row with source "mcp", ids and absolute links in the result.
 */
final class ActionTools {
  /** Two-step tools: without confirm=true they only preview (no limit hit, no audit row). */
  private const CONFIRM = ['send_quotation', 'send_invoice', 'decide_leave'];
  private const CLIENT_STATUSES = ['lead', 'active', 'on_hold', 'inactive'];
  /** Client fields the tools accept => max length. */
  private const CLIENT_ARGS = ['company' => 190, 'name' => 150, 'email' => 190, 'phone' => 30, 'status' => 20, 'industry' => 120, 'city' => 100, 'country' => 100, 'source' => 100, 'notes' => 5100];
  private const CLIENT_COLS = ['name', 'company', 'email', 'phone', 'whatsapp', 'website', 'industry', 'address', 'city', 'state', 'country', 'postal_code', 'tax_id', 'status', 'source', 'notes', 'currency'];

  /** name => [title, description, properties, required, available fn(array $u): bool, destructive] */
  private static function defs(): array {
    $str = static fn (string $d, int $max = 190) => ['type' => 'string', 'maxLength' => $max, 'description' => $d];
    $date = static fn (string $d) => ['type' => 'string', 'description' => $d.' (YYYY-MM-DD).'];
    $client = $str('Client id, name or company.');
    $project = $str('Project id, code or name.');
    $confirm = ['type' => 'boolean', 'default' => false, 'description' => 'false (default): preview only, nothing changes. true: do it. Use true only after the user approved the preview.'];
    $items = ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'description' => 'Line items; totals are computed by Niyanta.', 'items' => ['type' => 'object', 'properties' => ['description' => ['type' => 'string', 'maxLength' => 500], 'qty' => ['type' => 'number', 'exclusiveMinimum' => 0], 'rate' => ['type' => 'number', 'minimum' => 0, 'description' => 'Unit price.'], 'tax' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => 'Tax % (default: the workspace default tax rate).']], 'required' => ['description', 'qty', 'rate'], 'additionalProperties' => false]];
    $doc = static fn (string $kind) => ['client' => $client, 'project' => $str('Optional project of that client (id, code or name), or "none".'), 'title' => $str('Title.'), 'items' => $items, 'issue_date' => $date('Issue date, default today'),
      ...($kind === 'invoice' ? ['due_date' => $date('Due date, default the workspace payment term')] : ['valid_until' => $date('Valid until, default 30 days after the issue date')]),
      'currency' => ['type' => 'string', 'pattern' => '^[A-Za-z]{3}$', 'description' => 'ISO code such as INR or USD (default: the workspace currency).'], 'discount' => ['type' => 'number', 'minimum' => 0, 'description' => 'Discount amount (not %).'], 'notes' => $str('Notes printed on the document.', 5000), 'terms' => $str('Terms (default: the workspace terms).', 5000)];
    $team = static fn (string $d) => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string'], 'description' => $d];
    $clientProps = ['company' => $str('Company name.'), 'name' => $str('Contact person (default: the company name).', 150), 'email' => $str('E-mail.'), 'phone' => $str('Phone, e.g. +91 98765 43210.', 30), 'status' => ['type' => 'string', 'enum' => self::CLIENT_STATUSES],
      'industry' => $str('Industry.', 120), 'city' => $str('City.', 100), 'country' => $str('Country.', 100), 'source' => $str('Lead source (referral, website...).', 100), 'notes' => $str('Notes.', 5000), 'account_team' => $team('The complete account team (names, e-mails or ids of colleagues who look after the client); replaces the current one.')];
    $msProps = ['title' => $str('Milestone title.'), 'due_date' => $date('Due date'), 'status' => ['type' => 'string', 'enum' => array_keys(Milestones::STATUSES)], 'description' => $str('Description.', 5000)];
    $proj = static fn (array $u) => feature_on('projects') && Scope::can('projects.manage', $u);
    $crm = static fn (array $u) => feature_on('clients') && Scope::can('crm.clients.view', $u) && Scope::can('crm.clients.manage', $u);
    $quote = static fn (array $u) => feature_on('quotations') && Scope::can('crm.quotations.view', $u) && Scope::can('crm.quotations.manage', $u);
    $inv = static fn (array $u) => feature_on('invoices') && Scope::can('crm.finance.view', $u) && Scope::can('crm.finance.manage', $u);
    $todo = static fn (array $u) => feature_on('todos') && (Scope::can('todos.use', $u) || Scope::can('todos.assign', $u) || Scope::can('todos.assign_all', $u));
    return [
      'create_project' => ['Create project', 'Create a project (a client and services are optional). The manager defaults to the user and must be someone allowed to manage projects; team members are notified. The ready tasks of the services are created with people and dates. Returns the project with its link.', ['name' => $str('Project name (optional with a service: "<Client> – <Service>").'), 'client' => $client, 'manager' => $str('Project manager: name, email or "me" (default me).'), 'services' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string'], 'description' => 'Services catalogue ids or names.'], 'ready_tasks' => ['type' => 'boolean', 'description' => 'false: without the ready tasks of the services.'], 'start_date' => $date('Start date, default today'), 'deadline' => $date('Deadline'), 'priority' => ['type' => 'string', 'enum' => array_keys(PS::PRIORITIES)], 'status' => ['type' => 'string', 'enum' => array_keys(PS::STATUSES)], 'billing_type' => ['type' => 'string', 'enum' => array_keys(PS::BILLING)], 'description' => $str('Description.', 20000), 'scope' => $str('Scope of the work.', 20000), 'deliverables' => $str('Deliverables, one per line.', 20000), 'estimated_hours' => ['type' => 'number', 'minimum' => 0], 'team' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string'], 'description' => 'Team members: names or emails.']], [], $proj, false],
      'create_client' => ['Create client', 'Add a client (default status lead, the user on the account team). Refused when a client with the same company or e-mail exists (then use update_client).', $clientProps, [], $crm, false],
      'update_client' => ['Update client', 'Change a client the user can see: company, contact, status, notes and its account team (the colleagues assigned to it). Only the fields given change; an empty value clears an optional field. For several clients or people at once use assign_people.', ['client' => $client] + $clientProps + ['add_team' => $team('Colleagues to assign to the client (add to its account team).'), 'remove_team' => $team('Colleagues to take off its account team.')], ['client'], $crm, true],
      'create_milestone' => ['Create milestone', 'Add a milestone to a project the user may manage.', ['project' => $project] + $msProps, ['project', 'title'], $proj, false],
      'update_milestone' => ['Update milestone', 'Change a milestone of a project the user may manage. Only the fields given change; an empty due_date clears it.', ['milestone' => $str('Milestone id or exact title.'), 'project' => $str('Project (to tell milestones with the same title apart).')] + $msProps, ['milestone'], $proj, true],
      'create_quotation' => ['Create quotation', 'Create a DRAFT quotation for a client the user can see. Nothing is sent: use send_quotation.', $doc('quotation'), ['client', 'items'], $quote, false],
      'update_quotation' => ['Update quotation', 'Change a DRAFT quotation (id or number). Only the fields given change; items, when given, replace all lines.', ['quotation' => $str('Quotation id or number.')] + $doc('quotation'), ['quotation'], $quote, true],
      'send_quotation' => ['Send quotation', 'Mark a draft quotation as sent, as the web app\'s "Mark as sent". Step 1 (confirm=false) previews; step 2 (confirm=true) does it.', ['quotation' => $str('Quotation id or number.'), 'confirm' => $confirm], ['quotation'], $quote, true],
      'create_invoice' => ['Create invoice', 'Create a DRAFT invoice for a client the user can see. Nothing is sent: use send_invoice.', $doc('invoice'), ['client', 'items'], $inv, false],
      'update_invoice' => ['Update invoice', 'Change a DRAFT invoice (id or number). Only the fields given change; items, when given, replace all lines.', ['invoice' => $str('Invoice id or number.')] + $doc('invoice'), ['invoice'], $inv, true],
      'send_invoice' => ['Send invoice', 'Send an invoice as the web app does: without email_to it marks a draft as sent ("Mark as sent"); with email_to it e-mails the client a secure PDF link ("E-mail invoice", a draft becomes sent). Step 1 (confirm=false) previews; step 2 (confirm=true) does it.', ['invoice' => $str('Invoice id or number.'), 'email_to' => $str('Optional recipient e-mail, or "client" for the client\'s own address.'), 'message' => $str('Optional message in the e-mail.', 2000), 'confirm' => $confirm], ['invoice'], $inv, true],
      'create_todo' => ['Create to-do', 'Create a one-time task (Tasks & routines, no project) for the user or someone they may assign tasks to (direct reports, or anyone for HR).', ['title' => $str('Title.', 255), 'description' => $str('Description.', 5000), 'assignee' => $str('"me" (default), or a name or email.'), 'due_date' => $date('Due date'), 'start_date' => $date('Start date'), 'priority' => ['type' => 'string', 'enum' => array_keys(Todos::PRIORITIES)], 'estimated_hours' => ['type' => 'number', 'minimum' => 0]], ['title'], $todo, false],
      'complete_todo' => ['Complete to-do', 'Tick off a to-do the user can see (their own, or one they assigned).', ['todo' => $str('To-do id or exact title.', 255)], ['todo'], $todo, false],
      'add_meeting' => ['Add meeting', 'Log a meeting. With notes (transcript or notes text) it goes through the meeting pipeline: logged on the client / project (AI summary when on), or kept in To sort when none is given or recognised. Without notes it plans the meeting on the client or project (needs permission to write client logs), or as an internal meeting with the attendees; they are told.', ['title' => $str('Title.'), 'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM (24 h).'], 'duration_min' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'description' => 'Minutes (planned meetings: 15, 30, 45, 60, 90, 120 or 180).'], 'client' => $client, 'project' => $project, 'notes' => ['type' => 'string', 'maxLength' => MeetingService::MAX_TEXT, 'description' => 'Transcript or notes text.'], 'attendees' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string'], 'description' => 'Planned meeting: team members to invite (names or e-mails).'], 'agenda' => $str('Planned meeting: agenda.', 5000), 'join_url' => $str('Planned meeting: link to join (https://...).', 1000)], ['title'], static fn (array $u) => feature_on('meetings') && Scope::can('meetings.use', $u), false],
      'apply_leave' => ['Apply for leave', 'Request leave for the user (their own only). Notice, balance and policy rules are those of the leave form; types without approval are booked at once.', ['leave_type' => $str('Leave type id, name or code.'), 'from' => $date('First day'), 'to' => $date('Last day, default the first day'), 'half_day' => ['type' => 'boolean'], 'reason' => $str('Reason.', 1000)], ['leave_type', 'from'], static fn (array $u) => feature_on('leave') && Scope::can('hr.leave.request', $u), false],
      'decide_leave' => ['Decide leave request', 'Approve or reject a pending leave request the user may decide (HR and Super Admins only, never their own). Step 1 (confirm=false) previews the person, dates, days and balance after; step 2 (confirm=true) decides and notifies them. Rejecting needs a note.', ['request' => $str('Leave request id.', 20), 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'note' => $str('Note to the employee (required to reject).', 500), 'confirm' => $confirm], ['request', 'decision'], static fn (array $u) => feature_on('leave') && Scope::can('hr.leave.approve', $u) && HrAccess::seesAllLeave($u), true],
    ]; }

  public static function exists(string $name): bool { return isset(self::defs()[$name]); }

  /** MCP tool definitions available to $u (hidden when the module / feature is off or the permission is missing). */
  public static function forUser(array $u): array {
    $out = [];
    foreach (self::defs() as $name => [$title, $desc, $props, $req, $ok, $destructive]) {
      if (WriteTools::exists($name) || !$ok($u)) { continue; }
      $out[] = ['name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $req, 'additionalProperties' => false],
        'annotations' => ['title' => $title, 'readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => str_starts_with($name, 'update_'), 'openWorldHint' => $name === 'send_invoice']]; }
    return $out; }

  /** Run a tool. Returns [json text, is error]. */
  public static function run(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    $preview = in_array($name, self::CONFIRM, true) && !self::confirmed($args);
    if (!$d || !$d[4]($u)) { $r = ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    elseif (!$preview && !RateLimiter::hit('mcp-write:'.$u['id'], Mcp::perHour(), 3600)) { $r = ['error' => 'Limit reached: AI apps may make '.Mcp::perHour().' changes per hour for you. Try again later.']; }
    else { $r = self::exec($u, $name, $args); }
    $ok = !isset($r['error']);
    [$type, $id] = $r['_entity'] ?? [null, null]; unset($r['_entity'], $r['_unexpected']);
    if (!$preview) { Audit::log('mcp.write', $type, $id, ['tool' => $name, 'source' => 'mcp', 'client' => mb_substr((string) ($u['mcp_client'] ?? ''), 0, 100), 'ok' => $ok] + ($ok ? [] : ['error' => mb_substr((string) $r['error'], 0, 300)]), (int) $u['id']); }
    return [(string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION), !$ok]; }

  /** The change itself with its permission check, without limit and audit (see WriteTools::exec). */
  public static function exec(array $u, string $name, array $args): array {
    $d = self::defs()[$name] ?? null;
    if (!$d || !$d[4]($u)) { return ['error' => 'Not permitted: your role cannot use '.$name.'.']; }
    $m = 'a_'.$name;
    try { return self::$m($u, array_intersect_key($args, $d[2])); }
    catch (ValidationException $e) { return ['error' => implode(' ', array_map('strval', $e->errors))]; }
    catch (HttpException $e) { return ['error' => $e->getMessage() ?: 'The request was refused.']; }
    catch (\Core\AlreadyDone $e) { return ['ok' => true, 'already_done' => $e->getMessage()]; }
    catch (\DomainException|\InvalidArgumentException $e) { return ['error' => $e->getMessage()]; }
    /* _unexpected: part of it may be saved already, so the chat offers no retry */
    catch (\Throwable $e) { $ref = substr(bin2hex(random_bytes(4)), 0, 8); error_log("[$ref] MCP $name: ".$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); return ['error' => 'The change could not be completed (reference '.$ref.'). Check it in Niyanta before trying again.', '_unexpected' => true]; } }

  /* ---------- projects ---------- */

  private static function a_create_project(array $u, array $a): array {
    $client = self::s($a, 'client', 190) !== '' ? self::anyClient($a['client']) : null;
    $mgr = self::projectManager($u, self::s($a, 'manager', 190) !== '' ? $a['manager'] : 'me');
    $svc = [];
    foreach (self::listArg($a, 'services') as $ref) { $s = self::service($ref); $svc[(int) $s['id']] = $s; }
    $team = [];
    foreach (self::listArg($a, 'team') as $ref) { $p = self::person($u, $ref); $team[(int) $p['id']] = $p['name']; }
    if (self::s($a, 'name') === '' && !$svc) { throw new \DomainException('Give the project a name (or a service to name it after).'); }
    $first = $svc ? reset($svc) : null;
    $in = ['name' => self::s($a, 'name', 200), 'client_id' => $client ? (string) $client['id'] : '', 'manager_id' => (string) $mgr['id'], 'service_ids' => array_keys($svc), 'ready_tasks' => self::flag($a['ready_tasks'] ?? true),
      'start_date' => self::s($a, 'start_date') ?: date('Y-m-d'), 'deadline' => self::s($a, 'deadline'), 'priority' => self::s($a, 'priority') ?: 'medium', 'status' => self::s($a, 'status') ?: 'active', 'billing_type' => self::s($a, 'billing_type') ?: 'fixed',
      'description' => self::s($a, 'description', 20100), 'scope' => self::s($a, 'scope', 20100), 'deliverables' => self::s($a, 'deliverables', 20100), 'estimated_hours' => self::s($a, 'estimated_hours', 20), 'color' => $first && in_array($first['color'], PS::COLORS, true) ? $first['color'] : array_rand(PS::SWATCHES), 'members' => array_map('strval', array_keys($team))];
    $id = ProjectWrite::create($in, (int) $u['id']);
    $p = DB::first('SELECT p.id, p.name, p.code, p.status, p.priority, p.start_date, p.deadline, p.billing_type, c.name AS client, m.name AS manager FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id WHERE p.id=?', [$id]) ?? ['id' => $id];
    return ['ok' => true, 'message' => 'Project created.', 'project' => $p + ['services' => array_values(array_column($svc, 'name')), 'team' => array_values($team), 'tasks' => $svc ? (int) DB::value('SELECT COUNT(*) FROM tasks WHERE project_id=?', [$id]) : 0, 'url' => absolute_url('/projects/'.$id)]] + ['_entity' => ['project', $id]]; }

  /* ---------- clients ---------- */

  private static function a_create_client(array $u, array $a): array {
    $in = ['tags' => '', 'managers' => [(int) $u['id']]];
    foreach (self::CLIENT_ARGS as $k => $max) { if (array_key_exists($k, $a)) { $in[$k] = self::s($a, $k, $max); } }
    if (($in['status'] ?? '') === '') { $in['status'] = 'lead'; }
    if (($in['name'] ?? '') === '') { $in['name'] = $in['company'] ?? ''; }
    if ($in['name'] === '') { throw new \DomainException('Give the company or the contact name.'); }
    if ($dup = self::duplicate($u, $in['company'] ?? '', $in['email'] ?? '', 0)) { return $dup; }
    if (array_key_exists('account_team', $a)) { $in['managers'] = self::accountTeam($u, [], $a); }
    $id = Clients::create($u, $in);
    return ['ok' => true, 'message' => 'Client created.', 'client' => self::clientOut($id), '_entity' => ['client', $id]]; }

  private static function a_update_client(array $u, array $a): array {
    $c = self::client($u, $a['client'] ?? '');
    $id = (int) $c['id'];
    $given = array_intersect_key($a, self::CLIENT_ARGS); $now = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$id]));
    $team = array_intersect_key($a, ['account_team' => 1, 'add_team' => 1, 'remove_team' => 1]) ? self::accountTeam($u, $now, $a) : $now;
    if (!$given && count($a) < 2) { throw new \DomainException('Nothing to change: give '.implode(', ', array_keys(self::CLIENT_ARGS)).', account_team, add_team or remove_team.'); }
    if (!$given) { return ['ok' => true, 'message' => Clients::setTeam($u, $id, $team) ? 'Updated account team.' : 'No change: the account team was already like this.', 'client' => self::clientOut($id), '_entity' => ['client', $id]]; }
    $row = DB::find('clients', $id);
    $in = array_map(static fn ($v) => $v === null ? '' : (string) $v, array_intersect_key($row, array_flip(self::CLIENT_COLS)));
    foreach ($given as $k => $_) { $in[$k] = self::s($a, $k, self::CLIENT_ARGS[$k]); }
    $in['tags'] = implode(', ', DB::column('SELECT t.name FROM client_tags ct JOIN tags t ON t.id=ct.tag_id WHERE ct.client_id=?', [$id]));
    $in['managers'] = $team;
    $co = isset($given['company']) && strcasecmp($in['company'], (string) $row['company']) !== 0 ? $in['company'] : '';
    $em = isset($given['email']) && strcasecmp($in['email'], (string) $row['email']) !== 0 ? $in['email'] : '';
    if ($dup = self::duplicate($u, $co, $em, $id)) { return $dup; }
    $changed = Clients::update($u, $row, $in); if (array_diff($team, $now) || array_diff($now, $team)) { $changed[] = 'account team'; }
    return ['ok' => true, 'message' => $changed ? 'Updated '.implode(', ', $changed).'.' : 'No change: the client already had these values.', 'client' => self::clientOut($id), '_entity' => ['client', $id]]; }

  /** Error result when another client has this company or e-mail (which one only when the user can see it), else null. */
  private static function duplicate(array $u, string $company, string $email, int $except): ?array {
    $d = Clients::duplicate($company, $email, $except);
    if (!$d) { return null; }
    if (!Scope::canSeeClient($u, (int) $d['id'])) { return ['error' => 'This client may already be in Niyanta with someone else. Ask an administrator before you add it.']; } /* neither who it is nor what matched */
    $what = $company !== '' && strcasecmp((string) $d['company'], $company) === 0 ? 'company "'.$company.'"' : 'e-mail '.$email;
    return ['error' => 'A client with the '.$what.' already exists (#'.$d['id'].' '.($d['company'] ?: $d['name']).'). Update it with update_client instead of adding a second one.', 'existing_client_id' => (int) $d['id'], 'url' => absolute_url('/clients/'.$d['id'])]; }

  private static function clientOut(int $id): array {
    $c = DB::first('SELECT id, name, company, email, phone, status, industry, city, country, source FROM clients WHERE id=?', [$id]) ?? ['id' => $id];
    return $c + ['account_team' => DB::column('SELECT u.name FROM client_managers cm JOIN users u ON u.id=cm.user_id WHERE cm.client_id=? ORDER BY u.name', [$id]), 'url' => absolute_url('/clients/'.$id)]; }

  /** User ids of a client's account team after account_team (complete list), add_team and remove_team. $now: the current ids. Only people who may look after clients can be added. */
  public static function accountTeam(array $u, array $now, array $a): array {
    $may = Clients::managerCandidates(); $me = (int) $u['id']; $all = ClientAccess::unrestricted($u);
    $add = static function (string $x) use ($u, $may, $now): int {
      $p = self::person($u, $x); $id = (int) $p['id'];
      if (!isset($may[$id]) && !in_array($id, $now, true)) { throw new \DomainException($p['name'].' cannot be on the account team of a client: that needs the Manager role or the right to manage clients (a Super Admin sets this in Users & Access).'); }
      return $id; };
    $ids = array_key_exists('account_team', $a) ? array_map($add, self::listArg($a, 'account_team')) : $now;
    if (!$all && array_key_exists('account_team', $a)) { $ids[] = $me; } /* like the form: who only sees assigned clients stays assigned */
    $ids = [...$ids, ...array_map($add, self::listArg($a, 'add_team'))];
    $off = array_map(static fn (string $x): int => (int) self::person($u, $x)['id'], self::listArg($a, 'remove_team'));
    if (!$all && in_array($me, $off, true)) { throw new \DomainException('You would no longer see this client yourself. Ask someone who sees all clients to take you off.'); }
    return array_values(array_unique(array_diff($ids, $off))); }

  /** Refuse a project manager whose role may not manage projects. */
  public static function projectManager(array $u, mixed $ref): array {
    $p = self::person($u, $ref);
    return Gate::allows('projects.manage', $p) ? $p : throw new \DomainException($p['name'].' cannot manage projects. Choose a project manager whose role may.'); }

  /* ---------- milestones ---------- */

  private static function a_create_milestone(array $u, array $a): array {
    $p = self::project($u, $a['project'] ?? '');
    if (!PA::canManageProject($u, (int) $p['id'])) { throw new \DomainException('You cannot add milestones to '.$p['name'].'.'); }
    $mid = Milestones::create((int) $p['id'], ['title' => self::s($a, 'title', 200), 'description' => self::s($a, 'description', 5100), 'due_date' => self::s($a, 'due_date'), 'status' => self::s($a, 'status') ?: 'pending', 'amount' => '']);
    return ['ok' => true, 'message' => 'Milestone added to '.$p['name'].'.', 'milestone' => self::milestoneOut($mid), '_entity' => ['project', (int) $p['id']]]; }

  private static function a_update_milestone(array $u, array $a): array {
    $m = self::milestone($u, $a['milestone'] ?? '', $a['project'] ?? '');
    if (!PA::canManageProject($u, (int) $m['project_id'])) { throw new \DomainException('You cannot change the milestones of '.$m['project'].'.'); }
    $fields = array_intersect_key($a, array_flip(['title', 'due_date', 'status', 'description']));
    if (!$fields) { throw new \DomainException('Nothing to change: give title, due_date, status or description.'); }
    $in = ['title' => (string) $m['title'], 'description' => (string) ($m['description'] ?? ''), 'due_date' => (string) ($m['due_date'] ?? ''), 'status' => (string) $m['status'], 'amount' => $m['amount'] === null ? '' : (string) $m['amount']];
    foreach (['title' => 200, 'description' => 5100, 'due_date' => 20, 'status' => 20] as $k => $max) { if (array_key_exists($k, $fields)) { $in[$k] = self::s($a, $k, $max); } }
    Milestones::update($m, $in);
    return ['ok' => true, 'message' => 'Updated '.implode(', ', array_keys($fields)).'.', 'milestone' => self::milestoneOut((int) $m['id']), '_entity' => ['project', (int) $m['project_id']]]; }

  /** A milestone of a visible project by id or exact title (optionally within one project). */
  private static function milestone(array $u, mixed $ref, mixed $project): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the milestone (id or exact title).'); }
    $pid = is_scalar($project) && trim((string) $project) !== '' ? (int) self::project($u, $project)['id'] : 0;
    $p = []; $w = Scope::where(Scope::projectIds($u), 'm.project_id', $p);
    $rows = DB::all('SELECT m.*, pr.name AS project FROM milestones m JOIN projects pr ON pr.id=m.project_id WHERE '.(ctype_digit($q) ? 'm.id=?' : 'm.title=?').($pid ? ' AND m.project_id='.$pid : '').$w.' ORDER BY m.id DESC LIMIT 6', [ctype_digit($q) ? (int) $q : $q, ...$p]);
    if (count($rows) === 1) { return $rows[0]; }
    throw new \DomainException($rows ? 'More than one milestone is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' in '.$r['project'], $rows)).'.' : 'No milestone "'.$q.'" in the projects you can see.'); }

  private static function milestoneOut(int $id): array {
    $m = DB::first('SELECT m.id, m.title, m.status, m.due_date, m.project_id, p.name AS project FROM milestones m JOIN projects p ON p.id=m.project_id WHERE m.id=?', [$id]) ?? ['id' => $id, 'project_id' => 0];
    return $m + ['url' => absolute_url('/projects/'.$m['project_id'].'?tab=milestones')]; }

  /* ---------- quotations & invoices ---------- */

  private static function a_create_quotation(array $u, array $a): array { return self::createDoc($u, 'quotation', $a); }
  private static function a_create_invoice(array $u, array $a): array { return self::createDoc($u, 'invoice', $a); }
  private static function a_update_quotation(array $u, array $a): array { return self::updateDoc($u, 'quotation', $a); }
  private static function a_update_invoice(array $u, array $a): array { return self::updateDoc($u, 'invoice', $a); }

  private static function createDoc(array $u, string $kind, array $a): array {
    $c = self::client($u, $a['client'] ?? '');
    if ($c['status'] === 'inactive') { throw new \DomainException($c['name'].' is inactive. Make the client active first.'); }
    $inv = $kind === 'invoice'; $end = $inv ? 'due_date' : 'valid_until';
    $issue = self::s($a, 'issue_date') ?: date('Y-m-d');
    $days = $inv ? max(0, (int) setting('crm.invoice_due_days', 15)) : 30;
    $in = ['client_id' => (string) $c['id'], 'project_id' => self::docProject($u, $c, $a), 'issue_date' => $issue, $end => array_key_exists($end, $a) ? self::s($a, $end) : (($t = strtotime($issue.' +'.$days.' days')) ? date('Y-m-d', $t) : ''),
      'title' => self::s($a, 'title', 200), 'currency' => self::s($a, 'currency', 10), 'discount' => self::s($a, 'discount', 20), 'notes' => self::s($a, 'notes', 5100), 'terms' => array_key_exists('terms', $a) ? self::s($a, 'terms', 5100) : (string) setting($inv ? 'crm.invoice_terms' : 'crm.quotation_terms', ''), 'items' => self::items($a['items'] ?? null)];
    $id = Documents::create($u, $kind, $in);
    return ['ok' => true, 'message' => ucfirst($kind).' created as a draft. Nothing was sent.', $kind => self::docOut($u, $kind, $id), '_entity' => [$kind, $id]]; }

  private static function updateDoc(array $u, string $kind, array $a): array {
    $inv = $kind === 'invoice'; $end = $inv ? 'due_date' : 'valid_until';
    $doc = self::doc($u, $kind, $a[$kind] ?? '');
    $id = (int) $doc['id'];
    if ($doc['status'] !== 'draft' || (!$inv && $doc['invoice_id'])) { throw new \DomainException(ucfirst($kind).' '.$doc['number'].' is '.(!$inv && $doc['invoice_id'] ? 'converted to an invoice' : $doc['status']).': here you can only change drafts.'); }
    $fields = array_keys(array_diff_key($a, [$kind => 1]));
    if (!$fields) { throw new \DomainException('Nothing to change: give client, project, title, items, issue_date, '.$end.', currency, discount, notes or terms.'); }
    $c = ['id' => (int) $doc['client_id'], 'name' => $doc['client_company'] ?: $doc['client_name']];
    if (self::s($a, 'client', 190) !== '') {
      $c = self::client($u, $a['client']);
      if ((int) $c['id'] !== (int) $doc['client_id'] && $c['status'] === 'inactive') { throw new \DomainException($c['name'].' is inactive. Make the client active first.'); } }
    $in = ['client_id' => (string) $c['id'], 'project_id' => self::docProject($u, $c, $a, (int) $c['id'] === (int) $doc['client_id'] ? (string) ($doc['project_id'] ?? '') : '')];
    foreach (['title' => 200, 'issue_date' => 20, $end => 20, 'currency' => 10, 'discount' => 20, 'notes' => 5100, 'terms' => 5100] as $k => $max) { $in[$k] = array_key_exists($k, $a) ? self::s($a, $k, $max) : (string) ($doc[$k] ?? ''); }
    $in['items'] = array_key_exists('items', $a) ? self::items($a['items']) : DB::all('SELECT description, quantity, unit_price, tax_rate FROM '.($inv ? 'invoice_items WHERE invoice_id' : 'quotation_items WHERE quotation_id').'=? ORDER BY position, id', [$id]);
    Documents::update($u, $kind, $doc, $in);
    return ['ok' => true, 'message' => 'Updated '.implode(', ', $fields).'. It is still a draft.', $kind => self::docOut($u, $kind, $id), '_entity' => [$kind, $id]]; }

  private static function a_send_quotation(array $u, array $a): array {
    $d = self::doc($u, 'quotation', $a['quotation'] ?? '');
    if ($d['invoice_id']) { throw new \DomainException('Quotation '.$d['number'].' was already converted to an invoice.'); }
    if ($d['status'] !== 'draft') { throw new \DomainException('Quotation '.$d['number'].' is already '.$d['status'].'.'); }
    $out = self::docOut($u, 'quotation', (int) $d['id'], false);
    if (!self::confirmed($a)) {
      return ['preview' => true, 'quotation' => $out, 'to' => ['client' => $out['client'], 'email' => Documents::contactEmail((int) $d['client_id'])],
        'will' => 'Mark quotation '.$d['number'].' ('.self::amount($d['total'], $d['currency']).') for '.$out['client'].' as Sent, as the "Mark as sent" button does. Niyanta does not e-mail quotations: share the PDF link with the client.', 'next' => 'Call send_quotation again with confirm=true once the user agrees.']; }
    Documents::quoteStatus($d, 'sent');
    return ['ok' => true, 'message' => 'Quotation '.$d['number'].' marked as sent. Share the PDF with the client.', 'quotation' => self::docOut($u, 'quotation', (int) $d['id'], false), '_entity' => ['quotation', (int) $d['id']]]; }

  private static function a_send_invoice(array $u, array $a): array {
    $d = self::doc($u, 'invoice', $a['invoice'] ?? '');
    $id = (int) $d['id'];
    $to = strtolower(self::s($a, 'email_to', 190));
    if ($to === 'client' && !($to = strtolower((string) Documents::contactEmail((int) $d['client_id'])))) { throw new \DomainException('No e-mail address is saved for this client. Give email_to.'); }
    if ($d['status'] === 'cancelled') { throw new \DomainException('Invoice '.$d['number'].' is cancelled and cannot be sent.'); }
    if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) { throw new \DomainException('email_to must be a valid e-mail.'); }
    if ($to === '' && $d['status'] !== 'draft') { throw new \DomainException('Invoice '.$d['number'].' is already '.$d['status'].'. To e-mail it to the client, give email_to.'); }
    $out = self::docOut($u, 'invoice', $id, false);
    $after = $d['status'] === 'draft' ? Finance::statusFor('sent', (float) $d['total'], (float) $d['amount_paid'], $d['due_date']) : $d['status'];
    if (!self::confirmed($a)) {
      $bal = max(0, (float) $d['total'] - (float) $d['amount_paid']);
      return ['preview' => true, 'invoice' => $out + ['balance_due' => round($bal, 2)], 'to' => $to !== '' ? ['client' => $out['client'], 'email' => $to] : ['client' => $out['client'], 'email' => null, 'client_email' => Documents::contactEmail((int) $d['client_id'])], 'status_after' => $after,
        'will' => $to !== '' ? 'E-mail '.$to.' a secure link to the PDF of invoice '.$d['number'].' (balance due '.self::amount($bal, $d['currency']).', due '.($d['due_date'] ?: '-').')'.($d['status'] === 'draft' ? ', mark it '.$after : '').' and note it in the client journey, as "E-mail invoice" does.' : 'Mark invoice '.$d['number'].' ('.self::amount($d['total'], $d['currency']).') for '.$out['client'].' as '.$after.', as "Mark as sent" does. No e-mail is sent; give email_to to also e-mail the client a PDF link.',
        'next' => 'Call send_invoice again with the same arguments and confirm=true once the user agrees.']; }
    if ($to !== '') {
      if (!RateLimiter::hit('mcp-invoice-email:'.$u['id'], 10, 300)) { throw new \DomainException('Too many invoice e-mails: wait a few minutes.'); }
      Documents::emailInvoice($u, $d, ['to' => $to, 'message' => self::s($a, 'message', 2100)]);
      $msg = 'Invoice e-mail queued to '.$to.'.'; }
    else {
      if (Documents::markSent($id) === null) { throw new \DomainException('Only draft invoices can be marked as sent.'); }
      $msg = 'Invoice '.$d['number'].' marked as sent.'; }
    return ['ok' => true, 'message' => $msg, 'invoice' => self::docOut($u, 'invoice', $id, false), '_entity' => ['invoice', $id]]; }

  /** A quotation / invoice of a visible client by id or number. */
  public static function doc(array $u, string $kind, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 60) : '';
    if ($q === '') { throw new \DomainException('Name the '.$kind.' (id or number).'); }
    $table = $kind.'s';
    $id = ctype_digit($q) ? (int) $q : (int) DB::value('SELECT id FROM '.$table.' WHERE number=?', [$q]);
    return ($id ? Documents::find($u, $table, $id) : null) ?? throw new \DomainException('No '.$kind.' "'.$q.'" among those of your clients.'); }

  /** Project id for a document: $keep when no project argument, '' for none, else a project of the client (id, code or name). */
  private static function docProject(array $u, array $c, array $a, string $keep = ''): string {
    if (!array_key_exists('project', $a)) { return $keep; }
    $q = trim(self::s($a, 'project', 190), " #");
    if ($q === '' || in_array(strtolower($q), ['none', 'no', 'null'], true)) { return ''; }
    $hits = array_filter(Finance::projects([(int) $c['id']], $u), static fn ($p) => (string) $p['id'] === $q || strcasecmp($p['name'], $q) === 0 || strcasecmp((string) $p['code'], $q) === 0);
    if (count($hits) === 1) { return (string) array_key_first($hits); }
    throw new \DomainException(($hits ? 'More than one project of '.$c['name'].' matches "'.$q.'"' : 'No project "'.$q.'" of '.$c['name']).'. Use the project id.'); }

  /** Tool items [{description, qty, rate, tax?}] as form rows; the finance code validates them and computes the totals. */
  private static function items(mixed $rows): array {
    if (!is_array($rows) || !$rows) { throw new \DomainException('Give at least one item: {description, qty, rate, tax?}.'); }
    $tax = (string) (float) setting('crm.default_tax_rate', 0);
    $v = static fn (array $r, string $k) => isset($r[$k]) && is_scalar($r[$k]) ? trim((string) $r[$k]) : '';
    $out = [];
    foreach (array_slice(array_values($rows), 0, 201) as $r) {
      if (!is_array($r)) { throw new \DomainException('Each item is an object {description, qty, rate, tax?}.'); }
      $out[] = ['description' => mb_substr($v($r, 'description'), 0, 600), 'quantity' => $v($r, 'qty'), 'unit_price' => $v($r, 'rate'), 'tax_rate' => $v($r, 'tax') !== '' ? $v($r, 'tax') : $tax]; }
    return $out; }

  public static function docOut(array $u, string $kind, int $id, bool $items = true): array {
    $d = Documents::find($u, $kind.'s', $id) ?? ['number' => null, 'status' => null, 'client_id' => 0, 'client_name' => null, 'client_company' => null];
    $end = $kind === 'invoice' ? 'due_date' : 'valid_until';
    $o = ['id' => $id, 'number' => $d['number'], 'status' => $d['status'], 'client_id' => (int) $d['client_id'], 'client' => $d['client_company'] ?: $d['client_name'], 'project' => $d['project_name'] ?? null, 'title' => $d['title'] ?? null, 'issue_date' => $d['issue_date'] ?? null, $end => $d[$end] ?? null,
      'currency' => $d['currency'] ?? null, 'subtotal' => (float) ($d['subtotal'] ?? 0), 'tax' => (float) ($d['tax_total'] ?? 0), 'discount' => (float) ($d['discount'] ?? 0), 'total' => (float) ($d['total'] ?? 0)];
    if ($items) { $o['items'] = array_map(static fn ($r) => ['description' => $r['description'], 'qty' => (float) $r['quantity'], 'rate' => (float) $r['unit_price'], 'tax' => (float) $r['tax_rate'], 'amount' => (float) $r['amount']], DB::all('SELECT description, quantity, unit_price, tax_rate, amount FROM '.$kind.'_items WHERE '.$kind.'_id=? ORDER BY position, id LIMIT 60', [$id])); }
    return $o + ['url' => absolute_url('/'.$kind.'s/'.$id), 'pdf' => absolute_url('/'.$kind.'s/'.$id.'/pdf')]; }

  public static function amount(mixed $v, ?string $cur): string { return trim(($cur ?: '').' '.number_format((float) $v, 2)); }

  /* ---------- to-dos ---------- */

  private static function a_create_todo(array $u, array $a): array {
    $d = Todos::input($u, ['title' => self::s($a, 'title', 300), 'description' => self::s($a, 'description', 5100), 'priority' => self::s($a, 'priority') ?: 'medium', 'status' => 'todo', 'repeat' => 'once', 'assignee_id' => (string) self::assignee($u, $a['assignee'] ?? ''),
      'due_date' => self::s($a, 'due_date'), 'start_date' => self::s($a, 'start_date'), 'estimated_hours' => self::s($a, 'estimated_hours', 20)], 'new');
    $id = Todos::createOnce($u, $d);
    return ['ok' => true, 'message' => 'Task added'.((int) $d['assignee_id'] !== (int) $u['id'] ? ' and the assignee notified' : '').'.', 'todo' => self::todoOut($id), '_entity' => ['todo', $id]]; }

  /** A to-do the user can see by id or exact title; of several with one title the one that is $prefer (open|done). */
  public static function todo(array $u, mixed $ref, string $prefer = 'open'): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 255) : '';
    if ($q === '') { throw new \DomainException('Name the to-do (id or exact title).'); }
    [$w, $p] = Todos::scope($u, 't');
    $rows = array_values(array_filter(DB::all(Todos::ROW_SQL.' WHERE '.(ctype_digit($q) ? 't.id=?' : 't.title=?')." AND $w ORDER BY t.status='$prefer' DESC, t.id DESC LIMIT 8", [ctype_digit($q) ? (int) $q : $q, ...$p]), static fn ($r) => Todos::canSee($u, $r)));
    if (count($rows) > 1 && ($open = array_values(array_filter($rows, static fn ($r) => $r['status'] === $prefer)))) { $rows = $open; }
    if (count($rows) !== 1) { throw new \DomainException($rows ? 'More than one to-do is called "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' for '.$r['assignee'].($r['due_date'] ? ' due '.$r['due_date'] : ''), $rows)).'.' : 'No to-do "'.$q.'" that you can see.'); }
    return $rows[0]; }

  private static function a_complete_todo(array $u, array $a): array {
    $t = self::todo($u, $a['todo'] ?? '');
    $was = $t['status'];
    $t = Todos::complete($u, $t);
    return ['ok' => true, 'message' => $was === 'done' ? 'Already done.' : 'Task completed.', 'todo' => self::todoOut((int) $t['id']), '_entity' => ['todo', (int) $t['id']]]; }

  /** The user or someone they may assign to-dos to ("me", id, email or name). */
  public static function assignee(array $u, mixed $ref): int {
    $q = is_scalar($ref) ? strtolower(trim((string) $ref)) : '';
    $me = (int) $u['id'];
    if (in_array($q, ['', 'me', 'myself', 'i'], true)) { return $me; }
    $ok = [$me => $u['name']] + Todos::assignable($u);
    if (ctype_digit($q) && isset($ok[(int) $q])) { return (int) $q; }
    $ids = array_keys($ok);
    $emails = DB::pairs('SELECT id, LOWER(email) FROM users WHERE id IN '.DB::in($ids), $ids);
    $hits = array_keys(array_filter($ok, static fn ($n, $id) => strtolower($n) === $q || ($emails[$id] ?? '') === $q, ARRAY_FILTER_USE_BOTH));
    if (!$hits) { $hits = array_keys(array_filter($ok, static fn ($n) => str_starts_with(strtolower($n), $q) || str_contains(strtolower($n), ' '.$q))); }
    if (count($hits) === 1) { return (int) $hits[0]; }
    if (count($ok) === 1) { throw new \DomainException('You can only create tasks for yourself.'); }
    throw new \DomainException(($hits ? 'More than one person matches "'.$q.'"' : 'You cannot assign tasks to "'.$q.'"').'. You can assign to: '.implode(', ', array_slice($ok, 0, 40)).'.'); }

  public static function todoOut(int $id): array {
    $t = DB::first(Todos::ROW_SQL.' WHERE t.id=?', [$id]);
    return $t ? ['id' => (int) $t['id'], 'title' => $t['title'], 'status' => $t['status'], 'priority' => $t['priority'], 'assignee' => $t['assignee'], 'due_date' => $t['due_date'], 'completed_at' => $t['completed_at'], 'url' => absolute_url('/todos')] : ['id' => $id]; }

  /* ---------- meetings ---------- */

  private static function a_add_meeting(array $u, array $a): array {
    $cid = self::s($a, 'client', 190) !== '' ? (int) self::client($u, $a['client'])['id'] : null;
    $pid = self::s($a, 'project', 190) !== '' ? (int) self::project($u, $a['project'])['id'] : null;
    $title = self::s($a, 'title', 200); $at = self::s($a, 'date', 20);
    $dur = isset($a['duration_min']) && is_numeric($a['duration_min']) ? max(1, min(1440, (int) $a['duration_min'])) : null;
    $notes = isset($a['notes']) && is_string($a['notes']) ? trim(mb_substr($a['notes'], 0, MeetingService::MAX_TEXT)) : '';
    if ($notes !== '') {
      $doc = Parser::parse($notes, 'notes.txt') + ['source' => 'paste'];
      if ($dur) { $doc['duration_min'] = $dur; }
      $r = MeetingService::upload($u, $doc, ['title' => $title, 'occurred_at' => $at, 'client_id' => (string) ($cid ?? ''), 'project_id' => (string) ($pid ?? '')]);
      if (isset($r['logged'])) { return ['error' => 'This meeting is already logged as "'.$r['logged']['title'].'".', 'meeting_id' => (int) $r['logged']['transcript_id'], 'url' => absolute_url('/meetings/'.$r['logged']['transcript_id'])]; }
      if ($r['duplicate'] && !MeetingAccess::canSee($u, DB::find('meeting_transcripts', (int) $r['id']))) { return ['ok' => true, 'message' => 'A colleague already added the notes of this meeting. Yours were merged with that copy.', 'meeting' => ['title' => $title, 'status' => 'merged', 'at' => null, 'client' => null, 'project' => null, 'url' => absolute_url('/meetings')], '_entity' => ['meeting', (int) $r['id']]]; }
      $t = DB::first("SELECT mt.id, mt.title, mt.status, mt.meeting_at, mt.summary_status, mt.activity_id, COALESCE(NULLIF(c.company,''), c.name) AS client, p.name AS project FROM meeting_transcripts mt LEFT JOIN clients c ON c.id=mt.client_id LEFT JOIN projects p ON p.id=mt.project_id WHERE mt.id=?", [(int) $r['id']]);
      return ['ok' => true, 'message' => $r['duplicate'] ? 'Merged with the copy of this meeting that arrived earlier.' : ($r['created_log'] ? 'Meeting logged.' : 'Saved to To sort: pick the client and project in Niyanta.'),
        'meeting' => ['id' => (int) $t['id'], 'title' => $t['title'], 'status' => $t['status'] === 'linked' ? 'logged' : 'to sort', 'at' => $t['meeting_at'], 'client' => $t['client'], 'project' => $t['project'], 'log_id' => $t['activity_id'] ? (int) $t['activity_id'] : null, 'ai_summary' => $t['summary_status'], 'url' => absolute_url('/meetings/'.$t['id'])], '_entity' => ['meeting', (int) $t['id']]]; }
    $people = []; foreach (self::listArg($a, 'attendees') as $ref) { $p = self::person($u, $ref); $people[(int) $p['id']] = $p['name']; }
    if (!$cid && !$pid && !$people) { throw new \DomainException('Name the client or project of the meeting, or the team members for an internal one.'); }
    [$cid, $pid] = MeetingAccess::target($u, $cid, $pid, false);
    $keys = array_keys(Schedule::DURATIONS);
    $dur = $dur ? array_reduce($keys, static fn ($c, $k) => $c === null || abs($k - $dur) < abs($c - $dur) ? $k : $c) : 30;
    $d = Schedule::fields(['title' => $title, 'occurred_at' => $at, 'duration_min' => $dur, 'body' => self::s($a, 'agenda', 5100), 'join_url' => self::s($a, 'join_url', 1000)]) + ['client_id' => $cid, 'project_id' => $pid, 'users' => array_keys($people), 'contacts' => []];
    $id = Schedule::create($d, $u);
    $m = Schedule::find($id);
    return ['ok' => true, 'message' => (strtotime($d['occurred_at']) > time() ? 'Meeting scheduled for '.Schedule::when($m) : 'Meeting logged').'. Add the notes or transcript on its page.', 'meeting' => ['id' => $id, 'log_id' => $id, 'title' => $m['title'], 'at' => $m['occurred_at'], 'ends' => $m['ends_at'], 'join_url' => $m['join_url'], 'client' => $m['client_name'], 'project' => $m['project_name'], 'attendees' => array_values($people), 'url' => absolute_url('/meetings/event/'.$id)], '_entity' => ['meeting_log', $id]]; }

  /* ---------- leave ---------- */

  private static function a_apply_leave(array $u, array $a): array {
    $type = self::leaveType($a['leave_type'] ?? '');
    $r = LeaveChanges::apply($u, ['leave_type_id' => (string) $type['id'], 'start_date' => self::s($a, 'from', 20), 'end_date' => self::s($a, 'to', 20), 'half_day' => isset($a['half_day']) ? self::flag($a['half_day']) : '0', 'reason' => self::s($a, 'reason', 1100)]);
    $b = (int) $type['paid'] ? (array_column(LeaveService::balances((int) $u['id'], (int) substr($r['start_date'], 0, 4)), null, 'id')[(int) $type['id']] ?? null) : null;
    return ['ok' => true, 'message' => $r['auto'] ? LeaveService::days($r['days']).' of '.$type['name'].' booked (this leave type needs no approval).' : 'Leave requested for '.LeaveService::days($r['days']).'. The approver has been notified.',
      'request' => ['id' => (int) $r['id'], 'type' => $type['name'], 'from' => $r['start_date'], 'to' => $r['end_date'], 'days' => (float) $r['days'], 'status' => $r['auto'] ? 'approved' : 'pending', 'url' => absolute_url(LeaveChanges::url((int) $r['id']))]] + ($b ? ['balance_available' => (float) $b['available']] : []) + ['_entity' => ['leave_request', (int) $r['id']]]; }

  private static function a_decide_leave(array $u, array $a): array {
    $id = (int) trim(self::s($a, 'request', 20), " #");
    $lr = $id ? LeaveChanges::find($id) : null;
    if (!$lr || !LeaveChanges::canManage($lr)) { throw new \DomainException('No leave request #'.$id.' that you may decide (HR and Super Admins decide, never their own).'); }
    if ($lr['status'] !== 'pending') { throw new \DomainException('Request #'.$id.' is already '.$lr['status'].'.'); }
    $dec = self::s($a, 'decision');
    if (!in_array($dec, ['approve', 'reject'], true)) { throw new \DomainException('decision must be approve or reject.'); }
    $note = self::s($a, 'note', 500);
    $flex = LeaveService::flexible(); $days = $dec === 'approve' && $flex !== (bool) $lr['flex'] ? LeaveService::requestDaysFor((int) $lr['user_id'], $lr['start_date'], $lr['end_date'], (bool) $lr['half_day'], $flex) : (float) $lr['days'];
    $info = ['id' => $id, 'person' => $lr['name'], 'type' => $lr['type_name'], 'dates' => LeaveChanges::range($lr['start_date'], $lr['end_date'], (bool) $lr['half_day']), 'from' => $lr['start_date'], 'to' => $lr['end_date'], 'days' => $days, 'reason' => $lr['reason'], 'url' => absolute_url(LeaveChanges::url($id))];
    if (!self::confirmed($a)) {
      $paid = (int) $lr['paid'] === 1 && !$flex; /* flexible hours: approval uses no balance */
      $b = $paid ? DB::first('SELECT allocated, used FROM leave_balances WHERE user_id=? AND leave_type_id=? AND year=?', [$lr['user_id'], $lr['leave_type_id'], (int) substr($lr['start_date'], 0, 4)]) : null;
      $left = $b ? round((float) $b['allocated'] - (float) $b['used'], 2) : null;
      $warn = [];
      if ($dec === 'reject' && $note === '') { $warn[] = 'A note is required to reject: the employee sees it.'; }
      if ($dec === 'approve' && $paid && ($left === null || $left < $days)) { $warn[] = 'Not enough '.$lr['type_name'].' balance: approving will be refused.'; }
      return ['preview' => true, 'decision' => $dec, 'request' => $info, 'balance' => $paid ? ['left_now' => $left, 'left_after' => $left === null ? null : ($dec === 'approve' ? round($left - $days, 2) : $left)] : ($flex ? LeaveService::FLEX_NOTE : 'unpaid leave: no balance is used'),
        'will' => ($dec === 'approve' ? 'Approve' : 'Reject').' '.$lr['name'].'\'s '.$lr['type_name'].' ('.$info['dates'].', '.LeaveService::days($days).')'.($dec === 'approve' && $paid ? ', charge it to their balance' : '').' and notify them by e-mail.', 'warnings' => $warn, 'next' => 'Call decide_leave again with the same arguments and confirm=true once the user agrees.']; }
    $lr = LeaveChanges::decide($id, $dec === 'approve', $note, $u);
    return ['ok' => true, 'message' => 'Leave '.($dec === 'approve' ? 'approved' : 'rejected').' for '.$lr['name'].'. They have been notified.', 'request' => ['status' => $dec === 'approve' ? 'approved' : 'rejected'] + $info, '_entity' => ['leave_request', $id]]; }

  /** An active leave type by id, name or code. */
  private static function leaveType(mixed $ref): array {
    $q = is_scalar($ref) ? trim((string) $ref, " #\t\n") : '';
    $types = DB::all('SELECT id, name, code, paid FROM leave_types WHERE active=1 ORDER BY paid DESC, id');
    $hits = array_values(array_filter($types, static fn ($t) => (string) $t['id'] === $q || strcasecmp($t['name'], $q) === 0 || strcasecmp((string) $t['code'], $q) === 0));
    if (!$hits && $q !== '') { $hits = array_values(array_filter($types, static fn ($t) => stripos($t['name'], $q) !== false)); }
    if (count($hits) === 1) { return $hits[0]; }
    throw new \DomainException(($hits ? 'More than one leave type matches "'.$q.'"' : 'No leave type "'.$q.'"').'. Leave types: '.implode(', ', array_map(static fn ($t) => $t['name'].' ('.$t['code'].')', $types)).'.'); }

  /* ---------- helpers (public: shared with MoreTools) ---------- */

  /** A scalar argument as trimmed text (at most $max characters). */
  public static function s(array $a, string $k, int $max = 50): string { $v = $a[$k] ?? ''; return is_scalar($v) ? mb_substr(trim(is_bool($v) ? ($v ? '1' : '0') : (string) $v), 0, $max) : ''; }
  public static function flag(mixed $v): string { return in_array($v, [true, 1, '1', 'true', 'yes', 'on'], true) ? '1' : '0'; }
  public static function confirmed(array $a): bool { return self::flag($a['confirm'] ?? false) === '1'; }
  /** A list argument (array or comma separated text) as at most 50 trimmed strings. */
  public static function listArg(array $a, string $k): array {
    $v = $a[$k] ?? [];
    $v = is_array($v) ? $v : (is_string($v) ? explode(',', $v) : []);
    return array_slice(array_values(array_unique(array_filter(array_map(static fn ($x) => is_scalar($x) ? mb_substr(trim((string) $x), 0, 190) : '', $v), 'strlen'))), 0, 50); }

  /**
   * Run a web controller action in-process as the token's user (Auth::actAs was called by the endpoint), with $input as the POST body and a JSON
   * Accept header. Returns ['message', 'location'] or ['error']. Flash messages and the request are restored.
   */
  public static function call(array $handler, array $params, array $input): array {
    $keep = [$_GET, $_POST, $_SERVER['HTTP_ACCEPT'] ?? null, $_SERVER['REQUEST_METHOD'] ?? 'GET', $_FILES];
    if (!isset($_SESSION) || !is_array($_SESSION)) { $_SESSION = []; }
    $flash = $_SESSION['_flash_next'] ?? [];
    [$_GET, $_POST, $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD'], $_FILES] = [[], $input, 'application/json', 'POST', []];
    $_SESSION['_flash_next'] = [];
    try {
      $res = (new $handler[0](Request::capture()))->{$handler[1]}(...$params);
      $toast = $_SESSION['_flash_next']['toast'] ?? null;
      $json = $res instanceof Response && str_contains((string) ($res->headers()['Content-Type'] ?? ''), 'json') ? json_decode($res->body(), true) : null;
      if ($res instanceof Response && $res->status() >= 400) { return ['error' => self::plain((string) ($json['error'] ?? 'The request was refused ('.$res->status().').'))]; }
      if (is_array($toast) && ($toast['type'] ?? '') === 'error') { return ['error' => self::plain((string) $toast['msg'])]; }
      return ['message' => self::plain((string) ($json['message'] ?? $toast['msg'] ?? 'Done.')), 'location' => $res instanceof Response ? (string) ($res->headers()['Location'] ?? '') : '']; }
    finally {
      [$_GET, $_POST, $accept, $_SERVER['REQUEST_METHOD'], $_FILES] = $keep;
      if ($accept === null) { unset($_SERVER['HTTP_ACCEPT']); } else { $_SERVER['HTTP_ACCEPT'] = $accept; }
      $_SESSION['_flash_next'] = $flash;
      Request::capture(); } }

  private static function plain(string $s): string { return trim(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')); }

  /** A visible project by id, code or name. */
  public static function project(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the project (id, code or name).'); }
    $p = []; $w = Scope::where(Scope::projectIds($u), 'p.id', $p);
    $rows = DB::all('SELECT p.id, p.name, p.code, p.status, p.client_id FROM projects p WHERE (p.id=? OR p.code=? OR p.name LIKE ?)'.$w.' ORDER BY p.name LIKE ? DESC, p.name LIMIT 8', [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q), ...$p, $q]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp((string) $r['code'], $q) === 0 || strcasecmp($r['name'], $q) === 0));
    if (count($exact) === 1 || (!$exact && count($rows) === 1)) { return $exact[0] ?? $rows[0]; }
    throw new \DomainException($rows ? 'More than one project matches "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.$r['name'], $rows)).'.' : 'No project "'.$q.'" among the projects you can see.'); }

  /** A visible client by id, name or company. */
  public static function client(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    if ($q === '') { throw new \DomainException('Name the client (id, name or company).'); }
    $p = []; $w = Scope::where(Scope::clientIds($u), 'c.id', $p);
    return self::pickClient($q, DB::all('SELECT c.id, c.name, c.company, c.status FROM clients c WHERE (c.id=? OR c.name LIKE ? OR c.company LIKE ?)'.$w.' ORDER BY c.name LIMIT 8', [ctype_digit($q) ? (int) $q : 0, DB::like($q), DB::like($q), ...$p]), 'among the clients you can see'); }

  /** A client that is not inactive, as the project form offers them (every client, like the web form). */
  public static function anyClient(mixed $ref): array {
    $q = is_scalar($ref) ? mb_substr(trim((string) $ref, " #\t\n"), 0, 190) : '';
    return self::pickClient($q, DB::all("SELECT c.id, c.name, c.company, c.status FROM clients c WHERE c.status<>'inactive' AND (c.id=? OR c.name LIKE ? OR c.company LIKE ?) ORDER BY c.name LIMIT 8", [ctype_digit($q) ? (int) $q : 0, DB::like($q), DB::like($q)]), 'among the active clients'); }

  private static function pickClient(string $q, array $rows, string $where): array {
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['name'], $q) === 0 || strcasecmp((string) $r['company'], $q) === 0));
    if (count($exact) === 1 || (!$exact && count($rows) === 1)) { $c = $exact[0] ?? $rows[0]; return ['name' => $c['company'] ?: $c['name']] + $c; }
    throw new \DomainException($rows ? 'More than one client matches "'.$q.'". Use the id: '.implode('; ', array_map(static fn ($r) => '#'.$r['id'].' '.$r['name'].($r['company'] ? ' ('.$r['company'].')' : ''), $rows)).'.' : 'No client "'.$q.'" '.$where.'.'); }

  /** An active user ("me", id, email or name) with role_id / role_slug for permission checks. */
  public static function person(array $u, mixed $ref): array {
    $q = is_scalar($ref) ? trim((string) $ref) : '';
    if (in_array(strtolower($q), ['me', 'myself', 'i'], true)) { return $u; }
    if ($q === '') { throw new \DomainException('Name the person (name or email).'); }
    $rows = DB::all("SELECT u.id, u.name, u.email, u.role_id, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND (u.id=? OR u.email=? OR u.name LIKE ?) ORDER BY u.name LIMIT 8", [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q)]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['email'], $q) === 0 || strcasecmp($r['name'], $q) === 0));
    if (count($exact) === 1 || (!$exact && count($rows) === 1)) { return $exact[0] ?? $rows[0]; }
    throw new \DomainException($rows ? 'More than one person matches "'.$q.'": '.implode('; ', array_map(static fn ($r) => $r['name'].' (#'.$r['id'].')', $rows)).'. Use the id or email.' : 'No active user "'.$q.'".'); }

  /** An active service of the catalogue by id or name. */
  private static function service(string $q): array {
    $q = trim($q, " #");
    $rows = DB::all('SELECT id, name, color, status FROM services WHERE id=? OR name=? OR name LIKE ? ORDER BY name LIMIT 6', [ctype_digit($q) ? (int) $q : 0, $q, DB::like($q)]);
    $exact = array_values(array_filter($rows, static fn ($r) => (string) $r['id'] === $q || strcasecmp($r['name'], $q) === 0));
    $s = $exact[0] ?? (count($rows) === 1 ? $rows[0] : null);
    if (!$s) { throw new \DomainException($rows ? 'More than one service matches "'.$q.'": '.implode(', ', array_map(static fn ($r) => $r['name'].' (#'.$r['id'].')', $rows)).'.' : 'No service "'.$q.'" in the catalogue.'); }
    if ($s['status'] !== 'active') { throw new \DomainException('The service '.$s['name'].' is archived. Choose an active service.'); }
    return $s; } }
