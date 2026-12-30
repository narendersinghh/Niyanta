<?php
namespace Modules\Ai\Services;
use Core\{Audit, Auth, DB, HttpException, Notify, RateLimiter, Settings};
use Modules\Crm\Services\Documents;
use Modules\Mcp\Services\{ActionTools, MoreTools, WriteTools};
use Modules\Projects\Services\{Milestones, ProjectService as PS, ReadyTasks, ServiceCatalog as SC};
use Modules\Todos\Services\Todos;

/**
 * Changes Goraiya prepares in the chat: the write actions of the MCP connection, for everyone, within their own role(s).
 * The model never changes anything. propose() runs the action as the person inside a transaction that is always undone (nobody is notified),
 * so mistakes and missing rights show at once, and stores a card (ai_actions, pending) with the exact values. Only the person's click runs it (confirm),
 * with every permission checked again. Role checks: offered tools (forUser), the preview, the click.
 * A change may build on another one that still waits: "change:12" stands for the record that change #12 will create.
 */
final class Actions {
  public const HOURS = 24;
  public const PER_ANSWER = 12;
  private const PER_HOUR = 200;
  /** Groups, so that the long tool descriptions are only sent when they are needed: key => [in words, words of a request, [tool => button]]. */
  public const AREAS = [
    'tasks' => ['tasks of projects, subtasks, comments, to-dos, routines', 'task|to-?do|comment|remind|assign|subtask|routine|recurring|every (day|week|month)|kaam|काम', ['create_task' => 'Create task', 'update_task' => 'Update task', 'add_task_comment' => 'Add comment', 'add_subtask' => 'Add subtask', 'create_todo' => 'Create to-do', 'update_todo' => 'Update to-do', 'complete_todo' => 'Mark as done', 'reopen_todo' => 'Reopen', 'create_routine' => 'Create routine', 'pause_routine' => 'Confirm']],
    'people' => ['assigning colleagues: the account team of clients, the team and the manager of projects, several at once', 'assign|allocat|team|member|manager|responsib|hand ?over|replac|remov', ['assign_people' => 'Save team']],
    'projects' => ['projects: status, dates, manager, team, brief, milestones, services', 'project|milestone|service|deadline|brief|scope|deliverable', ['create_project' => 'Create project', 'update_project' => 'Update project', 'create_project_from_service' => 'Create project', 'add_to_brief' => 'Add to brief', 'create_milestone' => 'Create milestone', 'update_milestone' => 'Update milestone', 'create_service' => 'Create service', 'update_service' => 'Update service', 'link_services_bulk' => 'Link services']],
    'clients' => ['clients: details, status, account team, contact persons, requests they sent, notes in their log', 'client|customer|lead|note|contact|request', ['create_client' => 'Create client', 'update_client' => 'Update client', 'add_client_note' => 'Add note', 'save_client_contact' => 'Save contact', 'answer_client_request' => 'Confirm']],
    'billing' => ['quotations and invoices: drafts, sending, the client\'s answer, converting, payments received', 'invoice|quot|bill|estimate|payment|paid', ['create_quotation' => 'Create draft', 'update_quotation' => 'Update draft', 'send_quotation' => 'Mark as sent', 'create_invoice' => 'Create draft', 'update_invoice' => 'Update draft', 'send_invoice' => 'Send invoice', 'mark_quotation' => 'Confirm', 'convert_quotation' => 'Create invoice', 'record_payment' => 'Record payment']],
    'meetings' => ['meetings: plan, move, cancel, answer an invitation, sort notes', 'meeting|call with|schedule|invit', ['add_meeting' => 'Add meeting', 'update_meeting' => 'Update meeting', 'cancel_meeting' => 'Cancel the meeting', 'respond_meeting' => 'Send answer', 'assign_meeting' => 'Save']],
    'time' => ['the person\'s own time entries', 'log|hours?|time entry|timesheet|minutes', ['log_time' => 'Log time', 'update_time_entry' => 'Save']],
    'leave' => ['own leave, also cancelling it; approving or rejecting requests for HR', 'leave|holiday|day off|sick|vacation|chhutti|छुट्टी|सुट्टी', ['apply_leave' => 'Request leave', 'cancel_leave' => 'Cancel leave', 'decide_leave' => 'Confirm']],
    'notes' => ['private notes of the user; team notes (notices, guidelines) for colleagues', 'notes?|notice|sop|guideline|announce', ['create_note' => 'Save note', 'create_team_note' => 'Publish']]];
  private const VERBS = '/\b(add|creat\w*|mak(e|ing)|new|chang\w*|updat\w*|edit|set|mov\w*|mark|assign\w*|renam\w*|delay|postpone|extend|shift|reschedul\w*|schedul\w*|plan|log|book|appl(y|ied)|request|approv\w*|reject\w*|send|e-?mail|complet\w*|finish\w*|clos\w*|reopen|archiv\w*|link|remind\w*|note|write|publish\w*|announc\w*|cancel\w*|withdraw|pause|resume|repeat\w*|convert\w*|record|accept\w*|declin\w*|correct|fix|invite|paid|put|remov\w*|tak(e|ing)|replac\w*|allocat\w*|giv(e|ing)|hand|switch\w*|sav(e|ing)|answer|bana\w*|kar(o|na|do)|jod\w*)\b/iu';
  /** Two-step actions: without confirm they only describe what would happen. */
  private const TWO_STEP = ['send_quotation', 'send_invoice', 'decide_leave', 'link_services_bulk', ...MoreTools::CONFIRM];
  private const MAX_BULK = 40, MAX_TEXT = 20000;
  /** Arguments that name a record: fixed to its id once the preview found it. */
  private const REFS = ['project', 'task', 'client', 'milestone', 'todo', 'service', 'invoice', 'quotation'];

  public static function on(): bool { return Settings::bool('ai.actions', true) && class_exists(WriteTools::class); }
  public static function exists(string $name): bool { return $name === 'withdraw_change' || $name === 'open_actions' || self::button($name) !== null; }
  private static function button(string $name): ?string { foreach (self::AREAS as $a) { if (isset($a[2][$name])) { return $a[2][$name]; } } return null; }

  /** Every action this person's role(s) allow, by area: [area => [tool definitions]]. */
  public static function areas(array $u): array {
    if (!self::on()) { return []; }
    $all = array_column([...WriteTools::forUser($u), ...ActionTools::forUser($u), ...MoreTools::forUser($u)], null, 'name');
    $out = [];
    foreach (self::AREAS as $k => [, , $tools]) {
      foreach (array_keys($tools) as $n) { if (isset($all[$n])) { $s = $all[$n]['inputSchema']; unset($s['properties']['confirm'], $s['additionalProperties']); $out[$k][] = ['name' => $n, 'description' => $all[$n]['description'].' Prepares a card the user has to confirm.', 'schema' => $s]; } } }
    return $out; }

  /** The tool that opens the actions of an area, and withdrawing a prepared change. */
  public static function starters(array $areas): array {
    return $areas ? [['name' => 'open_actions', 'description' => 'Call this first when the user wants something created, changed, sent, logged, requested or decided: it gives you the actions of these areas. Areas: '.implode('; ', array_map(static fn ($k) => $k.' = '.self::AREAS[$k][0].' ('.implode(', ', array_column($areas[$k], 'name')).')', array_keys($areas))).'.', 'schema' => ['type' => 'object', 'properties' => ['areas' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys($areas)]]], 'required' => ['areas']]],
      ['name' => 'withdraw_change', 'description' => 'Take back a change you prepared that still waits for the user, for example before you prepare a corrected one.', 'schema' => ['type' => 'object', 'properties' => ['change' => ['type' => 'integer', 'description' => 'Number of the change.']], 'required' => ['change']]]] : []; }

  /** Areas a message is clearly about, plus those of changes prepared earlier in the conversation: saves asking for them first. */
  public static function guess(string $text, int $conv, array $areas): array {
    $old = array_flip(DB::column('SELECT type FROM ai_actions WHERE conversation_id=? AND created_at>=? GROUP BY type', [$conv, date('Y-m-d H:i:s', time() - 7200)]));
    $verb = (bool) preg_match(self::VERBS, $text);
    return array_values(array_filter(array_keys($areas), static fn ($k) => array_intersect_key($old, self::AREAS[$k][2]) || ($verb && preg_match('/('.self::AREAS[$k][1].')/iu', $text)))); }

  /* ---------- prepare ---------- */

  /** One tool call of the model. Returns [text for the model, id of the new card or null]. $made = cards already prepared for this answer. */
  public static function propose(array $u, int $conv, string $name, array $args, int $made): array {
    if ($name === 'withdraw_change') {
      $n = DB::update('ai_actions', ['status' => 'rejected', 'result' => 'Replaced', 'decided_by' => (int) $u['id'], 'decided_at' => date('Y-m-d H:i:s')], "id=? AND user_id=? AND conversation_id=? AND status='pending'", [(int) ($args['change'] ?? 0), (int) $u['id'], $conv]);
      return [self::json($n ? ['ok' => true, 'message' => 'Withdrawn.'] : ['error' => 'No such change is waiting.']), null]; }
    if (!self::on() || self::button($name) === null) { return [self::json(['error' => 'Not permitted: changes are not available here.']), null]; }
    if ($made >= self::PER_ANSWER) { return [self::json(['error' => 'At most '.self::PER_ANSWER.' changes in one answer. Ask the user to confirm these first.']), null]; }
    try { $args = self::unmask($args, $conv, $name); [$r, $before, $after, $now] = self::preview($u, $name, $args); }
    catch (\DomainException $e) { return [self::json(['error' => $e->getMessage()]), null]; }
    if (isset($r['error']) || isset($r['already_done'])) { unset($r['_entity'], $r['_unexpected']); return [self::json($r), null]; }
    if (!empty($r['warnings'])) { return [self::json(['error' => implode(' ', $r['warnings'])]), null]; }
    if ($name === 'link_services_bulk' && count($r['projects']) > self::MAX_BULK) { return [self::json(['error' => 'At most '.self::MAX_BULK.' projects in one change, so that the user can check them all. Prepare several.']), null]; }
    $lines = self::lines($name, $args, $r, $before, $after);
    if (!$lines) { return [self::json(['note' => 'Nothing to change: it already has these values.']), null]; }
    $subject = self::subject($r, $before ?? $after ?? []);
    /* keep pointing at the same records, whatever they are called tomorrow */
    foreach ($now as $k => $id) { if ($k === 'entry') { $args[$k] = (string) $id; } elseif (is_array($id)) { if (!empty($args[$k]) && !array_filter((array) $args[$k], self::isRef(...))) { $args[$k] = $id; } } elseif (isset($args[$k]) && !self::isRef($args[$k])) { $args[$k] = (string) $id; } }
    $id = DB::insert('ai_actions', ['user_id' => (int) $u['id'], 'conversation_id' => $conv, 'type' => $name, 'title' => mb_substr($subject, 0, 190), 'payload' => self::json(['args' => $args, 'lines' => $lines]), 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s')]);
    return [self::json(['prepared' => true, 'change' => $id, 'details' => array_map(static fn ($l) => $l[0].': '.($l[1] !== null ? $l[1].' > ' : '').str_limit($l[2], 200), $name === 'decide_leave' ? array_filter($lines, static fn ($l) => $l[0] !== 'Reason') : $lines),
      'next' => 'Nothing is saved yet. The user sees a card with these details and a "'.self::button($name).'" button under your answer. Use "change:'.$id.'" where another action needs the new record.']), $id]; }

  /** Is the card still true? A number given at saving and the name of a record made meanwhile ("the new task") may differ. */
  private static function same(string $name, array $old, array $new): bool {
    $fix = static fn (array $l): array => array_values(array_filter($l, static fn ($x) => !(str_starts_with($name, 'create_') && in_array($x[0], ['Invoice', 'Quotation'], true))));
    $old = $fix($old); $new = $fix($new);
    if (count($old) !== count($new)) { return false; }
    foreach ($old as $i => $x) { $y = $new[$i]; if ($x[0] !== $y[0] || (string) $x[1] !== (string) $y[1] || ((string) $x[2] !== (string) $y[2] && !str_starts_with((string) $x[2], 'the new '))) { return false; } }
    return true; }

  /** Run it as this person and undo everything: [result, record before, record after, ids of the named records]. */
  private static function preview(array $u, string $name, array $args): array {
    if (DB::pdo()->inTransaction()) { throw new \DomainException('Try again in a moment.'); }
    $kind = self::kind($name); $undo = new class extends \Exception {}; $out = [];
    try {
      DB::transaction(static function () use ($u, $name, $args, $kind, $undo, &$out): void {
        Notify::muted(static function () use ($u, $name, $args, $kind, &$out): void {
          $a = self::resolve($u, $args, true); Assistant::freshScope();
          $r = self::exec($u, $name, $a, false);
          $id = isset($r['error']) ? 0 : self::recordId($r, $kind);
          $out = [$r, null, $kind && $id ? self::snapshot($u, $kind, $id) : null, self::named($r, $kind, $id), $id]; });
        throw $undo; }); }
    catch (\Throwable $e) { if ($e !== $undo) { throw $e; } }
    finally { Assistant::freshScope(); }
    if ($kind && $out[4] && !str_starts_with($name, 'create_')) { $out[1] = self::snapshot($u, $kind, $out[4]); }
    return $out; }

  private static function exec(array $u, string $name, array $args, bool $do): array {
    unset($args['confirm']); if ($do && in_array($name, self::TWO_STEP, true)) { $args['confirm'] = true; }
    $u['via'] = 'goraiya'; $u['mcp_client'] = 'Goraiya';
    $c = match (true) { WriteTools::exists($name) => WriteTools::class, MoreTools::exists($name) => MoreTools::class, default => ActionTools::class };
    return $c::exec($u, $name, $args); }

  private static function isRef(mixed $v): bool { return is_string($v) && preg_match('/^change:\s*#?\d+$/i', trim($v)) === 1; }

  /** Replace "change:12" by the record of change #12: made meanwhile, or (in a preview) made here for a moment. */
  private static function resolve(array $u, array $args, bool $dry, int $depth = 0): array {
    foreach ($args as $k => $v) {
      if (is_array($v) && in_array($k, ['services', 'add_services', 'clients', 'projects'], true)) { $args[$k] = array_map(static fn ($x) => self::isRef($x) ? self::made($u, $x, $dry, $depth) : $x, $v); }
      elseif (self::isRef($v)) { $args[$k] = self::made($u, $v, $dry, $depth); } }
    return $args; }
  private static function made(array $u, string $ref, bool $dry, int $depth): string {
    $id = (int) preg_replace('/\D+/', '', $ref);
    $a = DB::first('SELECT id, type, title, status, payload FROM ai_actions WHERE id=? AND user_id=?', [$id, (int) $u['id']]);
    $p = $a ? json_decode($a['payload'], true) : [];
    if ($a && $a['status'] === 'executed' && !empty($p['record'])) { return (string) $p['record']; }
    if (!$a || !str_starts_with($a['type'], 'create_') || in_array($a['status'], ['rejected', 'executed'], true) || $depth > 3) { throw new \DomainException('This builds on a change that was not made.'); }
    if (!$dry) { throw new \DomainException('Confirm "'.$a['title'].'" first.'); }
    $r = self::exec($u, $a['type'], self::resolve($u, $p['args'], true, $depth + 1), false);
    if (isset($r['error'])) { throw new \DomainException($r['error']); }
    return (string) self::recordId($r, self::kind($a['type'])); }

  /**
   * Personal details are masked before a message goes to the AI, so its arguments can hold "[email]". Put back what the person wrote themselves
   * in this conversation when it is unambiguous; anything else has to be added by hand.
   */
  private static function unmask(array $args, int $conv, string $name): array {
    $re = '/\[(email|phone|account-number|card-number|ifsc|tax-id|secret)\]/'; $seen = null;
    array_walk_recursive($args, static function (mixed &$v, string|int $k) use ($re, $conv, $name, &$seen): void {
      if (!is_string($v) || !preg_match($re, $v)) { return; }
      if ($seen === null) {
        $seen = $last = []; $put = static function (string $kind, string $x) use (&$seen): string { $seen[$kind][trim($x)] = 1; return ''; };
        /* first what the person wrote just now, then earlier messages, where a value of the same kind from a lookup makes it unclear whose it is */
        foreach (DB::column("SELECT content FROM ai_messages WHERE conversation_id=? AND role='user' ORDER BY id DESC LIMIT 12", [$conv]) as $i => $t) { Redactor::redact((string) $t, $put); if ($i === 0) { $last = $seen; } }
        $mine = $seen; foreach (DB::column("SELECT tool_payload FROM ai_messages WHERE conversation_id=? AND role='tool' ORDER BY id DESC LIMIT 20", [$conv]) as $t) { Redactor::redact((string) (json_decode((string) $t, true)['result'] ?? ''), $put); }
        foreach ($mine as $kind => $x) { if (count($last[$kind] ?? []) === 1) { $seen[$kind] = $last[$kind]; } }
        foreach ($seen as $kind => $x) { if (!isset($mine[$kind])) { unset($seen[$kind]); } } }
      $v = preg_replace_callback($re, static function (array $m) use ($seen, $k, $name, $v): string {
        $x = array_keys($seen[$m[1]] ?? []);
        if (count($x) === 1) { return (string) $x[0]; }
        if ($k === 'email_to' && $name === 'send_invoice' && !$x) { return 'client'; }
        throw new \DomainException('The value of '.$m[0].' is hidden from you'.($x ? ' and it is not clear which one is meant' : '').'. Leave it out and tell the user to add it in Niyanta, or ask them to write it in the chat.'); }, $v); });
    return $args; }

  /* ---------- the card ---------- */

  private static function kind(string $name): ?string {
    return match (true) { $name === 'create_project_from_service' => 'project', str_ends_with($name, '_todo') => 'todo', (bool) preg_match('/^(create|update)_(task|project|milestone|client|service|invoice|quotation)$/', $name, $m) => $m[2], default => null }; }
  private static function recordId(array $r, ?string $kind): int { return (int) ($kind && isset($r[$kind]['id']) ? $r[$kind]['id'] : ($r['_entity'][1] ?? 0)); }
  /** Which record each naming argument turned out to be. */
  private static function named(array $r, ?string $kind, int $id): array {
    $o = []; $rec = $kind ? ($r[$kind] ?? []) : [];
    if (isset($rec['project_id']) && $kind !== 'invoice' && $kind !== 'quotation') { $o['project'] = (int) $rec['project_id']; }
    if (!empty($rec['client_id'])) { $o['client'] = (int) $rec['client_id']; }
    foreach (['invoice', 'quotation'] as $k) { if (isset($r[$k]['id'])) { $o[$k] = (int) $r[$k]['id']; } }
    if (($r['_entity'][0] ?? '') === 'client') { $o['client'] = (int) $r['_entity'][1]; }
    if (($r['_entity'][0] ?? '') === 'task') { $o['task'] = (int) $r['_entity'][1]; }
    if ($kind && $id && in_array($kind, self::REFS, true)) { $o[$kind] = $id; }
    return ($r['_refs'] ?? []) + $o; }

  /** The values of a record in words, in the order of the card. */
  private static function snapshot(array $u, string $kind, int $id): array {
    $d = static fn (?string $x): string => $x ? fdate($x) : '';
    $t = static fn (?string $x): string => trim((string) $x);
    $h = static fn (mixed $x): string => $x === null || (float) $x == 0 ? '' : (float) $x.' h';
    switch ($kind) {
      case 'task': $r = DB::first('SELECT t.*, p.name AS project, a.name AS assignee, m.title AS milestone FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN users a ON a.id=t.assignee_id LEFT JOIN milestones m ON m.id=t.milestone_id WHERE t.id=?', [$id]) ?? [];
        return $r ? ['Task' => $r['title'], 'Project' => $r['project'], 'Milestone' => $t($r['milestone']), 'Assigned to' => $t($r['assignee']), 'Status' => PS::TASK_STATUSES[$r['status']] ?? $r['status'], 'Priority' => PS::PRIORITIES[$r['priority']] ?? $r['priority'], 'Start' => $d($r['start_date']), 'Due' => $d($r['due_date']), 'Estimate' => $h($r['estimated_hours']), 'Billable' => $r['billable'] ? 'Yes' : 'No', 'Description' => $t($r['description'])] : [];
      case 'project': $r = DB::first("SELECT p.*, COALESCE(NULLIF(c.company,''), c.name) AS client, m.name AS manager FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users m ON m.id=p.manager_id WHERE p.id=?", [$id]) ?? [];
        return $r ? ['Project' => $r['name'], 'Client' => $t($r['client']), 'Services' => implode(', ', array_column(SC::linked([$id])[$id] ?? [], 'name')), 'Manager' => $t($r['manager']), 'Team' => implode(', ', DB::column('SELECT u.name FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=? ORDER BY u.name', [$id])), 'Status' => PS::STATUSES[$r['status']] ?? $r['status'], 'Priority' => PS::PRIORITIES[$r['priority']] ?? $r['priority'], 'Start' => $d($r['start_date']), 'Deadline' => $d($r['deadline']), 'Billing' => PS::BILLING[$r['billing_type']] ?? $r['billing_type'], 'Budget' => $r['budget'] === null ? '' : money($r['budget']), 'Hourly rate' => $r['hourly_rate'] === null ? '' : money($r['hourly_rate']), 'Estimate' => $h($r['estimated_hours']), 'Description' => $t($r['description']), 'Scope' => $t($r['scope']), 'Deliverables' => $t($r['deliverables']), 'Tasks' => self::tasks($id)] : [];
      case 'milestone': $r = DB::first('SELECT m.*, p.name AS project FROM milestones m JOIN projects p ON p.id=m.project_id WHERE m.id=?', [$id]) ?? [];
        return $r ? ['Milestone' => $r['title'], 'Project' => $r['project'], 'Status' => Milestones::STATUSES[$r['status']] ?? $r['status'], 'Due' => $d($r['due_date']), 'Description' => $t($r['description'])] : [];
      case 'todo': $r = DB::first(Todos::ROW_SQL.' WHERE t.id=?', [$id]) ?? [];
        return $r ? ['To-do' => $r['title'], 'Assigned to' => $r['assignee'], 'Status' => $r['status'] === 'done' ? 'Done' : (($r['stage'] ?? 'todo') === 'todo' ? 'Open' : PS::TASK_STATUSES[$r['stage']] ?? 'Open'), 'Priority' => Todos::PRIORITIES[$r['priority']] ?? $r['priority'], 'Start' => $d($r['start_date']), 'Due' => $d($r['due_date']), 'Estimate' => $h($r['estimate_hours']), 'Description' => $t($r['description'])] : [];
      case 'client': $r = DB::find('clients', $id) ?? [];
        return $r ? ['Client' => $r['company'] ?: $r['name'], 'Contact' => $r['name'], 'Email' => $t($r['email']), 'Phone' => $t($r['phone']), 'Status' => ucfirst(str_replace('_', ' ', $r['status'])), 'Account team' => implode(', ', DB::column('SELECT u.name FROM client_managers cm JOIN users u ON u.id=cm.user_id WHERE cm.client_id=? ORDER BY u.name', [$id])), 'Industry' => $t($r['industry']), 'City' => $t($r['city']), 'Country' => $t($r['country']), 'Source' => $t($r['source']), 'Notes' => $t($r['notes'])] : [];
      case 'service': $r = DB::find('services', $id) ?? [];
        return $r ? ['Service' => $r['name'], 'Default price' => $r['price'] === null ? '' : money($r['price']), 'Status' => SC::STATUSES[$r['status']] ?? $r['status'], 'Colour' => $t($r['color']), 'Description' => $t($r['description']), 'Ready tasks' => ReadyTasks::lines(ReadyTasks::lists([$id])[$id] ?? [])] : [];
      default: $r = Documents::find($u, $kind.'s', $id); if (!$r) { return []; }
        $m = static fn (mixed $v): string => trim($r['currency'].' '.number_format((float) $v, 2)); $inv = $kind === 'invoice';
        return [ucfirst($kind) => $r['number'], 'Client' => $r['client_company'] ?: $r['client_name'], 'Project' => $t($r['project_name']), 'Title' => $t($r['title']), 'Items' => implode("\n", array_map(static fn ($i) => $i['description'].': '.(float) $i['quantity'].' × '.number_format((float) $i['unit_price'], 2).((float) $i['tax_rate'] ? ' + '.(float) $i['tax_rate'].'% tax' : ''), DB::all('SELECT description, quantity, unit_price, tax_rate FROM '.$kind.'_items WHERE '.$kind.'_id=? ORDER BY position, id', [$id]))),
          'Discount' => (float) $r['discount'] ? $m($r['discount']) : '', 'Tax' => (float) $r['tax_total'] ? $m($r['tax_total']) : '', 'Total' => $m($r['total']), 'Date' => $d($r['issue_date']), $inv ? 'Due' : 'Valid until' => $d($r[$inv ? 'due_date' : 'valid_until']), 'Notes' => $t($r['notes']), 'Terms' => $t($r['terms'])]; } }

  /** The tasks of a project in short, for the card of a new project with ready tasks: "4 tasks, 5 Jan to 20 Jan" and one line each. */
  private static function tasks(int $pid): string {
    $l = DB::all('SELECT t.title, t.start_date, t.due_date, u.name FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id WHERE t.project_id=? AND t.parent_id IS NULL ORDER BY t.position, t.id LIMIT 60', [$pid]);
    if (!$l) { return ''; }
    $days = array_filter([...array_column($l, 'start_date'), ...array_column($l, 'due_date')]);
    return plural(count($l), 'task').($days ? ', '.fdate(min($days)).' to '.fdate(max($days)) : '')."\n".implode("\n", array_map(static fn ($r) => $r['title'].' ('.($r['name'] ? $r['name'].', ' : '').'due '.fdate($r['due_date'], 'd M').')', $l)); }

  /** Card lines [label, old value or null, new value]: every value of a new record, only the differences of a changed one. */
  private static function lines(string $name, array $a, array $r, ?array $before, ?array $after): array {
    $s = static fn (string $k): string => isset($a[$k]) && is_scalar($a[$k]) ? trim((string) $a[$k]) : '';
    $l = [];
    if ($before !== null && $after !== null) {
      foreach ($after as $k => $v) {
        $old = $before[$k] ?? '';
        if ($old === $v) { continue; }
        if ($k === 'Description' && $s('add_to_description') !== '' && $s('description') === '') { $l[] = ['Added to the description', null, $s('add_to_description')]; continue; }
        $long = mb_strlen($old.$v) > 160 || str_contains($old.$v, "\n");
        $l[] = [$long ? 'New '.lcfirst($k) : $k, $long ? null : ($old === '' ? 'none' : $old), $v === '' ? 'none' : $v]; }
      return self::cut($l); }
    if ($after !== null) {
      $plain = ['Status' => ['To do', 'Active', 'Open', 'Pending'], 'Priority' => ['Medium'], 'Billable' => ['Yes'], 'Billing' => ['Fixed price'], 'Colour' => null];
      foreach ($after as $k => $v) { if ($v !== '' && !(array_key_exists($k, $plain) && ($plain[$k] === null || in_array($v, $plain[$k], true))) && !($k === 'Contact' && $v === $after['Client'])) { $l[] = [$k, null, $v]; } }
      if (isset($after['Task']) && $after['Assigned to'] === '') { $l[] = ['Assigned to', null, 'Nobody yet']; }
      return self::cut($l); }
    if (isset($r['_card'])) { return self::cut(array_values(array_filter($r['_card'], static fn ($x) => (string) $x[2] !== '')), self::MAX_BULK + 2); }
    $when = static fn (string $x): string => ($t = strtotime($x)) ? (str_contains($x, ':') ? fdatetime(date('Y-m-d H:i', $t)) : fdate(date('Y-m-d', $t))) : $x;
    switch ($name) {
      case 'add_task_comment': $l = [['Task', null, (string) DB::value('SELECT title FROM tasks WHERE id=?', [$r['_entity'][1] ?? 0]) ?: 'the new task'], ['Comment', null, $s('body')]]; break;
      case 'add_client_note': $l = [['Client', null, (string) DB::value("SELECT COALESCE(NULLIF(company,''), name) FROM clients WHERE id=?", [$r['_entity'][1] ?? 0]) ?: 'the new client'], ['Kind', null, ucfirst(str_replace('_', ' ', $s('type') ?: 'note'))], ['Title', null, $s('title')], ['Text', null, $s('body')], ['Project', null, (string) ($r['project'] ?? '')], ['When', null, $s('occurred_at') !== '' ? $when($s('occurred_at')) : ''], ['Follow up', null, $s('follow_up_at') !== '' ? $when($s('follow_up_at')) : '']]; break;
      case 'log_time': $e = $r['entry']; $l = [['Day', null, fdate($e['start'])], ['Time', null, ftime($e['start']).' to '.ftime($e['end']).' ('.hours((strtotime($e['end']) ?: 0) - (strtotime($e['start']) ?: 0)).')'], ['Project', null, (string) $e['project']], ['Task', null, (string) $e['task']], ['Description', null, $s('description')], ['Billable', null, $e['project'] && !$e['billable'] ? 'No' : ''], ['Note', null, $e['status'] === 'waiting for approval' ? 'Waits for approval' : '']]; break;
      case 'add_meeting': $m = $r['meeting']; $l = [['Meeting', null, (string) $m['title']], ['When', null, $m['at'] ? fdatetime($m['at']).(empty($m['ends']) ? '' : ' to '.ftime($m['ends'])) : ''], ['Length', null, empty($m['ends']) && $s('duration_min') !== '' ? $s('duration_min').' minutes' : ''], ['Link to join', null, (string) ($m['join_url'] ?? '')], ['Client', null, (string) $m['client']], ['Project', null, (string) $m['project']], ['Invited', null, implode(', ', $m['attendees'] ?? [])], ['Agenda', null, isset($m['attendees']) ? $s('agenda') : ''], ['Notes', null, $s('notes')], ['Goes to', null, ($m['status'] ?? '') === 'to sort' ? 'To sort' : '']]; break;
      case 'apply_leave': $q = $r['request']; $l = [['Leave', null, $q['type']], ['Dates', null, fdate($q['from']).($q['to'] !== $q['from'] ? ' to '.fdate($q['to']) : '')], ['Days', null, (string) $q['days']], ['Reason', null, $s('reason')], ['Left after this', null, isset($r['balance_available']) ? (string) $r['balance_available'].' days' : ''], ['Approval', null, $q['status'] === 'approved' ? 'Not needed' : 'Goes to HR']]; break;
      case 'decide_leave': $q = $r['request']; $b = $r['balance'] ?? null; $l = [['Decision', null, $r['decision'] === 'approve' ? 'Approve' : 'Reject'], ['Person', null, $q['person']], ['Leave', null, $q['type']], ['Dates', null, $q['dates']], ['Days', null, (string) $q['days']], ['Reason', null, (string) $q['reason']], ['Your note', null, $s('note')], ['Balance after', null, is_array($b) && isset($b['left_after']) ? $b['left_after'].' days' : '']]; break;
      case 'send_quotation': case 'send_invoice': $q = $r['quotation'] ?? $r['invoice']; $to = $name === 'send_invoice' ? (string) ($r['to']['email'] ?? '') : '';
        $l = [[$name === 'send_invoice' ? 'Invoice' : 'Quotation', null, $q['number']], ['Client', null, (string) $q['client']], ['Total', null, trim($q['currency'].' '.number_format($q['total'], 2))], ['E-mail to', null, $to], ['Message', null, $to !== '' ? $s('message') : ''], ['What happens', null, $to !== '' ? 'The client gets a link to the PDF.' : 'It is marked as sent. No e-mail goes out.']]; break;
      case 'link_services_bulk': $n = static fn (array $x): string => implode(', ', array_column($x, 'name')) ?: 'none'; foreach ($r['projects'] as $p) { if (isset($p['error'])) { $l[] = [$p['name'] ?? 'Project #'.$p['project_id'], null, 'Skipped: '.$p['error']]; } elseif ($p['changes']) { $l[] = [$p['name'], $n($p['current']), $n($p['result'])]; } }
        if (!array_filter($l, static fn ($x) => $x[1] !== null)) { return []; }
        $l[] = ['Notification', null, isset($a['notify']) && !filter_var($a['notify'], FILTER_VALIDATE_BOOL) ? 'Nobody is told' : 'The project managers are told'];
        return self::cut($l, self::MAX_BULK + 1); }
    return self::cut(array_values(array_filter($l, static fn ($x) => $x[2] !== ''))); }
  private static function cut(array $l, int $n = 20): array { return array_map(static fn ($x) => [$x[0], $x[1], mb_strlen((string) $x[2]) > self::MAX_TEXT ? mb_substr((string) $x[2], 0, self::MAX_TEXT)."\n… and ".number_format(mb_strlen((string) $x[2]) - self::MAX_TEXT).' more characters' : $x[2]], array_slice($l, 0, $n)); }

  private static function subject(array $r, array $rec): string {
    if ($rec) { return (string) reset($rec); }
    if (isset($r['_subject'])) { return (string) $r['_subject']; }
    foreach (['request' => ['person', 'type'], 'invoice' => ['number'], 'quotation' => ['number'], 'meeting' => ['title']] as $k => $f) { foreach ($f as $x) { if (!empty($r[$k][$x])) { return (string) $r[$k][$x]; } } }
    return isset($r['entry']) ? hours((int) round($r['entry']['hours'] * 3600)) : ''; }

  private const HEAD = ['create_task' => 'New task', 'update_task' => 'Change task', 'add_task_comment' => 'Comment', 'create_todo' => 'New to-do', 'complete_todo' => 'Finish to-do', 'create_project' => 'New project', 'update_project' => 'Change project', 'create_project_from_service' => 'New project', 'create_milestone' => 'New milestone', 'update_milestone' => 'Change milestone', 'create_service' => 'New service', 'update_service' => 'Change service', 'link_services_bulk' => 'Services of projects', 'create_client' => 'New client', 'update_client' => 'Change client', 'add_client_note' => 'Client note',
    'create_quotation' => 'New quotation (draft)', 'update_quotation' => 'Change quotation', 'send_quotation' => 'Send quotation', 'create_invoice' => 'New invoice (draft)', 'update_invoice' => 'Change invoice', 'send_invoice' => 'Send invoice', 'add_meeting' => 'New meeting', 'log_time' => 'Time entry', 'apply_leave' => 'Leave request', 'decide_leave' => 'Leave decision',
    'add_subtask' => 'New subtask', 'add_to_brief' => 'Project brief', 'update_todo' => 'Change to-do', 'reopen_todo' => 'Reopen to-do', 'create_routine' => 'New routine', 'pause_routine' => 'Routine', 'update_meeting' => 'Change meeting', 'cancel_meeting' => 'Cancel meeting', 'respond_meeting' => 'Answer to invitation', 'assign_meeting' => 'Sort meeting notes', 'cancel_leave' => 'Cancel leave', 'update_time_entry' => 'Correct time entry', 'mark_quotation' => 'Answer of the client', 'convert_quotation' => 'Quotation to invoice', 'record_payment' => 'Payment received', 'create_note' => 'New note', 'create_team_note' => 'New team note', 'assign_people' => 'Assign people', 'save_client_contact' => 'Contact person', 'answer_client_request' => 'Client request'];
  private const ICON = ['people' => 'users', 'client_note' => 'users', 'note' => 'file-text', 'brief' => 'folder', 'routine' => 'refresh', 'payment' => 'wallet', 'task' => 'check-square', 'todo' => 'check-square', 'project' => 'folder', 'milestone' => 'flag', 'service' => 'layers', 'client' => 'users', 'quotation' => 'file', 'invoice' => 'file', 'meeting' => 'calendar', 'time' => 'clock', 'leave' => 'calendar'];

  /** A row for the browser. */
  public static function card(array $a): array {
    $p = json_decode((string) $a['payload'], true) ?: [];
    $icon = 'edit'; foreach (self::ICON as $k => $i) { if (str_contains($a['type'], $k)) { $icon = $i; break; } }
    $state = $a['status'] === 'pending' && strtotime($a['created_at']) < time() - self::HOURS * 3600 ? 'expired' : $a['status'];
    $upd = str_starts_with($a['type'], 'update_') || in_array($a['type'], ['complete_todo', 'reopen_todo'], true);
    return ['id' => (int) $a['id'], 'head' => self::HEAD[$a['type']] ?? Tools::label($a['type']), 'subject' => $upd ? $a['title'] : '', 'icon' => $icon, 'lines' => $p['lines'] ?? [], 'final' => !empty($p['final']), 'button' => self::button($a['type']) ?? 'Confirm', 'state' => $state, 'result' => $state === 'expired' ? 'Not confirmed within '.self::HOURS.' hours. Ask again if you still need it.' : (string) $a['result'], 'url' => $p['url'] ?? null]; }

  /** Cards of messages: [message id => [card]]. Details of actions the person's role no longer has are left out. */
  public static function forMessages(int $uid, int $conv): array {
    $u = Auth::user(); $may = $u && (int) $u['id'] === $uid ? array_column([...WriteTools::forUser($u), ...ActionTools::forUser($u), ...MoreTools::forUser($u)], 'name', 'name') : [];
    $o = []; foreach (DB::all('SELECT * FROM ai_actions WHERE conversation_id=? AND user_id=? AND message_id IS NOT NULL ORDER BY id LIMIT 400', [$conv, $uid]) as $a) { $o[(int) $a['message_id']][] = isset($may[$a['type']]) ? self::card($a) : ['subject' => '', 'lines' => [['Details', null, 'Your role no longer shows them.']], 'state' => $a['status'] === 'pending' ? 'expired' : $a['status'], 'result' => $a['status'] === 'pending' ? 'Not confirmed.' : '', 'final' => true, 'url' => null] + self::card($a); }
    return $o; }

  /** One line per change for the model, so it knows later what became of it. */
  public static function notes(int $conv, array $messages): array {
    $o = [];
    foreach ($messages ? DB::all('SELECT id, message_id, type, title, status, created_at FROM ai_actions WHERE conversation_id=? AND message_id IN '.DB::in($messages).' ORDER BY id', [$conv, ...$messages]) : [] as $a) {
      $w = ['pending' => strtotime($a['created_at']) < time() - self::HOURS * 3600 ? 'not confirmed, expired' : 'still waits for the user to confirm it', 'approved' => 'started', 'executed' => 'confirmed and done', 'rejected' => 'cancelled', 'failed' => 'confirmed but failed'][$a['status']];
      $o[(int) $a['message_id']][] = '[Change #'.$a['id'].', '.(self::HEAD[$a['type']] ?? $a['type']).' "'.$a['title'].'": '.$w.']'; }
    return $o; }

  /* ---------- decide ---------- */

  private static function own(array $u, int $id): array { return DB::first('SELECT * FROM ai_actions WHERE id=? AND user_id=?', [$id, (int) $u['id']]) ?? throw new HttpException(404, 'This change was not found.'); }

  /** The person pressed the button: check everything again and do it once. Returns the card. */
  public static function confirm(array $u, int $id): array {
    $a = self::own($u, $id);
    if (!self::on()) { throw new HttpException(403, 'Changes through Goraiya are switched off.'); }
    if (!in_array($a['status'], ['pending', 'failed'], true) || strtotime($a['created_at']) < time() - self::HOURS * 3600) { return self::card($a); }
    if (!RateLimiter::hit('ai-write:'.$u['id'], self::PER_HOUR, 3600)) { throw new HttpException(429, 'That is a lot of changes. Please wait a few minutes.'); }
    $p = json_decode((string) $a['payload'], true) ?: [];
    if (!empty($p['final'])) { return self::card($a); }
    try {
      $args = self::resolve($u, $p['args'] ?? [], false);
      /* do what the card says: when the records changed since then, show the new details first */
      [$r, $before, $after] = self::preview($u, $a['type'], $args); $now = isset($r['error']) || isset($r['already_done']) ? [] : self::lines($a['type'], $p['args'] ?? [], $r, $before, $after); }
    catch (\DomainException $e) { return ['note' => $e->getMessage()] + self::card($a); }
    if ($now && !self::same($a['type'], $p['lines'] ?? [], $now)) {
      $p['lines'] = $now; $a['payload'] = self::json($p); $a['status'] = 'pending';
      DB::update('ai_actions', ['payload' => $a['payload'], 'status' => 'pending'], "id=? AND status IN ('pending','failed')", [$id]);
      return ['note' => 'Something changed since this was prepared. Check the details again before you confirm.', 'changed' => true] + self::card($a); }
    /* two clicks, two tabs: only the first one does it */
    if (!DB::update('ai_actions', ['status' => 'approved', 'decided_by' => (int) $u['id'], 'decided_at' => date('Y-m-d H:i:s')], 'id=? AND status=?', [$id, $a['status']])) { return self::card(self::own($u, $id)); }
    Assistant::freshScope();
    $r = self::exec($u, $a['type'], $args, true);
    $ok = !isset($r['error']); $kind = self::kind($a['type']);
    if (isset($r['_unexpected'])) { $p['final'] = true; }
    if ($ok) { $p['record'] = self::recordId($r, $kind); $p['url'] = self::url($r, $kind); }
    DB::update('ai_actions', ['status' => $ok ? 'executed' : 'failed', 'result' => mb_substr((string) ($r['error'] ?? $r['already_done'] ?? $r['message'] ?? 'Done.'), 0, 500), 'payload' => self::json($p)], 'id=?', [$id]);
    [$type, $rid] = $r['_entity'] ?? [null, null];
    Audit::log('ai.change', $type, $rid, ['tool' => $a['type'], 'source' => 'goraiya', 'ok' => $ok] + ($ok ? [] : ['error' => mb_substr((string) $r['error'], 0, 300)]), (int) $u['id']);
    return self::card(self::own($u, $id)); }

  /** Nightly: old changes with their details. */
  public static function prune(): string { return DB::delete('ai_actions', 'created_at<?', [date('Y-m-d H:i:s', time() - 90 * 86400)]).' old changes removed'; }

  public static function cancel(array $u, int $id): array {
    self::own($u, $id);
    DB::update('ai_actions', ['status' => 'rejected', 'result' => 'Cancelled', 'decided_by' => (int) $u['id'], 'decided_at' => date('Y-m-d H:i:s')], "id=? AND status IN ('pending','failed')", [$id]);
    return self::card(self::own($u, $id)); }

  /** Link to the record inside the app. */
  private static function url(array $r, ?string $kind): ?string {
    $x = $kind ? ($r[$kind]['url'] ?? null) : ($r['url'] ?? null);
    foreach ($x ? [] : $r as $v) { if (is_array($v) && isset($v['url'])) { $x = $v['url']; break; } }
    if (!is_string($x)) { return null; }
    $root = rtrim(absolute_url('/'), '/');
    return str_starts_with($x, $root.'/') ? substr($x, strlen($root)) : (str_starts_with($x, '/') ? $x : null); }
  private static function json(array $a): string { return (string) json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION); } }
