<?php
use Core\{Auth, DB};
use Modules\Mcp\Services\{Server, Tokens};

/** MCP services work: list / create / update services, update_project, bulk linking (preview, confirm, notify switch), paged read tools, absolute links. */
function msv_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $adm = (int) $GLOBALS['ADMIN_ID'];
  $mgr = make_user('manager', 'mgr@msv.test', ['name' => 'Msv Manager']); $emp = make_user('employee', 'emp@msv.test', ['name' => 'Msv Member']);
  $cl = static fn (string $n, string $co) => DB::insert('clients', ['name' => $n, 'company' => $co, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $c1 = $cl('Msv Asha', 'Msv Alpha Ltd'); $c2 = $cl('Msv Ravi', 'Msv Beta Ltd');
  $pr = static fn (string $n, int $c) => DB::insert('projects', ['name' => $n, 'client_id' => $c, 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => 'lav', 'manager_id' => $mgr, 'created_at' => $now, 'updated_at' => $now]);
  $p1 = $pr('Msv Alpha website', $c1); $p2 = $pr('Msv Beta shop', $c2);
  return $f = compact('adm', 'mgr', 'emp', 'c1', 'c2', 'p1', 'p2'); }

/** The token user of $uid (the account itself when tokens are refused for the role), acting as them. */
function msv_as(int $uid): array {
  [$plain] = Tokens::createPat($uid, 'test', 30);
  $u = Tokens::user($plain, '127.0.0.1') ?? Tokens::account($uid) + ['mcp_token_id' => 0, 'mcp_kind' => 'pat', 'mcp_client' => 'test'];
  Auth::actAs($u);
  return $u; }

function msv_call(array $u, string $tool, array $args = []): array {
  [, $b] = Server::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]], $u);
  if (isset($b['error'])) { return [['error' => $b['error']['message']], true]; }
  return [json_decode($b['result']['content'][0]['text'], true), $b['result']['isError']]; }

return [
  'acceptance: create service "SEO", link it to two existing projects, project_status shows it, no project created' => function () {
    $f = msv_fx(); $u = msv_as($f['adm']);
    $projects = (int) DB::value('SELECT COUNT(*) FROM projects');
    [$r, $err] = msv_call($u, 'create_service', ['name' => 'SEO', 'description' => 'Search engine optimisation', 'default_price' => 25000]);
    assert_true(!$err && $r['service']['name'] === 'SEO' && (float) $r['service']['default_price'] === 25000.0, 'service created: '.json_encode($r));
    $sid = (int) $r['service']['id'];
    assert_true(str_starts_with($r['service']['url'], 'http'), 'absolute link');
    [$r, $err] = msv_call($u, 'create_service', ['name' => 'seo']);
    assert_true($err && str_contains($r['error'], 'already exists') && str_contains($r['error'], '#'.$sid), 'duplicate ignoring case names the existing id: '.json_encode($r));
    [$r, $err] = msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p1'], $f['p2'], 999999], 'service_ids' => [$sid]]);
    assert_true(!$err && $r['confirmed'] === false && $r['changes'] === 2 && $r['errors'] === 1, 'preview: '.json_encode($r));
    assert_eq('SEO', $r['projects'][0]['result'][0]['name'] ?? null, 'resulting services');
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM project_service_links WHERE service_id=?', [$sid]), 'preview saves nothing');
    [$r, $err] = msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p1'], $f['p2']], 'service_ids' => [$sid], 'confirm' => true]);
    assert_true(!$err && $r['confirmed'] && $r['saved'] === 2 && $r['projects'][0]['ok'] && $r['projects'][1]['ok'], 'applied: '.json_encode($r));
    foreach ([$f['p1'], $f['p2']] as $pid) {
      [$s, $err] = msv_call($u, 'project_status', ['project' => (string) $pid]);
      assert_true(!$err && in_array('SEO', array_column($s['project']['services'], 'name'), true), 'project_status shows SEO: '.json_encode($s['project']));
      assert_eq($sid, (int) DB::value('SELECT service_id FROM projects WHERE id=?', [$pid]), 'main service in sync');
      assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='projects.project.services' AND entity_id=? AND meta LIKE '%\"source\":\"mcp\"%'", [$pid]), 'each change audited with source mcp'); }
    assert_eq($projects, (int) DB::value('SELECT COUNT(*) FROM projects'), 'no new projects');
    [$r] = msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p1']], 'service_ids' => [$sid], 'confirm' => true]);
    assert_true($r['unchanged'] === 1 && $r['saved'] === 0, 'second run changes nothing'); },

  'read tools: list_services, projects_overview by service with paging and client fields, clients_overview paging' => function () {
    $f = msv_fx(); $u = msv_as($f['adm']);
    $sid = (int) DB::value("SELECT id FROM services WHERE name='SEO'");
    [$r] = msv_call($u, 'list_services');
    $s = array_values(array_filter($r['services'], static fn ($x) => $x['id'] === $sid))[0] ?? null;
    assert_true($s && $s['linked_projects'] === 2 && (float) $s['default_price'] === 25000.0 && $s['status'] === 'active' && str_starts_with($s['url'], 'http'), 'list_services: '.json_encode($s));
    [$r] = msv_call($u, 'projects_overview', ['service' => 'seo', 'limit' => 1]);
    assert_true($r['total'] === 2 && $r['count'] === 1 && $r['has_more'] && $r['limit'] === 1 && $r['page'] === 1, 'paged by service: '.json_encode($r));
    $p = $r['projects'][0];
    assert_true(isset($p['id'], $p['client_id']) && in_array($p['client_company'], ['Msv Alpha Ltd', 'Msv Beta Ltd'], true) && in_array($p['client_contact'], ['Msv Asha', 'Msv Ravi'], true) && $p['services'][0]['name'] === 'SEO' && str_starts_with($p['url'], 'http'), 'separate client fields: '.json_encode($p));
    [$r2] = msv_call($u, 'projects_overview', ['service' => (string) $sid, 'limit' => 1, 'page' => 2]);
    assert_true(!$r2['has_more'] && $r2['projects'][0]['id'] !== $p['id'], 'page 2');
    [$r] = msv_call($u, 'projects_overview', ['no_service' => true, 'limit' => 100]);
    assert_true(!array_intersect([$f['p1'], $f['p2']], array_column($r['projects'], 'id')), 'no_service leaves them out');
    [$r] = msv_call($u, 'clients_overview', ['limit' => 1]);
    assert_true($r['count'] === 1 && $r['total'] >= 2 && $r['has_more'] && isset($r['clients'][0]['id']) && array_key_exists('company', $r['clients'][0]) && array_key_exists('contact', $r['clients'][0]), 'clients paged: '.json_encode($r));
    [$r] = msv_call($u, 'search_records', ['query' => 'Msv', 'limit' => 1]);
    assert_true(isset($r['totals']) && $r['limit'] === 1 && array_key_exists('has_more', $r), 'search paging: '.json_encode($r)); },

  'update_project and update_service: only given fields change; notify switch; validation' => function () {
    $f = msv_fx(); $u = msv_as($f['adm']);
    $sid = (int) DB::value("SELECT id FROM services WHERE name='SEO'");
    [$r, $err] = msv_call($u, 'create_service', ['name' => 'Msv Ads']);
    $ads = (int) $r['service']['id'];
    $before = DB::find('projects', $f['p1']);
    [$r, $err] = msv_call($u, 'update_project', ['project' => (string) $f['p1'], 'add_services' => ['Msv Ads'], 'deadline' => date('Y-m-d', strtotime('+30 days')), 'team' => ['emp@msv.test'], 'priority' => 'high']);
    assert_true(!$err && array_column($r['project']['services'], 'name') === ['SEO', 'Msv Ads'] && $r['project']['team'] === ['Msv Member'], 'updated: '.json_encode($r));
    $after = DB::find('projects', $f['p1']);
    assert_true($after['name'] === $before['name'] && $after['status'] === $before['status'] && $after['priority'] === 'high' && (int) $after['manager_id'] === $f['mgr'], 'other fields kept');
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND url=?", [$f['emp'], '/projects/'.$f['p1']]), 'new member notified');
    [$r, $err] = msv_call($u, 'update_project', ['project' => (string) $f['p1'], 'deadline' => '31-12-2027']);
    assert_true($err && str_contains($r['error'], 'Deadline'), 'validation of the web form: '.json_encode($r));
    $n = (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=?', [$f['mgr']]);
    msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p2']], 'service_ids' => [$ads], 'confirm' => true, 'notify' => false]);
    assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=?', [$f['mgr']]), 'notify false: manager not told');
    msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p2']], 'service_ids' => [$sid], 'mode' => 'replace', 'confirm' => true]);
    assert_eq($n + 1, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=?', [$f['mgr']]), 'manager told by default');
    assert_eq([$sid], Modules\Projects\Services\ServiceCatalog::linkedIds($f['p2']), 'replace mode');
    [$r, $err] = msv_call($u, 'update_service', ['service' => 'Msv Ads', 'default_price' => null, 'status' => 'archived']);
    assert_true(!$err && $r['service']['status'] === 'archived' && $r['service']['default_price'] === null, 'service updated: '.json_encode($r));
    [$r, $err] = msv_call($u, 'link_services_bulk', ['project_ids' => [$f['p2']], 'service_ids' => [$ads]]);
    assert_true(!$err && $r['errors'] === 1 && str_contains($r['projects'][0]['error'], 'archived'), 'archived service cannot be newly linked: '.json_encode($r));
    $e = msv_as($f['emp']);
    [$r, $err] = msv_call($e, 'update_project', ['project' => (string) $f['p1'], 'name' => 'Hijack']);
    assert_true($err, 'employees cannot edit projects'); },

  'ready tasks: a service with a list, its details for managers only, projects start with it or without it' => function () {
    $f = msv_fx(); $u = msv_as($f['adm']); $who = make_user('employee', 'ready@msv.test', ['name' => 'Zz Ready Person']);
    [$r, $e] = msv_call($u, 'create_service', ['name' => 'Msv Ready', 'tasks' => [['title' => 'Kick-off', 'details' => 'Goals are clear.', 'person' => 'ready@msv.test'], ['title' => 'Design', 'days' => 3, 'hours' => 12], ['title' => 'Texts', 'days' => 2, 'after_previous' => false]]]);
    assert_true(!$e, json_encode($r)); assert_eq(3, $r['service']['ready_tasks']); $id = (int) $r['service']['id'];
    [$r] = msv_call($u, 'list_services'); $s = array_column($r['services'], null, 'id')[$id]; assert_eq(3, $s['ready_tasks']); assert_true(!isset($s['task_list']), 'only with one service');
    [$r] = msv_call($u, 'list_services', ['service' => 'Msv Ready']); $s = $r['services'][0]; assert_eq(4, $s['working_days']); foreach (['1. Kick-off (Zz Ready Person, day 1): Goals are clear.', '2. Design (day 2-4, 12 h)', '3. Texts (day 2-3)'] as $x) { assert_true(str_contains($s['task_list'], $x), $x.' in '.$s['task_list']); }
    [$r] = msv_call(msv_as($who), 'list_services', ['service' => 'Msv Ready']); assert_eq(3, $r['services'][0]['ready_tasks']); assert_true(!isset($r['services'][0]['task_list']), 'not for employees'); $u = msv_as($f['adm']);
    [$r, $e] = msv_call($u, 'create_project', ['name' => 'Msv ready one', 'services' => ['Msv Ready']]); assert_true(!$e, json_encode($r)); assert_eq(3, $r['project']['tasks']);
    [$r] = msv_call($u, 'create_project', ['name' => 'Msv ready two', 'services' => ['Msv Ready'], 'ready_tasks' => false]); assert_eq(0, $r['project']['tasks']);
    [$r, $e] = msv_call($u, 'update_service', ['service' => 'Msv Ready', 'tasks' => [['title' => 'X', 'person' => 'Nobody Here At All']]]); assert_true($e, 'unknown person'); assert_eq(3, (int) DB::value('SELECT COUNT(*) FROM service_tasks WHERE service_id=?', [$id]));
    [$r, $e] = msv_call($u, 'update_service', ['service' => 'Msv Ready', 'description' => 'New']); assert_true(!$e); assert_eq(3, $r['service']['ready_tasks'], 'other changes keep the list');
    [$r, $e] = msv_call($u, 'update_service', ['service' => 'Msv Ready', 'tasks' => []]); assert_true(!$e, json_encode($r)); assert_eq(0, $r['service']['ready_tasks']); },
];
