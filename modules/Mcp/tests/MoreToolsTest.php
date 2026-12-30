<?php
use Core\{Auth, DB, Features, Gate, Settings};
use Modules\Ai\Services\{Actions, Tools};
use Modules\Mcp\Services\{MoreTools, Server, Tokens};

/** MCP tools of MoreTools, the wider create/update fields, and what lower roles must not learn: each tool for a role that may and one that may not. */
function mt_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  foreach (['meetings', 'todos', 'leave', 'time', 'quotations', 'invoices', 'notes', 'notices', 'projects'] as $k) { Features::set('feature:'.$k, true); }
  Settings::set('mcp.mode', 'write');
  $x = ['created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]; $adm = (int) $GLOBALS['ADMIN_ID'];
  $hr = make_user('hr', 'hr@mt.test', ['name' => 'Hanna Mtunit']); $mgr = make_user('manager', 'mgr@mt.test', ['name' => 'Milo Mtunit']);
  $emp = make_user('employee', 'emp@mt.test', ['name' => 'Edda Mtunit', 'manager_id' => $mgr]); $out = make_user('employee', 'out@mt.test', ['name' => 'Otto Mtunit']);
  $client = DB::insert('clients', ['name' => 'Mt Contact', 'company' => 'Mt Client Ltd', 'email' => 'hello@mtclient.test', 'status' => 'active'] + $x);
  $hidden = DB::insert('clients', ['name' => 'Mt Veiled Person', 'company' => 'Mt Veiled Ltd', 'email' => 'boss@mtveiled.test', 'status' => 'active'] + $x);
  DB::insert('client_managers', ['client_id' => $client, 'user_id' => $mgr]);
  $p = DB::insert('projects', ['name' => 'Mt Website', 'client_id' => $client, 'status' => 'active', 'manager_id' => $mgr, 'budget' => 98765, 'hourly_rate' => 4321] + $x);
  $secret = DB::insert('projects', ['name' => 'Mt Veiled Plan', 'client_id' => $hidden, 'status' => 'active', 'manager_id' => $adm] + $x);
  foreach ([$emp, $mgr] as $m) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $m]); }
  $task = DB::insert('tasks', ['project_id' => $p, 'title' => 'Mt homepage', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $emp, 'created_by' => $mgr] + $x);
  $ms = DB::insert('milestones', ['project_id' => $p, 'title' => 'Mt launch', 'status' => 'pending']);
  return $f = compact('adm', 'hr', 'mgr', 'emp', 'out', 'client', 'hidden', 'p', 'secret', 'task', 'ms'); }
function mt_as(int $uid): array { DB::query('DELETE FROM rate_limits'); Gate::flush(); $u = Tokens::account($uid); Auth::actAs($u); return $u; }
/** [result, is error] of a tool as this person, the way the endpoint runs it. */
function mt_call(int $uid, string $tool, array $args = []): array {
  [, $b] = Server::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]], mt_as($uid));
  return [json_decode($b['result']['content'][0]['text'], true), $b['result']['isError']]; }
function mt_ok(int $uid, string $tool, array $args = []): array { [$r, $err] = mt_call($uid, $tool, $args); assert_true(!$err, $tool.': '.json_encode($r)); foreach (array_keys($r) as $k) { assert_true($k[0] !== '_', $k.' stays inside'); } return $r; }
function mt_no(int $uid, string $tool, array $args = [], string $says = ''): string { [$r, $err] = mt_call($uid, $tool, $args); assert_true($err, $tool.' refused: '.json_encode($r)); assert_true($says === '' || str_contains($r['error'], $says), $r['error']); return $r['error']; }
function mt_names(int $uid): array { [, $b] = Server::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], mt_as($uid)); return array_column($b['result']['tools'], 'name'); }
/** Two-step: the preview changes nothing, then confirm=true. */
function mt_two(int $uid, string $tool, array $args, callable $state): array {
  $was = $state(); $r = mt_ok($uid, $tool, $args); assert_true($r['preview'] && isset($r['will'], $r['next']), $tool.' previews'); assert_eq($was, $state(), $tool.' preview changes nothing');
  return mt_ok($uid, $tool, $args + ['confirm' => true]); }
function mt_quote(int $client, string $status = 'sent'): array {
  static $n = 0; $n++; $now = date('Y-m-d H:i:s');
  $id = DB::insert('quotations', ['number' => 'MT-Q-'.$n, 'client_id' => $client, 'title' => 'Mt offer', 'status' => $status, 'issue_date' => date('Y-m-d'), 'currency' => 'INR', 'subtotal' => 1000, 'tax_total' => 0, 'discount' => 0, 'total' => 1000, 'created_by' => (int) $GLOBALS['ADMIN_ID'], 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('quotation_items', ['quotation_id' => $id, 'description' => 'Design', 'quantity' => 1, 'unit_price' => 1000, 'tax_rate' => 0, 'amount' => 1000, 'position' => 0]);
  return [$id, 'MT-Q-'.$n]; }

return [
  'listing: every role gets the tools of its own rights, none about pay' => function () {
    $f = mt_fx(); $emp = mt_names($f['emp']); $mgr = mt_names($f['mgr']); $hr = mt_names($f['hr']);
    foreach (['add_subtask', 'update_todo', 'reopen_todo', 'create_routine', 'pause_routine', 'respond_meeting', 'cancel_leave', 'update_time_entry', 'create_note', 'upcoming_meetings'] as $t) { assert_true(in_array($t, $emp, true), 'employee: '.$t); }
    foreach (['add_to_brief', 'update_meeting', 'cancel_meeting', 'assign_meeting', 'mark_quotation', 'convert_quotation', 'record_payment', 'create_team_note', 'decide_leave', 'update_project', 'create_client'] as $t) { assert_true(!in_array($t, $emp, true), 'not for an employee: '.$t); }
    foreach (['add_to_brief', 'update_meeting', 'cancel_meeting', 'assign_meeting', 'mark_quotation', 'convert_quotation', 'record_payment', 'create_team_note'] as $t) { assert_true(in_array($t, $mgr, true), 'manager: '.$t); }
    foreach (['record_payment', 'add_subtask', 'add_to_brief', 'create_team_note'] as $t) { assert_true(!in_array($t, $hr, true), 'not for HR: '.$t); }
    assert_true(in_array('decide_leave', $hr, true) && !in_array('decide_leave', $mgr, true), 'leave is decided by HR');
    foreach ([...$emp, ...$mgr, ...$hr] as $t) { assert_true(!preg_match('/payslip|payroll|salar|bank/', $t), $t); }
    foreach (['add_to_brief', 'update_meeting', 'cancel_meeting', 'assign_meeting', 'mark_quotation', 'convert_quotation', 'record_payment', 'create_team_note'] as $t) { mt_no($f['emp'], $t, ['confirm' => true], 'Not permitted'); }
    mt_no($f['hr'], 'add_subtask', [], 'Not permitted'); },

  'read-only mode refuses the new tools too' => function () {
    $f = mt_fx(); Settings::set('mcp.mode', 'read');
    try { assert_true(!in_array('create_note', mt_names($f['emp']), true)); mt_no($f['emp'], 'create_note', ['title' => 'x', 'text' => 'y'], 'only read'); } finally { Settings::set('mcp.mode', 'write'); } },

  'tasks: milestone, estimate, billable, reopen, subtask' => function () {
    $f = mt_fx();
    $r = mt_ok($f['mgr'], 'create_task', ['project' => 'Mt Website', 'title' => 'Mt footer', 'milestone' => 'Mt launch']); assert_eq($f['ms'], (int) DB::value('SELECT milestone_id FROM tasks WHERE id=?', [$r['task']['id']]));
    mt_ok($f['mgr'], 'update_task', ['task' => $r['task']['id'], 'milestone' => 'none', 'estimated_hours' => 3.5, 'billable' => false, 'status' => 'done']);
    $t = DB::find('tasks', $r['task']['id']); assert_true($t['milestone_id'] === null && (float) $t['estimated_hours'] === 3.5 && !$t['billable'] && $t['status'] === 'done');
    mt_ok($f['mgr'], 'update_task', ['task' => $r['task']['id'], 'status' => 'todo']); assert_eq('todo', DB::value('SELECT status FROM tasks WHERE id=?', [$r['task']['id']]));
    mt_no($f['mgr'], 'update_task', ['task' => $r['task']['id'], 'milestone' => 'Nowhere'], 'no milestone');
    mt_no($f['emp'], 'update_task', ['task' => $f['task'], 'estimated_hours' => 90]);
    $s = mt_ok($f['emp'], 'add_subtask', ['task' => 'Mt homepage', 'title' => 'Mt hero image', 'due_date' => date('Y-m-d', strtotime('+3 days'))]);
    assert_eq($f['task'], (int) DB::value('SELECT parent_id FROM tasks WHERE id=?', [$s['task']['id']]));
    mt_no($f['emp'], 'add_subtask', ['task' => $f['task'], 'title' => 'x', 'assignee' => 'Milo Mtunit'], 'Only people who manage');
    mt_no($f['emp'], 'add_subtask', ['task' => $s['task']['id'], 'title' => 'Deeper']);
    assert_true(!str_contains(mt_no($f['out'], 'add_subtask', ['task' => $f['task'], 'title' => 'x']), 'homepage'), 'an outsider learns no title'); },

  'projects: scope, client, dates, billing and the brief' => function () {
    $f = mt_fx();
    mt_ok($f['mgr'], 'update_project', ['project' => $f['p'], 'scope' => 'Five pages', 'deliverables' => 'Designs', 'start_date' => '2026-01-05', 'billing_type' => 'retainer', 'estimated_hours' => 40]);
    $p = DB::find('projects', $f['p']); assert_true($p['scope'] === 'Five pages' && $p['deliverables'] === 'Designs' && $p['start_date'] === '2026-01-05' && $p['billing_type'] === 'retainer' && (float) $p['estimated_hours'] === 40.0 && (float) $p['budget'] === 98765.0 && (int) $p['client_id'] === $f['client'], json_encode($p));
    mt_no($f['emp'], 'update_project', ['project' => $f['p'], 'scope' => 'x'], 'Not permitted');
    mt_ok($f['mgr'], 'add_to_brief', ['project' => 'Mt Website', 'text' => 'First <b>words</b>']); mt_ok($f['mgr'], 'add_to_brief', ['project' => 'Mt Website', 'text' => 'Second words']);
    $b = (string) DB::value('SELECT body_html FROM project_briefs WHERE project_id=?', [$f['p']]); assert_true(str_contains($b, 'First &lt;b&gt;') && strpos($b, 'Second words') > strpos($b, 'First'), $b);
    mt_no($f['mgr'], 'add_to_brief', ['project' => $f['secret'], 'text' => 'x']); },

  'to-dos: update, reopen, routines' => function () {
    $f = mt_fx(); $id = mt_ok($f['emp'], 'create_todo', ['title' => 'Mt call back'])['todo']['id'];
    mt_ok($f['emp'], 'update_todo', ['todo' => 'Mt call back', 'title' => 'Mt call back soon', 'priority' => 'high', 'due_date' => date('Y-m-d', strtotime('+2 days')), 'status' => 'in_progress', 'estimated_hours' => 1]);
    $t = DB::find('todos', $id); assert_true($t['title'] === 'Mt call back soon' && $t['priority'] === 'high' && $t['stage'] === 'in_progress', json_encode($t));
    mt_no($f['out'], 'update_todo', ['todo' => $id, 'title' => 'x'], 'that you can see'); mt_no($f['emp'], 'reopen_todo', ['todo' => $id], 'still open');
    mt_ok($f['emp'], 'complete_todo', ['todo' => $id]); mt_ok($f['emp'], 'reopen_todo', ['todo' => 'Mt call back soon']); assert_eq('open', DB::value('SELECT status FROM todos WHERE id=?', [$id]));
    $for = mt_ok($f['mgr'], 'create_todo', ['title' => 'Mt from above', 'assignee' => 'emp@mt.test'])['todo']['id']; mt_no($f['emp'], 'update_todo', ['todo' => $for, 'due_date' => ''], 'Only the person who assigned');
    $r = mt_ok($f['emp'], 'create_routine', ['title' => 'Mt weekly report', 'repeat' => 'weekly', 'weekdays' => ['Mon', 'friday']])['routine'];
    assert_eq([$f['emp'], 1], array_map('intval', array_values(DB::first('SELECT assignee_id, active FROM todo_series WHERE id=?', [$r['id']]))));
    mt_no($f['emp'], 'create_routine', ['title' => 'x', 'repeat' => 'daily', 'assignee' => 'hr@mt.test']); mt_no($f['emp'], 'create_routine', ['title' => 'x', 'repeat' => 'daily', 'project' => 'Mt Website'], 'cannot add tasks');
    mt_no($f['out'], 'pause_routine', ['routine' => $r['id']], 'No routine'); mt_ok($f['emp'], 'pause_routine', ['routine' => 'Mt weekly report']); assert_eq(0, (int) DB::value('SELECT active FROM todo_series WHERE id=?', [$r['id']]));
    mt_no($f['emp'], 'pause_routine', ['routine' => $r['id']], 'already paused'); mt_ok($f['emp'], 'pause_routine', ['routine' => $r['id'], 'action' => 'resume']); assert_eq(1, (int) DB::value('SELECT active FROM todo_series WHERE id=?', [$r['id']])); },

  'meetings: plan with people, move, answer, cancel in two steps' => function () {
    $f = mt_fx(); $at = date('Y-m-d', strtotime('+6 days')).' 11:00';
    $m = mt_ok($f['mgr'], 'add_meeting', ['title' => 'Mt planning', 'date' => $at, 'attendees' => ['Edda Mtunit'], 'agenda' => 'Budget'])['meeting']; $id = (int) $m['id'];
    assert_eq(['Edda Mtunit'], $m['attendees']);
    $up = mt_ok($f['emp'], 'upcoming_meetings'); assert_eq([$id], array_column($up['meetings'], 'id')); assert_eq([], mt_ok($f['out'], 'upcoming_meetings', ['all' => true])['meetings'], 'nothing for an outsider');
    mt_ok($f['emp'], 'respond_meeting', ['meeting' => 'Mt planning', 'answer' => 'maybe']); assert_eq('maybe', mt_ok($f['emp'], 'upcoming_meetings')['meetings'][0]['my_answer']);
    assert_true(!str_contains(mt_no($f['out'], 'respond_meeting', ['meeting' => $id, 'answer' => 'yes']), 'planning'), 'no title for an outsider');
    $r = mt_ok($f['mgr'], 'update_meeting', ['meeting' => $id, 'date' => date('Y-m-d', strtotime('+7 days')).' 15:00', 'add_attendees' => ['Hanna Mtunit'], 'title' => 'Mt planning 2']);
    $a = DB::find('client_activities', $id); assert_true(str_ends_with($a['occurred_at'], '15:00:00') && $a['title'] === 'Mt planning 2' && $a['body'] === 'Budget', json_encode($a)); assert_eq(1800, strtotime($a['ends_at']) - strtotime($a['occurred_at']));
    assert_true(in_array('Hanna Mtunit', $r['meeting']['attendees'], true) && in_array('Edda Mtunit', $r['meeting']['attendees'], true));
    $r = mt_ok($f['mgr'], 'update_meeting', ['meeting' => $id, 'remove_attendees' => ['Hanna Mtunit']]); assert_true(!in_array('Hanna Mtunit', $r['meeting']['attendees'], true));
    mt_two($f['mgr'], 'cancel_meeting', ['meeting' => $id, 'note' => 'Not needed'], static fn () => DB::value('SELECT meeting_status FROM client_activities WHERE id=?', [$id])); assert_eq('cancelled', DB::value('SELECT meeting_status FROM client_activities WHERE id=?', [$id]));
    mt_no($f['mgr'], 'cancel_meeting', ['meeting' => $id], 'cancelled'); mt_no($f['emp'], 'respond_meeting', ['meeting' => $id, 'answer' => 'yes'], 'cancelled');
    $own = mt_ok($f['adm'], 'add_meeting', ['title' => 'Mt board', 'date' => $at, 'client' => $f['hidden']])['meeting']['id'];
    assert_true(!str_contains(mt_no($f['mgr'], 'update_meeting', ['meeting' => $own, 'title' => 'x']), 'board')); },

  'meetings: notes to sort go to a client; the client of somebody else is refused' => function () {
    $f = mt_fx(); $day = date('Y-m-d').' 09:00';
    $t = mt_ok($f['mgr'], 'add_meeting', ['title' => 'Mt unsorted chat', 'date' => $day, 'notes' => 'We spoke about the footer colours and agreed on a darker shade for the whole page.'])['meeting']; assert_eq('to_sort', DB::value('SELECT status FROM meeting_transcripts WHERE id=?', [$t['id']]));
    mt_no($f['mgr'], 'assign_meeting', ['meeting' => $t['id'], 'client' => 'Mt Veiled Ltd']);
    mt_ok($f['mgr'], 'assign_meeting', ['meeting' => 'Mt unsorted chat', 'client' => 'Mt Client Ltd']); assert_eq([$f['client'], 'linked'], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, DB::first('SELECT client_id, status FROM meeting_transcripts WHERE id=?', [$t['id']]))));
    mt_no($f['mgr'], 'assign_meeting', ['meeting' => $t['id'], 'client' => 'Mt Client Ltd'], 'to sort'); },

  'leave: own requests only, withdraw or ask HR, two steps' => function () {
    $f = mt_fx(); $lt = (int) DB::value('SELECT id FROM leave_types WHERE active=1 AND needs_approval=1 ORDER BY id LIMIT 1'); $d = date('Y-m-d', strtotime('next wednesday +3 weeks'));
    $new = static fn (string $st, int $w) => DB::insert('leave_requests', ['user_id' => $f['emp'], 'leave_type_id' => $lt, 'start_date' => $x = date('Y-m-d', strtotime("$d +$w weeks")), 'end_date' => $x, 'days' => 1, 'reason' => 'Mt private reason', 'status' => $st, 'created_at' => date('Y-m-d H:i:s')]);
    $a = $new('pending', 0); $st = static fn () => DB::first('SELECT status, cancel_requested_at FROM leave_requests WHERE id=?', [$a]);
    foreach (['out', 'mgr', 'hr'] as $w) { assert_true(!str_contains(mt_no($f[$w], 'cancel_leave', ['request' => $a, 'confirm' => true], 'You have no leave request'), 'private')); }
    mt_two($f['emp'], 'cancel_leave', ['request' => $a], $st); assert_eq('cancelled', $st()['status']);
    $b = $new('approved', 1); mt_no($f['emp'], 'cancel_leave', ['request' => $b], 'reason'); $st = static fn () => DB::first('SELECT status, cancel_requested_at FROM leave_requests WHERE id=?', [$b]);
    mt_two($f['emp'], 'cancel_leave', ['request' => $b, 'reason' => 'Plans changed'], $st); assert_true($st()['status'] === 'approved' && $st()['cancel_requested_at'] !== null);
    $r = mt_ok($f['emp'], 'leave_requests'); assert_true(str_contains(json_encode($r), '"id":'.$b), 'ids are listed');
    mt_no($f['mgr'], 'decide_leave', ['request' => $b, 'decision' => 'approve', 'confirm' => true], 'Not permitted');
    /* somebody who holds the approve right without being HR still learns nothing about the leave of direct reports, and cannot decide it */
    $role = (int) DB::value("SELECT id FROM roles WHERE slug='manager'"); DB::insert('role_permissions', ['role_id' => $role, 'permission' => 'hr.leave.approve']); Gate::flush();
    try { assert_true(!str_contains(json_encode(mt_call($f['mgr'], 'leave_requests', ['person' => 'Edda Mtunit'])), 'Mt private reason')); mt_no($f['mgr'], 'decide_leave', ['request' => $b, 'decision' => 'approve', 'confirm' => true], 'Not permitted'); }
    finally { DB::delete('role_permissions', 'role_id=? AND permission=?', [$role, 'hr.leave.approve']); Gate::flush(); }
    assert_true(!str_contains(json_encode(mt_call($f['mgr'], 'leave_requests', ['person' => 'Edda Mtunit'])), 'Mt private reason')); },

  'time: own finished entries only' => function () {
    $f = mt_fx(); $day = date('Y-m-d', strtotime('-1 day')); $e = static fn (int $uid, string $a, string $b) => DB::insert('time_entries', ['user_id' => $uid, 'project_id' => $f['p'], 'started_at' => "$day $a:00", 'ended_at' => "$day $b:00", 'duration_seconds' => strtotime($b) - strtotime($a), 'source' => 'manual', 'status' => 'approved', 'billable' => 1, 'is_running' => 0, 'created_at' => date('Y-m-d H:i:s')]);
    $mine = $e($f['emp'], '09:00', '10:00'); $other = $e($f['mgr'], '09:00', '10:00');
    $r = mt_ok($f['emp'], 'update_time_entry', ['date' => $day, 'at' => '09:30', 'description' => 'Mt header', 'task' => 'Mt homepage']); assert_eq($mine, $r['entry']['id']);
    $t = DB::find('time_entries', $mine); assert_true($t['description'] === 'Mt header' && (int) $t['task_id'] === $f['task'] && $t['ended_at'] === "$day 10:00:00", json_encode($t));
    mt_no($f['emp'], 'update_time_entry', ['entry' => $other, 'description' => 'x'], 'You have no time entry'); mt_no($f['hr'], 'update_time_entry', ['entry' => $mine, 'description' => 'x'], 'You have no time entry');
    assert_true(!str_contains(mt_no($f['emp'], 'update_time_entry', ['entry' => $mine, 'project' => (string) $f['secret']]), 'Veiled Plan')); },

  'billing: answer, convert, payment, each in two steps' => function () {
    $f = mt_fx(); [$q, $no] = mt_quote($f['client']); [$hid, $hno] = mt_quote($f['hidden']); $st = static fn () => DB::first('SELECT status, invoice_id FROM quotations WHERE id=?', [$q]);
    mt_no($f['mgr'], 'mark_quotation', ['quotation' => $hno, 'status' => 'accepted'], 'among those of your clients'); mt_no($f['mgr'], 'convert_quotation', ['quotation' => $no], 'Only accepted');
    mt_two($f['mgr'], 'mark_quotation', ['quotation' => $no, 'status' => 'accepted'], $st); assert_eq('accepted', $st()['status']);
    $r = mt_two($f['mgr'], 'convert_quotation', ['quotation' => $no], $st); $inv = (int) $st()['invoice_id']; assert_eq($inv, $r['invoice']['id']); mt_no($f['mgr'], 'convert_quotation', ['quotation' => $no], 'already converted'); mt_no($f['mgr'], 'mark_quotation', ['quotation' => $no, 'status' => 'rejected'], 'already converted');
    $paid = static fn () => (float) DB::value('SELECT amount_paid FROM invoices WHERE id=?', [$inv]);
    mt_no($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'cash', 'amount' => 5000], 'between'); mt_no($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'cash', 'paid_on' => date('Y-m-d', strtotime('+2 days'))], 'not in the future'); mt_no($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'gold'], 'method');
    mt_two($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'upi', 'amount' => 400, 'reference' => 'MT1'], $paid); assert_eq(400.0, $paid()); mt_two($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'cash'], $paid); assert_eq(1000.0, $paid());
    mt_no($f['mgr'], 'record_payment', ['invoice' => $inv, 'method' => 'cash'], 'already paid'); },

  'notes: personal ones stay private, team notes reach only the own team' => function () {
    $f = mt_fx(); $r = mt_ok($f['emp'], 'create_note', ['title' => 'Mt diary', 'text' => "Line <script>\n\nTwo"]); $n = DB::find('notes', $r['note']['id']);
    assert_true((int) $n['user_id'] === $f['emp'] && !str_contains($n['body_html'], '<script'), $n['body_html']);
    foreach (['mgr', 'adm'] as $w) { assert_true(!str_contains(json_encode(mt_call($f[$w], 'search_records', ['query' => 'Mt diary'])), 'Line'), 'nobody else finds it'); }
    $log = (string) DB::value("SELECT GROUP_CONCAT(COALESCE(meta,'')) FROM audit_logs WHERE entity_type='note'"); assert_true(!str_contains($log, 'diary'), 'no title in the activity log');
    $cnt = static fn () => (int) DB::value('SELECT COUNT(*) FROM notices');
    mt_no($f['mgr'], 'create_team_note', ['title' => 'x', 'text' => 'y', 'audience' => 'all', 'confirm' => true], 'own team'); mt_no($f['mgr'], 'create_team_note', ['title' => 'x', 'text' => 'y', 'audience' => 'people', 'people' => ['Otto Mtunit'], 'confirm' => true], 'cannot write');
    $r = mt_two($f['mgr'], 'create_team_note', ['title' => 'Mt rules', 'text' => 'Be kind', 'audience' => 'people', 'people' => ['Edda Mtunit']], $cnt); $x = DB::find('notices', $r['team_note']['id']); assert_eq(['Mt rules', $f['mgr']], [$x['title'], (int) $x['created_by']]);
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND url LIKE ?", [$f['emp'], '%/notices/'.$x['id'].'%']), 'told');
    mt_two($f['adm'], 'create_team_note', ['title' => 'Mt all', 'text' => 'Hello', 'audience' => 'all', 'notify' => false], $cnt); },

  'leaks: clients, prices and projects a person cannot see' => function () {
    $f = mt_fx(); $x = ['created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')];
    foreach ([['company' => 'Mt Veiled Ltd'], ['company' => 'New one', 'email' => 'boss@mtveiled.test']] as $in) { [$r, $err] = mt_call($f['mgr'], 'create_client', $in); assert_true($err && !isset($r['existing_client_id']) && !str_contains(json_encode($r), 'Veiled') && !str_contains(json_encode($r), '#'.$f['hidden']), json_encode($r)); }
    $svc = DB::insert('services', ['name' => 'Mt Care plan', 'price' => 77777, 'color' => 'mint', 'status' => 'active'] + $x);
    assert_true(!str_contains(json_encode(mt_ok($f['emp'], 'list_services')), '77777'), 'no price for an employee'); assert_true(str_contains(json_encode(mt_ok($f['mgr'], 'list_services')), '77777'), 'price for a project manager');
    DB::insert('project_service_links', ['project_id' => $f['secret'], 'service_id' => $svc]);
    foreach (['project_status' => ['project' => 'Mt Veiled Plan'], 'client_summary' => ['client' => 'Mt Veiled Ltd'], 'projects_overview' => [], 'search_records' => ['query' => 'Mt Veiled'], 'tasks_for' => ['person' => 'Otto Mtunit'], 'upcoming_meetings' => ['all' => true], 'meetings' => []] as $t => $a) {
      foreach (['emp', 'out'] as $w) { $r = json_encode(mt_call($f[$w], $t, $a)[0]); assert_true(!preg_match('/Mt Veiled (Person|Plan"|sync)|boss@|98765|4321/', preg_replace('/"(error|query)":"[^"]*"/', '', $r)), "$w $t: $r"); } } },

  'people: assign several at once to clients and projects, take off, manager, each role within its rights' => function () {
    $f = mt_fx(); $x = ['created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]; $two = make_user('manager', 'two@mt.test', ['name' => 'Vera Mtunit']);
    $b = DB::insert('clients', ['name' => 'Mt Second', 'status' => 'active'] + $x); $team = static fn (int $c): array => array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=? ORDER BY user_id', [$c]));
    $all = static fn (): array => [$team($f['client']), $team($b), DB::column('SELECT user_id FROM project_members WHERE project_id=? ORDER BY user_id', [$f['p']])];
    $r = mt_two($f['adm'], 'assign_people', ['people' => ['Vera'], 'clients' => ['Mt Client Ltd', (string) $b], 'projects' => ['Mt Website']], $all);
    assert_eq(3, count($r['changes'])); assert_eq(['Milo Mtunit', 'Milo Mtunit, Vera Mtunit'], [$r['changes'][0]['before'], $r['changes'][0]['after']]); assert_eq([$f['mgr'], $two], $team($f['client'])); assert_eq([$two], $team($b)); assert_true(in_array($two, array_map('intval', $all()[2]), true));
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND title LIKE 'You were assigned to%'", [$two]), 'told');
    assert_true(isset(mt_ok($f['adm'], 'assign_people', ['people' => ['Vera'], 'clients' => ['Mt Client Ltd']])['already_done']));
    mt_two($f['adm'], 'assign_people', ['people' => ['Vera'], 'projects' => ['Mt Website'], 'project_role' => 'manager'], static fn () => DB::value('SELECT manager_id FROM projects WHERE id=?', [$f['p']])); assert_eq($two, (int) DB::value('SELECT manager_id FROM projects WHERE id=?', [$f['p']]));
    mt_no($f['adm'], 'assign_people', ['people' => ['Edda'], 'projects' => ['Mt Website'], 'project_role' => 'manager'], 'cannot manage projects'); mt_no($f['adm'], 'update_project', ['project' => 'Mt Website', 'manager' => 'Edda'], 'cannot manage projects');
    mt_no($f['adm'], 'assign_people', ['people' => ['Edda'], 'clients' => ['Mt Second']], 'account team'); mt_ok($f['adm'], 'update_project', ['project' => 'Mt Website', 'manager' => 'Milo']);
    mt_no($f['adm'], 'assign_people', ['people' => ['Vera'], 'clients' => ['Mt Second', 'Mt Nowhere']], 'No client'); mt_no($f['adm'], 'assign_people', ['people' => ['Vera']], 'Name the clients');
    mt_two($f['adm'], 'assign_people', ['people' => ['Vera'], 'clients' => ['Mt Client Ltd', 'Mt Second'], 'action' => 'remove'], $all); assert_eq([[$f['mgr']], []], [$team($f['client']), $team($b)]);
    /* the fields of one record: the others stay, the rest of the client stays */
    $c = mt_ok($f['adm'], 'update_client', ['client' => 'Mt Client Ltd', 'add_team' => ['Vera']]); assert_eq(['Milo Mtunit', 'Vera Mtunit'], $c['client']['account_team']); assert_eq('hello@mtclient.test', DB::value('SELECT email FROM clients WHERE id=?', [$f['client']]));
    assert_eq(['Milo Mtunit'], mt_ok($f['adm'], 'update_client', ['client' => 'Mt Client Ltd', 'city' => 'Pune', 'remove_team' => ['Vera']])['client']['account_team']); assert_eq(['Milo Mtunit'], mt_ok($f['mgr'], 'client_summary', ['client' => 'Mt Client Ltd'])['account_team']);
    $p = mt_ok($f['adm'], 'update_project', ['project' => 'Mt Website', 'remove_team' => ['Vera']])['project']['team']; assert_eq(['Edda Mtunit', 'Milo Mtunit'], $p); assert_true(in_array('Vera Mtunit', mt_ok($f['adm'], 'update_project', ['project' => 'Mt Website', 'add_team' => ['Vera']])['project']['team'], true)); mt_ok($f['adm'], 'update_project', ['project' => 'Mt Website', 'remove_team' => ['Vera']]);
    /* roles */
    foreach (['emp', 'hr'] as $w) { mt_no($f[$w], 'assign_people', ['people' => ['me'], 'clients' => ['Mt Client Ltd'], 'confirm' => true], 'Not permitted'); }
    if (!Gate::allows('crm.clients.view_all', mt_as($f['mgr']))) { mt_no($f['mgr'], 'assign_people', ['people' => ['me'], 'clients' => ['Mt Veiled Ltd'], 'confirm' => true], 'No client'); mt_no($f['mgr'], 'assign_people', ['people' => ['me'], 'clients' => ['Mt Client Ltd'], 'action' => 'remove'], 'no longer see'); }
    assert_eq([$f['mgr']], $team($f['client'])); },

  'clients: contact persons and answers to requests' => function () {
    $f = mt_fx(); $n = static fn () => (int) DB::value('SELECT COUNT(*) FROM client_contacts WHERE client_id=?', [$f['client']]);
    mt_ok($f['mgr'], 'save_client_contact', ['client' => 'Mt Client Ltd', 'name' => 'Mt Person', 'designation' => 'Owner', 'email' => 'p@mtclient.test', 'main' => true]); assert_eq(1, $n());
    mt_ok($f['mgr'], 'save_client_contact', ['client' => 'Mt Client Ltd', 'name' => 'Mt Person', 'designation' => 'Director']); $c = DB::first('SELECT * FROM client_contacts WHERE client_id=?', [$f['client']]); assert_eq([1, 'Director', 'p@mtclient.test', 1], [$n(), $c['designation'], $c['email'], (int) $c['is_primary']], 'the rest stays');
    assert_true(isset(mt_ok($f['mgr'], 'save_client_contact', ['client' => 'Mt Client Ltd', 'name' => 'Mt Person', 'designation' => 'Director'])['already_done'])); mt_no($f['emp'], 'save_client_contact', ['client' => 'Mt Client Ltd', 'name' => 'Nope'], 'Not permitted');
    Features::set('feature:client_links', true); $now = date('Y-m-d H:i:s'); $req = static fn (string $t) => DB::insert('client_requests', ['client_id' => $f['client'], 'body' => $t, 'status' => 'new', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now]); $st = static fn (int $id) => DB::value('SELECT status FROM client_requests WHERE id=?', [$id]);
    $a = $req('Mt please change the banner'); mt_no($f['mgr'], 'answer_client_request', ['request' => (string) $a, 'answer' => 'task', 'project' => 'Mt Website', 'assignee' => 'Otto']);
    $r = mt_two($f['mgr'], 'answer_client_request', ['request' => (string) $a, 'answer' => 'task', 'project' => 'Mt Website', 'assignee' => 'Edda', 'due_date' => date('Y-m-d', strtotime('+2 days'))], static fn () => $st($a)); assert_eq('accepted', $st($a)); assert_eq([$f['p'], $f['emp']], array_map('intval', array_values(DB::first('SELECT project_id, assignee_id FROM tasks WHERE id=?', [$r['task']['id']]))));
    assert_true(isset(mt_ok($f['mgr'], 'answer_client_request', ['request' => (string) $a, 'answer' => 'done', 'confirm' => true])['already_done'])); $b = $req('Mt second wish'); mt_two($f['mgr'], 'answer_client_request', ['request' => (string) $b, 'answer' => 'decline', 'note' => 'Not in the plan'], static fn () => $st($b)); assert_eq(['declined', 'Not in the plan'], [$st($b), DB::value('SELECT decline_note FROM client_requests WHERE id=?', [$b])]);
    mt_no($f['emp'], 'answer_client_request', ['request' => (string) $b, 'answer' => 'done'], 'Not permitted'); },

  'chat: a card for each new tool, nothing saved before the click, roles checked' => function () {
    $f = mt_fx(); $u = mt_as($f['emp']); $u = Auth::user(); Settings::set('ai.actions', '1');
    $conv = DB::insert('ai_conversations', ['user_id' => $f['emp'], 'title' => 'Mt', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    $areas = Actions::areas($u); assert_eq(['create_note'], array_column($areas['notes'], 'name')); assert_true(!isset($areas['billing']) && !in_array('cancel_meeting', array_column($areas['meetings'] ?? [], 'name'), true));
    [$t, $id] = Actions::propose($u, $conv, 'add_subtask', ['task' => 'Mt homepage', 'title' => 'Mt chat subtask'], 0); assert_true((bool) $id, $t); assert_true(!str_contains($t, '_card')); assert_true(!DB::value("SELECT 1 FROM tasks WHERE title='Mt chat subtask'"));
    $c = Actions::confirm($u, $id); assert_eq('executed', $c['state'], json_encode($c)); assert_eq('/tasks/'.DB::value("SELECT id FROM tasks WHERE title='Mt chat subtask'"), $c['url']);
    [$t, $id] = Actions::propose($u, $conv, 'create_note', ['title' => 'Mt chat note', 'text' => 'Hi'], 0); assert_eq('executed', Actions::confirm($u, $id)['state'], $t); assert_true((bool) DB::value("SELECT 1 FROM notes WHERE title='Mt chat note' AND user_id=?", [$f['emp']]));
    [$t, $id] = Actions::propose($u, $conv, 'create_team_note', ['title' => 'x', 'text' => 'y', 'audience' => 'team'], 0); assert_true($id === null && str_contains($t, 'Not permitted'), $t);
    $td = mt_ok($f['emp'], 'create_todo', ['title' => 'Mt chat todo'])['todo']['id']; $u = Auth::user();
    [$t, $id] = Actions::propose($u, $conv, 'update_todo', ['todo' => 'Mt chat todo', 'status' => 'review'], 0); assert_true((bool) $id, $t); assert_eq('executed', Actions::confirm($u, $id)['state']); assert_eq('review', DB::value('SELECT stage FROM todos WHERE id=?', [$td]));
    [$q, $no] = mt_quote($f['client'], 'accepted'); mt_as($f['mgr']); $m = Auth::user(); $conv = DB::insert('ai_conversations', ['user_id' => $f['mgr'], 'title' => 'Mt', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    [$t, $id] = Actions::propose($m, $conv, 'convert_quotation', ['quotation' => $no], 0); assert_true((bool) $id, $t); assert_eq(null, DB::value('SELECT invoice_id FROM quotations WHERE id=?', [$q])); $c = Actions::confirm($m, $id); assert_eq('executed', $c['state'], json_encode($c)); assert_true((int) DB::value('SELECT invoice_id FROM quotations WHERE id=?', [$q]) > 0); },

  'an unexpected failure is marked for the chat and hidden from an app; a refusal is not marked' => function () {
    $f = mt_fx();
    foreach ([['Modules\\Mcp\\Services\\WriteTools', 'add_task_comment', ['task' => (string) $f['task'], 'body' => 'x'], 'task_comments'], ['Modules\\Mcp\\Services\\ActionTools', 'create_milestone', ['project' => (string) $f['p'], 'title' => 'x'], 'milestones'], [MoreTools::class, 'create_note', ['title' => 'x', 'text' => 'y'], 'notes']] as [$c, $tool, $args, $table]) {
      $u = mt_as($f['mgr']); DB::query("RENAME TABLE $table TO mt_away"); $log = ini_set('error_log', '/dev/null');
      try { $r = $c::exec($u, $tool, $args); [$out, $err] = mt_call($f['mgr'], $tool, $args); } finally { DB::query("RENAME TABLE mt_away TO $table"); ini_set('error_log', (string) $log); }
      assert_true(($r['_unexpected'] ?? false) === true, $tool.' '.json_encode($r)); assert_true($err && array_keys($out) === ['error'] && !str_contains($out['error'], 'SQLSTATE'), json_encode($out)); }
    assert_true(!isset(MoreTools::exec(mt_as($f['emp']), 'create_team_note', [])['_unexpected']) && !isset(MoreTools::exec(mt_as($f['mgr']), 'create_note', ['title' => ''])['_unexpected'])); },
];
