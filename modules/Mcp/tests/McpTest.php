<?php
use Core\{Auth, DB, Settings};
use Modules\Mcp\Controllers\McpController;
use Modules\Mcp\Services\{OAuth, Server, Tokens};

/** MCP server: protocol, token auth, 401 discovery, tools per permission, read and write tools, read-only mode, OAuth code + PKCE, refresh rotation. */
function mcp_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $mgr = make_user('manager', 'mgr@mcp.test', ['name' => 'Mcp Manager']); $emp = make_user('employee', 'emp@mcp.test', ['name' => 'Mcp Member']); $out = make_user('employee', 'out@mcp.test', ['name' => 'Mcp Outsider']);
  $client = DB::insert('clients', ['name' => 'Mcp Acme', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('client_managers', ['client_id' => $client, 'user_id' => $mgr]);
  $project = DB::insert('projects', ['name' => 'Mcp Website', 'client_id' => $client, 'status' => 'active', 'manager_id' => $mgr, 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('project_members', ['project_id' => $project, 'user_id' => $emp]);
  $task = DB::insert('tasks', ['project_id' => $project, 'title' => 'Mcp homepage', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $emp, 'created_by' => $mgr, 'created_at' => $now, 'updated_at' => $now]);
  $service = DB::insert('services', ['name' => 'Mcp SEO', 'color' => 'mint', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $adm = (int) $GLOBALS['ADMIN_ID'];
  return $f = compact('adm', 'mgr', 'emp', 'out', 'client', 'project', 'task', 'service'); }

/** A personal token for $uid and the user it resolves to (acting as that user, as the endpoint does). */
function mcp_as(int $uid): array {
  [$plain] = Tokens::createPat($uid, 'test', 30);
  $u = Tokens::user($plain, '127.0.0.1');
  Auth::actAs($u);
  return [$plain, $u]; }

function mcp_rpc(array $u, string $method, array $params = [], int|string $id = 1): array { [, $body] = Server::handle(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], $u); return $body; }
function mcp_call(array $u, string $tool, array $args = []): array { $r = mcp_rpc($u, 'tools/call', ['name' => $tool, 'arguments' => $args])['result']; return [json_decode($r['content'][0]['text'], true), $r['isError']]; }
function mcp_names(array $u): array { return array_column(mcp_rpc($u, 'tools/list')['result']['tools'], 'name'); }

/** POST /mcp through the router with a bearer token and a raw body. */
function mcp_http(?string $token, string $body, array $headers = []): Core\Response {
  unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_MCP_PROTOCOL_VERSION']);
  if ($token !== null) { $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token; }
  foreach ($headers as $k => $v) { $_SERVER['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v; }
  McpController::$body = $body;
  try { return http('POST', '/mcp', [], false); }
  finally { McpController::$body = null; unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_MCP_PROTOCOL_VERSION']); } }

/** Register a client and run the consent page as $uid; returns [client_id, redirect, verifier, code]. */
function mcp_code(int $uid, string $redirect = 'https://claude.ai/api/mcp/auth_callback'): array {
  [$st, $c] = OAuth::register(['redirect_uris' => [$redirect], 'client_name' => 'Claude'], '127.0.0.1');
  assert_eq(201, $st, 'registered');
  $v = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
  $q = ['response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => $redirect, 'code_challenge' => OAuth::challenge($v), 'code_challenge_method' => 'S256', 'state' => 'xyz', 'resource' => absolute_url('/mcp')];
  act_as($uid);
  $page = http('GET', '/oauth/authorize?'.http_build_query($q));
  assert_eq(200, $page->status(), 'consent page');
  assert_true(str_contains($page->body(), 'Claude wants to access Niyanta as'), 'consent text');
  assert_true(str_contains($page->headers()['Content-Security-Policy'] ?? '', "form-action 'self' ".Modules\Mcp\Services\Mcp::origin($redirect)), 'redirect origin allowed in form-action');
  $res = http('POST', '/oauth/authorize', $q + ['decision' => 'allow']);
  $loc = (string) ($res->headers()['Location'] ?? '');
  assert_true(str_starts_with($loc, $redirect.'?'), 'redirects back to the app: '.$loc);
  parse_str((string) parse_url($loc, PHP_URL_QUERY), $back);
  assert_eq('xyz', $back['state'] ?? null, 'state passed through');
  assert_true(Tokens::looks((string) ($back['code'] ?? ''), 'code'), 'code issued');
  act_as(null);
  return [$c['client_id'], $redirect, $v, $back['code']]; }

return [
  'migration: tables, module on; every role may connect, until it loses the permission' => function () {
    foreach (['mcp_clients', 'mcp_grants', 'mcp_tokens'] as $t) { assert_true((bool) DB::first("SHOW TABLES LIKE '$t'"), $t); }
    assert_true(Core\Modules::enabled('mcp'), 'module enabled');
    $f = mcp_fx();
    assert_true(Modules\Mcp\Services\Mcp::allowed(Tokens::account($f['adm'])), 'super admin allowed');
    foreach ([$f['mgr'], $f['emp']] as $uid) {
      $ping = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']); $role = (int) DB::value('SELECT role_id FROM users WHERE id=?', [$uid]);
      [$plain] = Tokens::createPat($uid, 'x', 30);
      assert_eq(200, mcp_http($plain, $ping)->status(), 'own token works');
      act_as($uid); assert_eq(200, http('GET', '/account/ai-apps')->status(), 'own token page'); assert_eq(403, http('GET', '/admin/ai-apps')->status(), 'not everyone\'s tokens'); act_as(null);
      DB::delete('role_permissions', "role_id=? AND permission='mcp.use'", [$role]); Core\Gate::flush();
      try { assert_eq(403, mcp_http($plain, $ping)->status(), 'role lost the permission: token refused at once'); act_as($uid); assert_eq(403, http('GET', '/account/ai-apps')->status(), 'page closed'); act_as(null); }
      finally { DB::insert('role_permissions', ['role_id' => $role, 'permission' => 'mcp.use']); Core\Gate::flush(); } } },

  'initialize: version negotiation, server info, tools capability' => function () {
    [, $u] = mcp_as(mcp_fx()['emp']);
    $r = mcp_rpc($u, 'initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']])['result'];
    assert_eq('2025-03-26', $r['protocolVersion']); assert_eq('Niyanta', $r['serverInfo']['name']); assert_true(isset($r['capabilities']['tools']), 'tools capability');
    assert_eq('2025-06-18', mcp_rpc($u, 'initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion'], 'unknown version: newest offered');
    assert_eq([202, null], Server::handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $u), 'notification accepted');
    assert_eq(-32601, mcp_rpc($u, 'resources/list')['error']['code'], 'unknown method');
    [, $batch] = Server::handle([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']], $u);
    assert_eq(1, count($batch), 'batch answers requests only'); },

  'HTTP: 401 with WWW-Authenticate, token auth, parse error, GET 405, foreign Origin refused' => function () {
    $r = mcp_http(null, '{}');
    assert_eq(401, $r->status());
    assert_true(str_contains($r->headers()['WWW-Authenticate'] ?? '', 'resource_metadata="'.absolute_url('/.well-known/oauth-protected-resource').'"'), 'resource metadata pointer');
    $bad = mcp_http('nym_'.str_repeat('0', 48), '{}');
    assert_eq(401, $bad->status()); assert_true(str_contains($bad->headers()['WWW-Authenticate'], 'invalid_token'), 'invalid_token');
    [$tok] = mcp_as(mcp_fx()['adm']); act_as(null);
    $ok = mcp_http($tok, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping']));
    assert_eq(200, $ok->status()); assert_eq(['jsonrpc' => '2.0', 'id' => 7, 'result' => []], json_decode($ok->body(), true));
    assert_eq(202, mcp_http($tok, json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))->status(), '202 for notifications');
    assert_eq(-32700, json_decode(mcp_http($tok, '{oops')->body(), true)['error']['code'], 'parse error');
    assert_eq(403, mcp_http($tok, '{}', ['Origin' => 'https://evil.example'])->status(), 'origin');
    assert_eq(400, mcp_http($tok, '{}', ['MCP-Protocol-Version' => '1999-01-01'])->status(), 'protocol header');
    assert_eq(405, http('GET', '/mcp')->status());
    $meta = json_decode(http('GET', '/.well-known/oauth-protected-resource')->body(), true);
    assert_eq(absolute_url('/mcp'), $meta['resource']);
    $as = json_decode(http('GET', '/.well-known/oauth-authorization-server')->body(), true);
    assert_eq(['S256'], $as['code_challenge_methods_supported']); },

  'tokens: hashed, revoked and expired tokens stop working' => function () {
    $f = mcp_fx();
    $role = DB::value('SELECT role_id FROM users WHERE id=?', [$f['out']]); DB::query("UPDATE users SET role_id=(SELECT id FROM roles WHERE slug='super_admin') WHERE id=?", [$f['out']]);
    [$plain, $id] = Tokens::createPat($f['out'], 'Laptop', 30);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM mcp_tokens WHERE token_hash=? OR name=?', [$plain, $plain]), 'plain value never stored');
    assert_true(Tokens::user($plain, '1.2.3.4') !== null, 'works');
    DB::update('mcp_tokens', ['expires_at' => date('Y-m-d H:i:s', time() - 5)], 'id=?', [$id]);
    assert_eq(null, Tokens::user($plain, '1.2.3.4'), 'expired');
    [$p2, $id2] = Tokens::createPat($f['out'], 'Desk', 0);
    assert_true(Tokens::revokePat($id2, $f['out']), 'revoked');
    assert_eq(null, Tokens::user($p2, '1.2.3.4'), 'revoked token refused');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$f['out']]);
    [$p3] = Tokens::createPat($f['out'], 'Again', 30);
    assert_eq(null, Tokens::user($p3, '1.2.3.4'), 'inactive user');
    DB::update('users', ['status' => 'active', 'role_id' => $role], 'id=?', [$f['out']]); },

  'tools/list follows permissions; read tool works' => function () {
    $f = mcp_fx();
    [, $emp] = mcp_as($f['emp']); $e = mcp_names($emp);
    assert_true(in_array('my_tasks', $e, true) && in_array('update_task', $e, true) && in_array('log_time', $e, true), 'employee: own work');
    assert_true(!in_array('create_task', $e, true) && !in_array('add_client_note', $e, true) && !in_array('invoices', $e, true), 'employee: no task management, CRM or finance');
    [, $mgr] = mcp_as($f['mgr']); $m = mcp_names($mgr);
    assert_true(in_array('create_task', $m, true) && in_array('add_client_note', $m, true) && in_array('create_project_from_service', $m, true), 'manager writes');
    $tool = array_values(array_filter(mcp_rpc($mgr, 'tools/list')['result']['tools'], static fn ($t) => $t['name'] === 'my_tasks'))[0];
    assert_true($tool['annotations']['readOnlyHint'] && isset($tool['inputSchema']['type']), 'read annotations and schema');
    Auth::actAs($emp);
    [$r, $err] = mcp_call($emp, 'my_tasks', ['range' => 'all']);
    assert_true(!$err && str_contains(json_encode($r), 'Mcp homepage'), 'own task listed');
    assert_eq(-32602, mcp_rpc($emp, 'tools/call', ['name' => 'no_such_tool'])['error']['code'], 'unknown tool'); },

  'write tools: create, update, comment, client note, project from service, time; audited with source mcp' => function () {
    $f = mcp_fx();
    [, $mgr] = mcp_as($f['mgr']);
    [$r, $err] = mcp_call($mgr, 'create_task', ['project' => 'Mcp Website', 'title' => 'Mcp write test', 'assignee' => 'Mcp Member', 'due_date' => date('Y-m-d', strtotime('+3 days')), 'priority' => 'high']);
    assert_true(!$err, 'created: '.json_encode($r));
    $tid = (int) $r['task']['id'];
    assert_eq($f['emp'], (int) DB::value('SELECT assignee_id FROM tasks WHERE id=?', [$tid]), 'assignee');
    assert_true(str_starts_with($r['task']['url'], 'http'), 'absolute link');
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND url=?", [$f['emp'], '/tasks/'.$tid]), 'assignee notified');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='mcp.write' AND entity_id=? AND meta LIKE '%\"source\":\"mcp\"%'", [$tid]), 'audited');
    [$r, $err] = mcp_call($mgr, 'create_task', ['project' => 'Mcp Website', 'title' => 'Bad', 'due_date' => '31-12-2026']);
    assert_true($err && str_contains($r['error'], 'Due date'), 'validation message: '.json_encode($r));
    [$r, $err] = mcp_call($mgr, 'update_task', ['task' => $tid, 'due_date' => '', 'title' => 'Mcp write test (renamed)']);
    assert_true(!$err && DB::value('SELECT due_date FROM tasks WHERE id=?', [$tid]) === null, 'due date cleared: '.json_encode($r));
    [$r, $err] = mcp_call($mgr, 'add_client_note', ['client' => 'Mcp Acme', 'title' => 'Called about launch', 'body' => 'Launch moved.', 'type' => 'call']);
    assert_true(!$err && (int) DB::value("SELECT COUNT(*) FROM client_activities WHERE client_id=? AND title='Called about launch'", [$f['client']]) === 1, 'client note: '.json_encode($r));
    [$r, $err] = mcp_call($mgr, 'create_project_from_service', ['service' => 'Mcp SEO', 'client' => 'Mcp Acme']);
    assert_true(!$err && str_contains($r['project']['name'], 'Mcp Acme'), 'project from service: '.json_encode($r));
    [$r, $err] = mcp_call($mgr, 'create_project_from_service', ['service' => 'Mcp SEO', 'client' => 'Mcp Acme']);
    assert_true($err, 'second open project refused');
    [, $emp] = mcp_as($f['emp']);
    [$r, $err] = mcp_call($emp, 'update_task', ['task' => $f['task'], 'status' => 'in_progress']);
    assert_true(!$err && DB::value('SELECT status FROM tasks WHERE id=?', [$f['task']]) === 'in_progress', 'assignee changes status');
    [$r, $err] = mcp_call($emp, 'update_task', ['task' => $f['task'], 'title' => 'Hijack']);
    assert_true($err, 'employee cannot edit other fields');
    [$r, $err] = mcp_call($emp, 'add_task_comment', ['task' => 'Mcp homepage', 'body' => 'Started.']);
    assert_true(!$err && (bool) DB::value('SELECT 1 FROM task_comments WHERE task_id=? AND user_id=?', [$f['task'], $f['emp']]), 'comment');
    [$r, $err] = mcp_call($emp, 'create_task', ['project' => 'Mcp Website', 'title' => 'Nope']);
    assert_true($err && str_contains($r['error'], 'Not permitted'), 'create_task refused for employee');
    [$r, $err] = mcp_call($emp, 'log_time', ['date' => date('Y-m-d'), 'start_time' => '00:01', 'duration' => '0:30', 'project' => (string) $f['project'], 'description' => 'via MCP']);
    assert_true(!$err && (bool) DB::value("SELECT 1 FROM time_entries WHERE user_id=? AND source='manual' AND description='via MCP'", [$f['emp']]), 'time logged: '.json_encode($r));
    Settings::set('attendance.manual_limit_hours', '0.5');
    [$r, $err] = mcp_call($emp, 'log_time', ['date' => date('Y-m-d'), 'start_time' => '00:40', 'duration' => '0:15', 'description' => 'over limit']);
    assert_true(!$err && DB::value("SELECT status FROM time_entries WHERE user_id=? AND description='over limit'", [$f['emp']]) === 'pending', 'manual limit: pending approval');
    Settings::set('attendance.manual_limit_hours', '0'); },

  'read-only mode hides and refuses write tools; write limit per hour' => function () {
    $f = mcp_fx();
    [, $mgr] = mcp_as($f['mgr']);
    Settings::set('mcp.mode', 'read');
    try {
      assert_true(!in_array('create_task', mcp_names($mgr), true), 'hidden');
      [$r, $err] = mcp_call($mgr, 'create_task', ['project' => 'Mcp Website', 'title' => 'Blocked']);
      assert_true($err && str_contains($r['error'], 'read'), 'refused');
      assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE title='Blocked'"), 'nothing written'); }
    finally { Settings::set('mcp.mode', 'write'); }
    Core\RateLimiter::clear('mcp-write:'.$f['mgr']);
    for ($i = 0; $i < Modules\Mcp\Services\Mcp::perHour(); $i++) { Core\RateLimiter::hit('mcp-write:'.$f['mgr'], 1000, 3600); }
    [$r, $err] = mcp_call($mgr, 'add_task_comment', ['task' => $f['task'], 'body' => 'x']);
    assert_true($err && str_contains($r['error'], 'Limit'), 'rate limited');
    Core\RateLimiter::clear('mcp-write:'.$f['mgr']); },

  'OAuth: registration rules, code + PKCE, single use, access token on /mcp' => function () {
    assert_eq(400, OAuth::register(['redirect_uris' => ['http://evil.example/cb']], '127.0.0.1')[0], 'http only on localhost');
    assert_eq(201, OAuth::register(['redirect_uris' => ['http://127.0.0.1:33418/callback']], '127.0.0.1')[0], 'loopback allowed');
    $f = mcp_fx();
    [$cid, $uri, $v, $code] = mcp_code($f['adm']);
    assert_eq('invalid_grant', OAuth::token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $cid, 'redirect_uri' => $uri, 'code_verifier' => str_repeat('a', 43)])[1]['error'], 'wrong verifier');
    [$st, $tok] = OAuth::token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $cid, 'redirect_uri' => $uri, 'code_verifier' => $v]);
    assert_eq(200, $st, json_encode($tok)); assert_eq('Bearer', $tok['token_type']); assert_eq(Tokens::ACCESS_TTL, $tok['expires_in']);
    $u = Tokens::user($tok['access_token'], '127.0.0.1');
    assert_eq($f['adm'], (int) $u['id'], 'access token acts as the person'); assert_eq('Claude', $u['mcp_client']);
    assert_eq(200, mcp_http($tok['access_token'], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))->status(), 'access token on /mcp');
    assert_eq('invalid_grant', OAuth::token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $cid, 'redirect_uri' => $uri, 'code_verifier' => $v])[1]['error'], 'code reuse refused');
    assert_eq(null, Tokens::user($tok['access_token'], '127.0.0.1'), 'code replay revokes the grant');
    [$cid2, , , ] = mcp_code($f['adm']);
    act_as($f['adm']);
    $deny = http('POST', '/oauth/authorize', ['response_type' => 'code', 'client_id' => $cid2, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_challenge' => OAuth::challenge(str_repeat('b', 43)), 'code_challenge_method' => 'S256', 'state' => 's', 'decision' => 'deny']);
    assert_true(str_contains((string) $deny->headers()['Location'], 'error=access_denied'), 'deny');
    $nopkce = http('GET', '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $cid2, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'state' => 's']));
    assert_true(str_contains((string) ($nopkce->headers()['Location'] ?? ''), 'error=invalid_request'), 'PKCE mandatory');
    $badUri = http('GET', '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $cid2, 'redirect_uri' => 'https://evil.example/cb', 'code_challenge' => OAuth::challenge(str_repeat('b', 43)), 'code_challenge_method' => 'S256']));
    assert_eq(400, $badUri->status(), 'unregistered redirect_uri: error page, no redirect'); },

  'OAuth: refresh rotation, replay detection, revoke app' => function () {
    $f = mcp_fx();
    [$cid, $uri, $v, $code] = mcp_code($f['adm'], 'http://localhost:4567/callback');
    [, $t1] = OAuth::token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $cid, 'redirect_uri' => $uri, 'code_verifier' => $v]);
    [$st, $t2] = OAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => $t1['refresh_token'], 'client_id' => $cid]);
    assert_eq(200, $st, json_encode($t2));
    assert_true($t2['refresh_token'] !== $t1['refresh_token'] && $t2['access_token'] !== $t1['access_token'], 'rotated');
    assert_true(Tokens::user($t2['access_token'], '127.0.0.1') !== null, 'new access token works');
    assert_eq('invalid_grant', OAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'], 'client_id' => 'nymcl_'.str_repeat('0', 32)])[1]['error'], 'other client');
    assert_eq('invalid_grant', OAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => $t1['refresh_token'], 'client_id' => $cid])[1]['error'], 'old refresh token refused');
    assert_eq(null, Tokens::user($t2['access_token'], '127.0.0.1'), 'replay revoked the whole grant');
    [$cid3, $uri3, $v3, $code3] = mcp_code($f['adm']);
    [, $t3] = OAuth::token(['grant_type' => 'authorization_code', 'code' => $code3, 'client_id' => $cid3, 'redirect_uri' => $uri3, 'code_verifier' => $v3]);
    $gid = (int) DB::value("SELECT grant_id FROM mcp_tokens WHERE token_hash=?", [Tokens::hash($t3['access_token'])]);
    act_as($f['adm']);
    assert_eq(302, http('POST', '/account/ai-apps/apps/'.$gid.'/revoke')->status(), 'disconnect from the page');
    assert_eq(null, Tokens::user($t3['access_token'], '127.0.0.1'), 'disconnected app refused');
    assert_eq('invalid_grant', OAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => $t3['refresh_token'], 'client_id' => $cid3])[1]['error'], 'refresh after disconnect'); },

  'pages: token page creates a token shown once; admin sees and revokes everyone\'s; server switch' => function () {
    $f = mcp_fx();
    act_as($f['adm']);
    assert_eq(200, http('GET', '/account/ai-apps')->status());
    $n = (int) DB::value("SELECT COUNT(*) FROM mcp_tokens WHERE user_id=? AND kind='pat'", [$f['adm']]);
    http('POST', '/account/ai-apps/tokens', ['name' => 'Claude Code', 'days' => '90']);
    assert_eq($n + 1, (int) DB::value("SELECT COUNT(*) FROM mcp_tokens WHERE user_id=? AND kind='pat'", [$f['adm']]), 'created');
    $id = (int) DB::value("SELECT id FROM mcp_tokens WHERE user_id=? AND name='Claude Code'", [$f['adm']]);
    act_as($f['emp']); assert_eq(403, http('GET', '/admin/ai-apps')->status(), 'admin page for super admins only');
    act_as($f['adm']);
    assert_true(str_contains(http('GET', '/admin/ai-apps')->body(), 'Claude Code'), 'admin list');
    http('POST', '/admin/ai-apps/tokens/'.$id.'/revoke');
    assert_true((bool) DB::value('SELECT revoked_at FROM mcp_tokens WHERE id=?', [$id]), 'admin revoked');
    [$tok] = mcp_as($f['adm']); act_as(null);
    Settings::set('mcp.enabled', '0');
    try { assert_eq(403, mcp_http($tok, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']))->status(), 'server switched off'); assert_eq(404, http('GET', '/.well-known/oauth-authorization-server')->status()); }
    finally { Settings::set('mcp.enabled', '1'); } },
  'a new password, sign out everywhere and switching the account off disconnect the AI apps' => function () {
    $u = make_user('employee', 'gone@mcp.test'); $adm = (int) $GLOBALS['ADMIN_ID'];
    $new = static function () use ($u): string { DB::update('users', ['status' => 'active'], 'id=?', [$u]); [$t] = Tokens::createPat($u, 'Ac', 0); assert_true((bool) Tokens::user($t, '127.0.0.1')); return $t; };
    $t = $new(); act_as($adm); http('POST', "/admin/users/$u/sessions"); assert_eq(null, Tokens::user($t, '127.0.0.1'), 'sessions ended');
    $t = $new(); http('POST', "/admin/users/$u/status"); DB::update('users', ['status' => 'active'], 'id=?', [$u]); assert_eq(null, Tokens::user($t, '127.0.0.1'), 'also after it is switched on again');
    $t = $new(); act_as($adm); http('POST', '/admin/settings/security/logout-all'); assert_eq(null, Tokens::user($t, '127.0.0.1'), 'everyone signed out'); },
];
