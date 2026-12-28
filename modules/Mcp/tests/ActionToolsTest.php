<?php
use Core\{Auth, DB, Settings};
use Modules\Mcp\Services\{ActionTools, Server, Tokens};

/** MCP action tools: listing per permission / feature, read-only mode, projects, clients (duplicates), milestones, draft documents + two-step send, to-dos, meetings, leave apply + two-step decide. */
function at_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $adm = (int) $GLOBALS['ADMIN_ID'];
  $mgr = make_user('manager', 'mgr@at.test', ['name' => 'At Manager']); $emp = make_user('employee', 'emp@at.test', ['name' => 'At Member', 'manager_id' => $mgr]);
  $client = DB::insert('clients', ['name' => 'At Acme', 'company' => 'At Acme Ltd', 'email' => 'hello@atacme.test', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $project = DB::insert('projects', ['name' => 'At Website', 'client_id' => $client, 'status' => 'active', 'manager_id' => $adm, 'created_at' => $now, 'updated_at' => $now]);
  $service = DB::insert('services', ['name' => 'At SEO', 'color' => 'mint', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  return $f = compact('adm', 'mgr', 'emp', 'client', 'project', 'service'); }

/** Act as $uid the way the endpoint does. */
function at_as(int $uid): array { $u = Tokens::account($uid); Auth::actAs($u); return $u; }
function at_call(array $u, string $tool, array $args = []): array {
  [, $b] = Server::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]], $u);
  return [json_decode($b['result']['content'][0]['text'], true), $b['result']['isError']]; }
function at_names(array $u): array { [, $b] = Server::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $u); return array_column($b['result']['tools'], 'name'); }

return [
  'listing: action tools for a super admin, hidden in read-only mode and when a feature is off' => function () {
    $u = at_as(at_fx()['adm']);
    Core\Features::set('feature:meetings', true);
    $names = at_names($u);
    foreach (['create_project', 'create_client', 'update_client', 'create_milestone', 'create_quotation', 'send_invoice', 'create_todo', 'complete_todo', 'add_meeting', 'apply_leave', 'decide_leave'] as $t) { assert_true(in_array($t, $names, true), $t.' listed'); }
    Core\Features::set('feature:quotations', false);
    assert_true(!in_array('create_quotation', at_names($u), true), 'quotations off hides the tool');
    Core\Features::set('feature:quotations', true);
    Settings::set('mcp.mode', 'read');
    assert_true(!in_array('create_client', at_names($u), true), 'read-only hides writes');
    [$r, $err] = at_call($u, 'create_client', ['company' => 'Nope Ltd']);
    assert_true($err && str_contains($r['error'], 'only read'), 'read-only refuses');
    Settings::set('mcp.mode', 'write'); },

  'create_client: created with audit, duplicate company or email refused with the existing id' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'create_client', ['company' => 'At Globex', 'email' => 'ops@globex.test', 'status' => 'active', 'city' => 'Pune']);
    assert_true(!$err, json_encode($r)); assert_eq('At Globex', $r['client']['company']); assert_eq('At Globex', $r['client']['name'], 'name defaults to the company');
    assert_true(str_starts_with($r['client']['url'], 'http'), 'absolute url');
    $a = DB::first("SELECT meta FROM audit_logs WHERE action='mcp.write' AND entity_type='client' AND entity_id=?", [$r['client']['id']]);
    assert_eq('mcp', json_decode($a['meta'], true)['source']);
    [$d, $err] = at_call($u, 'create_client', ['company' => 'at globex']);
    assert_true($err && $d['existing_client_id'] === $r['client']['id'], 'duplicate company');
    [$d, $err] = at_call($u, 'create_client', ['company' => 'Other', 'email' => 'OPS@globex.test']);
    assert_true($err && $d['existing_client_id'] === $r['client']['id'], 'duplicate email'); },

  'update_client: only given fields change, status validated' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'update_client', ['client' => (string) $f['client'], 'city' => 'Mumbai']);
    assert_true(!$err, json_encode($r)); assert_eq('Mumbai', $r['client']['city']); assert_eq('At Acme Ltd', $r['client']['company']);
    [, $err] = at_call($u, 'update_client', ['client' => (string) $f['client'], 'status' => 'gone']);
    assert_true($err, 'bad status refused'); },

  'create_project: manager must manage projects, services and team, links table when present' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'create_project', ['name' => 'At Bad', 'manager' => 'emp@at.test']);
    assert_true($err && str_contains($r['error'], 'cannot manage projects'), 'employee cannot be manager');
    [$r, $err] = at_call($u, 'create_project', ['client' => 'At Acme Ltd', 'services' => ['At SEO'], 'team' => ['emp@at.test'], 'deadline' => date('Y-m-d', strtotime('+30 days'))]);
    assert_true(!$err, json_encode($r));
    $p = DB::find('projects', $r['project']['id']);
    assert_eq($f['service'], (int) $p['service_id']); assert_eq($f['adm'], (int) $p['manager_id']);
    assert_true((bool) DB::value('SELECT 1 FROM project_members WHERE project_id=? AND user_id=?', [$p['id'], $f['emp']]), 'team member added');
    [$r, $err] = at_call($u, 'create_project', ['name' => 'At Internal']);
    assert_true(!$err && DB::value('SELECT service_id FROM projects WHERE id=?', [$r['project']['id']]) === null, 'no service needed'); },

  'milestones: create and update within manageable projects' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'create_milestone', ['project' => 'At Website', 'title' => 'At Launch', 'due_date' => '2027-01-31']);
    assert_true(!$err, json_encode($r)); assert_eq('pending', $r['milestone']['status']);
    [$r2, $err] = at_call($u, 'update_milestone', ['milestone' => (string) $r['milestone']['id'], 'status' => 'completed']);
    assert_true(!$err && $r2['milestone']['status'] === 'completed', json_encode($r2));
    assert_true((bool) DB::value('SELECT completed_at FROM milestones WHERE id=?', [$r['milestone']['id']]), 'completed_at set'); },

  'quotation: draft with server totals, draft-only update, two-step send' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'create_quotation', ['client' => (string) $f['client'], 'items' => [['description' => 'Design', 'qty' => 2, 'rate' => 100, 'tax' => 18]]]);
    assert_true(!$err, json_encode($r)); $q = $r['quotation'];
    assert_eq('draft', $q['status']); assert_eq(236.0, $q['total']);
    [$r, $err] = at_call($u, 'update_quotation', ['quotation' => $q['number'], 'discount' => 36]);
    assert_true(!$err && $r['quotation']['total'] == 200, json_encode($r));
    [$p, $err] = at_call($u, 'send_quotation', ['quotation' => (string) $q['id']]);
    assert_true(!$err && $p['preview'] === true, 'preview'); assert_eq('draft', DB::value('SELECT status FROM quotations WHERE id=?', [$q['id']]), 'preview changes nothing');
    [, $err] = at_call($u, 'send_quotation', ['quotation' => (string) $q['id'], 'confirm' => true]);
    assert_true(!$err); assert_eq('sent', DB::value('SELECT status FROM quotations WHERE id=?', [$q['id']]));
    [$r, $err] = at_call($u, 'update_quotation', ['quotation' => (string) $q['id'], 'title' => 'Late']);
    assert_true($err && str_contains($r['error'], 'only change drafts'), 'sent quotation locked'); },

  'invoice: draft, preview, mark sent, e-mail needs a valid address' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'create_invoice', ['client' => (string) $f['client'], 'items' => [['description' => 'Hosting', 'qty' => 1, 'rate' => 500]], 'due_date' => date('Y-m-d', strtotime('+10 days'))]);
    assert_true(!$err, json_encode($r)); $id = $r['invoice']['id'];
    [$p, $err] = at_call($u, 'send_invoice', ['invoice' => (string) $id]);
    assert_true(!$err && $p['preview'] && $p['status_after'] === 'sent', json_encode($p));
    [, $err] = at_call($u, 'send_invoice', ['invoice' => (string) $id, 'email_to' => 'not-an-email', 'confirm' => true]);
    assert_true($err, 'bad e-mail');
    [, $err] = at_call($u, 'send_invoice', ['invoice' => (string) $id, 'confirm' => true]);
    assert_true(!$err); assert_eq('sent', DB::value('SELECT status FROM invoices WHERE id=?', [$id])); },

  'todos: create for self, complete by title' => function () {
    $u = at_as(at_fx()['adm']);
    [$r, $err] = at_call($u, 'create_todo', ['title' => 'At call vendor', 'due_date' => date('Y-m-d')]);
    assert_true(!$err, json_encode($r));
    [$c, $err] = at_call($u, 'complete_todo', ['todo' => 'At call vendor']);
    assert_true(!$err && $c['todo']['status'] === 'done', json_encode($c)); },

  'add_meeting: notes go through the pipeline, plain meetings need a target' => function () {
    $f = at_fx(); $u = at_as($f['adm']);
    [$r, $err] = at_call($u, 'add_meeting', ['title' => 'At kickoff', 'date' => date('Y-m-d').' 10:00', 'client' => (string) $f['client'], 'notes' => "Asha: Let us start the redesign.\nRavi: Agreed, launch in March."]);
    assert_true(!$err, json_encode($r)); assert_eq('logged', $r['meeting']['status']);
    [$r, $err] = at_call($u, 'add_meeting', ['title' => 'At sync', 'date' => date('Y-m-d', strtotime('+2 days')).' 11:00']);
    assert_true($err, 'no target, no notes refused');
    [$r, $err] = at_call($u, 'add_meeting', ['title' => 'At sync', 'date' => date('Y-m-d', strtotime('+2 days')).' 11:00', 'project' => 'At Website', 'duration_min' => 50]);
    assert_true(!$err && str_contains($r['meeting']['url'], '/meetings/event/'), json_encode($r)); },

  'leave: apply own, decide two-step (preview changes nothing)' => function () {
    $f = at_fx();
    $type = DB::first('SELECT id, name FROM leave_types WHERE active=1 AND paid=0 AND needs_approval=1 LIMIT 1');
    if (!$type) { return; }
    $from = date('Y-m-d', strtotime('next monday +14 days'));
    $mu = at_as($f['mgr']);
    [$r, $err] = at_call($mu, 'apply_leave', ['leave_type' => $type['name'], 'from' => $from]);
    assert_true(!$err, json_encode($r)); assert_eq('pending', $r['request']['status']);
    $u = at_as($f['adm']);
    [$p, $err] = at_call($u, 'decide_leave', ['request' => (string) $r['request']['id'], 'decision' => 'reject']);
    assert_true(!$err && $p['preview'] && $p['warnings'], 'preview warns: note required');
    assert_eq('pending', DB::value('SELECT status FROM leave_requests WHERE id=?', [$r['request']['id']]));
    [, $err] = at_call($u, 'decide_leave', ['request' => (string) $r['request']['id'], 'decision' => 'approve', 'confirm' => true]);
    assert_true(!$err); assert_eq('approved', DB::value('SELECT status FROM leave_requests WHERE id=?', [$r['request']['id']])); },

  'ActionTools::exists' => function () { assert_true(ActionTools::exists('send_invoice')); assert_true(!ActionTools::exists('delete_client')); },
];
