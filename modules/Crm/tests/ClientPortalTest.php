<?php
use Core\{DB, ErrorLog, Features, RateLimiter, Settings, Storage};
use Modules\Crm\Services\{ClientLink, ClientRequests, Portal};
use Modules\Projects\Services\{Folders, Morning, ProjectAccess, ProjectWrite, TaskWrite};
use Modules\Crm\Services\ClientAccess;

/** The client's private page without a login (what an outsider can and cannot do) and the requests it brings to the team. */
function cpo_client(string $name, string $status = 'active'): int { $n = date('Y-m-d H:i:s'); return DB::insert('clients', ['name' => $name, 'company' => $name.' Ltd', 'status' => $status, 'email' => 'contact@portal.test', 'created_at' => $n, 'updated_at' => $n]); }
function cpo_project(string $name, ?int $client, ?int $manager, string $status = 'active'): int { $n = date('Y-m-d H:i:s'); return DB::insert('projects', ['name' => $name, 'client_id' => $client, 'manager_id' => $manager, 'status' => $status, 'billing_type' => 'fixed', 'created_by' => $GLOBALS['ADMIN_ID'], 'color' => 'lav', 'created_at' => $n, 'updated_at' => $n]); }
/** An upload as PHP hands it over. */
function cpo_up(string $name, string $bytes): array { $f = tempnam(sys_get_temp_dir(), 'cp'); file_put_contents($f, $bytes); return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $f, 'error' => 0, 'size' => strlen($bytes)]; }
function cpo_png(): string { return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='); }
/** A request from outside: no session, no csrf token. $files: one upload or a list for files[]. */
function cpo_out(string $method, string $path, array $post = [], array $files = [], bool $json = false, array $head = []): Core\Response {
  act_as(null);
  $_FILES = !$files ? [] : (isset($files['name']) ? ['file' => $files] : ['files' => array_map(static fn ($k) => array_column($files, $k), array_combine($k = ['name', 'type', 'tmp_name', 'error', 'size'], $k))]);
  $h = $head + ($json ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []); $was = $_SERVER; $_SERVER = $h + $_SERVER;
  $r = http($method, $path, $post, false);
  $_SERVER = $was; $_FILES = [];
  return $r; }
function cpo_json(Core\Response $r): array { return json_decode($r->body(), true) ?? []; }
function cpo_url(int $client): string { return (string) parse_url(ClientLink::get($client, null)['url'], PHP_URL_PATH); }
/** Neutral page: same answer for everything that is not allowed. */
function cpo_closed(Core\Response $r, string $m): void { static $first = null; $b = preg_replace('/nonce="[^"]*"/', '', $r->body()); $first ??= $b; assert_eq(404, $r->status(), $m); assert_true($b === $first && str_contains($b, 'This page is not available'), $m.': the same page'); }
function cpo_fx(): array {
  static $f = null;
  if ($f) { DB::query('DELETE FROM rate_limits'); return $f; }
  $lead = make_user('manager', 'lead@portal.test', ['name' => 'Lia Lead']); $cm = make_user('manager', 'cm@portal.test', ['name' => 'Cem Manager']); $out = make_user('manager', 'out@portal.test'); $emp = make_user('employee', 'emp@portal.test', ['name' => 'Emma Worker']);
  $a = cpo_client('Alma'); $b = cpo_client('Bruno');
  $p = cpo_project('Alma website', $a, $lead); $q = cpo_project('Bruno shop', $b, $out); $old = cpo_project('Alma archive', $a, $lead, 'completed');
  DB::insert('client_managers', ['client_id' => $a, 'user_id' => $cm]);
  DB::insert('project_members', ['project_id' => $p, 'user_id' => $emp]);
  ProjectAccess::flush(); ClientAccess::flush();
  $open = Folders::create($p, 'Designs', true, $lead); $secret = Folders::create($p, 'Internal', false, $lead); $theirs = Folders::create($q, 'Bruno pictures', true, $out);
  $file = static fn (int $pid, ?int $folder, string $n, string $bytes = '') => Storage::attach(cpo_up($n, $bytes ?: cpo_png()), 'projects', 'project', $pid, 'general', Storage::PROJECT, null, ['folder_id' => $folder]);
  $f = compact('lead', 'cm', 'out', 'emp', 'a', 'b', 'p', 'q', 'old', 'open', 'secret', 'theirs') + ['fOpen' => $file($p, $open, 'design.png'), 'fSecret' => $file($p, $secret, 'offer.png'), 'fLoose' => $file($p, null, 'loose.png'), 'fTheirs' => $file($q, $theirs, 'bruno.png'), 'fText' => $file($p, $open, 'notes.txt', 'Just words')];
  return cpo_fx(); }
/** Send one request through the page and return its id. */
function cpo_send(int $client, array $post, array $files = []): int {
  $r = cpo_out('POST', cpo_url($client), $post, $files); assert_eq(303, $r->status(), strip_tags($r->body()));
  return (int) DB::value('SELECT MAX(id) FROM client_requests WHERE client_id=?', [$client]); }

return [
  'link: 256 random bits, stored only encrypted and as a hash, never in the audit log; the secret is cut out of error logs' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $s = substr($u, 3);
    assert_eq(43, strlen($s)); assert_eq($u, cpo_url($f['a']), 'the same link again'); assert_true($u !== cpo_url($f['b']));
    $row = DB::first('SELECT * FROM client_links WHERE client_id=?', [$f['a']]); assert_eq(hash('sha256', $s), $row['token_hash']); assert_true(!str_contains(json_encode($row), $s));
    cpo_out('GET', $u); cpo_send($f['a'], ['text' => 'Audit me', 'project_id' => $f['p']]);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM audit_logs a WHERE CONCAT_WS(" ", a.action, a.meta) LIKE ?', ['%'.$s.'%']));
    assert_true(!str_contains(ErrorLog::redact('GET '.$u.'/files/3 failed at https://x.test'.$u), $s)); },

  'page: greets the client, opens without a login, is not stored, indexed or passed on' => function () {
    $f = cpo_fx(); $r = cpo_out('GET', cpo_url($f['a'])); $b = $r->body(); $h = $r->headers();
    assert_eq(200, $r->status()); assert_true(str_contains($b, 'Hello, Alma') && str_contains($b, 'Alma website') && str_contains($b, 'Designs') && str_contains($b, 'Something new'));
    assert_true(str_contains($h['X-Robots-Tag'], 'noindex') && $h['Referrer-Policy'] === 'no-referrer' && str_contains($h['Cache-Control'], 'no-store'));
    assert_true(!str_contains($b, '_token') && !str_contains($b, 'app.js') && !str_contains($b, 'sidebar'), 'no session token and no app menu'); },

  'page: never shows tasks, people, money, hidden folders, closed projects or other clients' => function () {
    $f = cpo_fx();
    $t = TaskWrite::create($f['p'], ['title' => 'Secret task title', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => (string) $f['emp'], 'billable' => '1'], $f['lead']);
    DB::insert('task_comments', ['task_id' => $t, 'user_id' => $f['lead'], 'body' => 'Secret comment', 'created_at' => date('Y-m-d H:i:s')]); DB::update('projects', ['budget' => 98765, 'description' => 'Secret plan'], 'id=?', [$f['p']]);
    $b = cpo_out('GET', cpo_url($f['a']).'?all=1')->body().cpo_out('GET', cpo_url($f['a']).'/folders/'.$f['open'])->body();
    foreach (['Secret', '98765', '98,765', 'Emma', 'Lia Lead', 'Cem', '@portal.test', 'Internal', 'offer.png', 'loose.png', 'Bruno', 'Alma archive'] as $x) { assert_true(!str_contains($b, $x), "shows $x"); }
    assert_true(str_contains($b, 'design.png')); },

  'guessing: wrong, cut, long and odd secrets, foreign and hidden folders and files all end on one neutral page' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']);
    foreach (['/c/x', '/c/'.str_repeat('A', 43), substr($u, 0, -1), $u.'A', '/c/'.str_repeat('a', 4000), '/c/%27%20OR%201=1', strtoupper($u) === $u ? '/c/y' : '/c/'.strtoupper(substr($u, 3))] as $x) { cpo_closed(cpo_out('GET', $x), $x); }
    foreach (['/folders/'.$f['secret'], '/folders/'.$f['theirs'], '/folders/999999', '/folders/0', '/files/'.$f['fSecret'], '/files/'.$f['fLoose'], '/files/'.$f['fTheirs'], '/files/999999'] as $x) { cpo_closed(cpo_out('GET', $u.$x), $x); }
    foreach (['/c/x', $u] as $x) { assert_eq(404, cpo_out('GET', $x.'/files/99999999999999999999')->status(), 'a number too long for an id is no server error'); }
    assert_eq(404, cpo_out('POST', '/c/'.str_repeat('B', 43).'/requests', ['text' => 'x'], [], true)->status()); },

  'link off, client inactive, feature off, new link: closed at once, also for files and posts' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $n = (int) DB::value('SELECT COUNT(*) FROM client_requests');
    $all = static function (string $why) use ($u, $f) { foreach ([['GET', ''], ['GET', '/folders/'.$f['open']], ['GET', '/files/'.$f['fOpen']], ['POST', ''], ['POST', '/requests']] as [$m, $x]) { cpo_closed(cpo_out($m, $u.$x, $m === 'POST' ? ['text' => 'Late'] : []), "$why $m $x"); } };
    ClientLink::enable($f['a'], false); $all('off'); ClientLink::enable($f['a'], true); assert_eq(200, cpo_out('GET', $u)->status());
    DB::update('clients', ['status' => 'inactive'], 'id=?', [$f['a']]); $all('inactive'); DB::update('clients', ['status' => 'active'], 'id=?', [$f['a']]);
    Features::set('feature:client_links', false); try { $all('feature'); } finally { Features::set('feature:client_links', true); } assert_eq(200, cpo_out('GET', $u)->status());
    ClientLink::renew($f['a'], $f['lead']); $all('renewed'); $new = cpo_url($f['a']); assert_true($new !== $u); assert_eq(200, cpo_out('GET', $new)->status());
    assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM client_requests'), 'nothing was saved'); },

  'files: shown or downloaded from visible folders only, never run by the browser' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']);
    $r = cpo_out('GET', $u.'/files/'.$f['fOpen']); assert_eq(200, $r->status()); assert_true(str_starts_with($r->headers()['Content-Disposition'], 'inline') && $r->headers()['X-Content-Type-Options'] === 'nosniff');
    assert_true(str_starts_with(cpo_out('GET', $u.'/files/'.$f['fOpen'].'?dl=1')->headers()['Content-Disposition'], 'attachment'));
    assert_true(str_starts_with(cpo_out('GET', $u.'/files/'.$f['fText'])->headers()['Content-Disposition'], 'attachment'), 'text is a download');
    DB::update('files', ['mime' => 'text/html'], 'id=?', [$f['fText']]); assert_true(str_starts_with(cpo_out('GET', $u.'/files/'.$f['fText'])->headers()['Content-Disposition'], 'attachment'), 'an active type too');
    DB::update('project_folders', ['client_visible' => 0], 'id=?', [$f['open']]); cpo_closed(cpo_out('GET', $u.'/files/'.$f['fOpen']), 'folder hidden again'); DB::update('project_folders', ['client_visible' => 1], 'id=?', [$f['open']]);
    act_as(null); assert_eq(302, http('GET', '/files/'.$f['fOpen'])->status(), 'the normal file address still needs a login'); },

  'sending: text, files into the chosen folder or "From client", one notification to the project manager' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); DB::query("DELETE FROM notifications WHERE url LIKE '/client-requests%'");
    $id = cpo_send($f['a'], ['text' => "Please fix the logo\r\n<script>alert(1)</script>", 'project_id' => $f['p']], [cpo_up('one.png', cpo_png()), cpo_up('<b>two</b>.png', cpo_png())]);
    $r = DB::first('SELECT * FROM client_requests WHERE id=?', [$id]); assert_true($r['sent_at'] && $r['status'] === 'new'); assert_eq([$f['p'], $f['a']], [(int) $r['project_id'], (int) $r['client_id']]);
    $in = DB::first('SELECT * FROM project_folders WHERE project_id=? AND is_inbox=1', [$f['p']]); assert_true($in['name'] === 'From client' && $in['client_visible']);
    assert_eq(2, (int) DB::value("SELECT COUNT(*) FROM client_request_files x JOIN files f ON f.id=x.file_id WHERE x.request_id=? AND f.folder_id=? AND f.entity_id=? AND f.uploaded_by IS NULL", [$id, $in['id'], $f['p']]));
    $n = DB::all("SELECT * FROM notifications WHERE url LIKE '/client-requests%'"); assert_eq(1, count($n)); assert_eq($f['lead'], (int) $n[0]['user_id']); assert_true($n[0]['title'] === 'Alma sent a request' && str_contains($n[0]['body'], '2 files'));
    assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action='crm.client_request.send' AND user_id IS NULL AND entity_id=? AND meta LIKE '%client link%' AND meta LIKE ?", [$f['a'], '%"request_id":'.$id.'%']));
    $b = cpo_out('GET', $u)->body(); assert_true(str_contains($b, '&lt;script&gt;alert') && !str_contains($b, '<script>alert') && str_contains($b, 'Received') && str_contains($b, 'Sent by you'));
    $b = cpo_out('GET', $u.'/folders/'.$in['id'])->body(); assert_true(str_contains($b, 'one.png') && !str_contains($b, '<b>two') );
    $id = cpo_send($f['a'], ['folder_id' => $f['open'], 'project_id' => $f['p']], [cpo_up('three.png', cpo_png())]); assert_eq($f['open'], (int) DB::value('SELECT f.folder_id FROM client_request_files x JOIN files f ON f.id=x.file_id WHERE x.request_id=?', [$id]), 'files only, into a chosen folder'); },

  'sending: nothing to foreign, hidden or closed projects and folders; empty and too long texts are refused' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $n = (int) DB::value('SELECT COUNT(*) FROM client_requests');
    foreach ([['project_id' => $f['q'], 'text' => 'x'], ['project_id' => $f['old'], 'text' => 'x'], ['project_id' => 999999, 'text' => 'x'], ['folder_id' => $f['theirs'], 'text' => 'x'], ['folder_id' => $f['secret'], 'text' => 'x'], ['project_id' => $f['q'], 'folder_id' => $f['open'], 'text' => 'x'], ['project_id' => $f['p'], 'text' => " \n"], ['text' => str_repeat('a', 5001)], ['text' => ['x']]] as $i => $p) {
      assert_eq(422, cpo_out('POST', $u, $p)->status(), "form $i"); assert_eq(422, cpo_out('POST', $u.'/requests', $p, [], true)->status(), "script $i"); }
    assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM client_requests')); $r = cpo_out('POST', $u, ['project_id' => $f['q'], 'text' => 'Keep my words']); assert_true(str_contains($r->body(), 'Keep my words') && !str_contains($r->body(), 'Bruno'), 'the text stays in the form');
    cpo_closed(cpo_out('POST', $u, ['text' => 'x'], [], false, ['HTTP_SEC_FETCH_SITE' => 'cross-site']), 'a form on another site'); },

  'uploads: scripts, pages, drawings with code and renamed files never get in' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $id = cpo_json(cpo_out('POST', $u.'/requests', ['text' => '', 'project_id' => $f['p'], 'files' => 1], [], true))['id'];
    $n = (int) DB::value('SELECT COUNT(*) FROM files');
    foreach ([['shell.php', '<?php echo 1;'], ['shell.php.jpg', '<?php echo 1;'], ['page.html', '<html><script>x</script>'], ['draw.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"/>'], ['photo.png', '<svg onload="x()"/>'], ['notes.txt', '<html><script>alert(1)</script></html>'], ['movie.mp4', '<html><script>alert(1)</script></html>'], ['song.mp3', '<?php system($_GET[0]);'], ['clip.webm', 'MZ'.str_repeat("\0", 60)], ['run.exe', 'MZ'], ['.htaccess', 'AddType x'], ['noend', 'x'], ["evil.php\0.png", cpo_png().'<?php'], ['photo.heic', cpo_png()]] as [$name, $bytes]) {
      $r = cpo_out('POST', $u."/requests/$id/files", [], cpo_up($name, $bytes), true); if ($name === "evil.php\0.png") { continue; } assert_eq(422, $r->status(), $name); }
    foreach (DB::all('SELECT disk_path FROM files WHERE id>?', [(int) DB::value('SELECT MAX(id) FROM files') - 3]) as $x) { assert_true((bool) preg_match('#/[0-9a-f]{32}\.(png|jpg|txt|pdf)$#', $x['disk_path']), 'stored under a random name with a safe ending'); }
    assert_true((int) DB::value('SELECT COUNT(*) FROM files') <= $n + 1);
    assert_eq(422, cpo_out('POST', $u."/requests/$id/files", [], ['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'tmp_name' => ''] + cpo_up('big.mp4', 'x'), true)->status());
    $was = Settings::get('storage.max_media_mb'); $w2 = Settings::get('storage.max_upload_mb'); Settings::setMany(['storage.max_media_mb' => '1', 'storage.max_upload_mb' => '1']);
    assert_eq(422, cpo_out('POST', $u."/requests/$id/files", [], ['size' => 1048577] + cpo_up('big.png', cpo_png()), true)->status(), 'above the setting'); Settings::setMany(['storage.max_media_mb' => $was ?? '100', 'storage.max_upload_mb' => $w2 ?? '10']); },

  'with script: start, upload, hand over; one notification; nobody can add to a request of another client or an answered one' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $ub = cpo_url($f['b']); DB::query("DELETE FROM notifications WHERE url LIKE '/client-requests%'");
    $id = cpo_json(cpo_out('POST', $u.'/requests', ['text' => 'With files', 'project_id' => $f['p'], 'files' => 2], [], true))['id'];
    assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE url LIKE '/client-requests%'"), 'not before everything is there'); act_as($f['lead']); assert_true(ClientRequests::find(Core\Auth::user(), $id) === null);
    assert_eq(404, cpo_out('POST', $ub."/requests/$id/files", [], cpo_up('x.png', cpo_png()), true)->status()); assert_eq(404, cpo_out('POST', $ub."/requests/$id/send", [], [], true)->status());
    assert_eq(200, cpo_out('POST', $u."/requests/$id/files", [], cpo_up('a.png', cpo_png()), true)->status());
    foreach ([1, 2] as $x) { assert_eq(200, cpo_out('POST', $u."/requests/$id/send", ['text' => 'With one file'], [], true)->status()); }
    assert_eq('With one file', DB::value('SELECT body FROM client_requests WHERE id=?', [$id])); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE url LIKE '/client-requests%'"), 'pressed twice, told once');
    DB::update('client_requests', ['status' => 'declined'], 'id=?', [$id]); assert_eq(404, cpo_out('POST', $u."/requests/$id/files", [], cpo_up('b.png', cpo_png()), true)->status());
    $e = cpo_json(cpo_out('POST', $u.'/requests', ['text' => '', 'project_id' => $f['p'], 'files' => 1], [], true))['id']; assert_eq(422, cpo_out('POST', $u."/requests/$e/send", [], [], true)->status(), 'no file came'); },

  'cron: a page closed too early is delivered, an empty one removed, twice does nothing' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); DB::query('DELETE FROM client_requests WHERE sent_at IS NULL'); $mk = static fn (string $t) => (int) cpo_json(cpo_out('POST', $u.'/requests', ['text' => $t, 'project_id' => $f['p'], 'files' => 1], [], true))['id'];
    $a = $mk('Closed early'); $b = $mk(''); $c = $mk('Still sending'); DB::query('UPDATE client_requests SET updated_at=? WHERE id IN (?,?)', [date('Y-m-d H:i:s', time() - 4000), $a, $b]);
    assert_eq('delivered 1, removed 1', Portal::finishOpen()); assert_eq('delivered 0, removed 0', Portal::finishOpen());
    assert_true(DB::value('SELECT sent_at FROM client_requests WHERE id=?', [$a]) && !DB::value('SELECT 1 FROM client_requests WHERE id=?', [$b]) && DB::value('SELECT sent_at FROM client_requests WHERE id=?', [$c]) === null); DB::delete('client_requests', 'id=?', [$c]); },

  'limits: guessing, posting and the daily amount are stopped; the same form twice is one request' => function () {
    $f = cpo_fx(); $u = cpo_url($f['a']); $n = static fn () => (int) DB::value('SELECT COUNT(*) FROM client_requests');
    $x = $n(); foreach ([1, 2] as $i) { assert_eq(303, cpo_out('POST', $u, ['text' => 'Twice', 'project_id' => $f['p'], 'once' => 'abc123'])->status()); } assert_eq($x + 1, $n());
    assert_eq(422, cpo_out('POST', $u, ['text' => '', 'project_id' => $f['p'], 'once' => 'def456'])->status()); assert_eq(303, cpo_out('POST', $u, ['text' => 'Now with words', 'project_id' => $f['p'], 'once' => 'def456'])->status()); assert_eq($x + 2, $n(), 'a refused form can be sent again');
    for ($i = 0; $i < 60; $i++) { RateLimiter::hit('portal:send:'.$f['a'].':'.($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 60, 600); } assert_eq(429, cpo_out('POST', $u, ['text' => 'Too fast'])->status());
    cpo_fx(); RateLimiter::hit('portal-day:requests:'.$f['a'], 50, 86400, 50); assert_eq(422, cpo_out('POST', $u, ['text' => 'Number 51'])->status());
    cpo_fx(); $id = cpo_json(cpo_out('POST', $u.'/requests', ['text' => 'x', 'files' => 1], [], true))['id']; RateLimiter::hit('portal-day:mb:'.$f['a'], 3072, 86400, 3072); assert_eq(422, cpo_out('POST', $u."/requests/$id/files", [], cpo_up('x.png', cpo_png()), true)->status());
    /* everything together: a big old file of the client leaves no room, deleting it makes room again */
    cpo_fx(); $id = cpo_json(cpo_out('POST', $u.'/requests', ['text' => 'x', 'files' => 1], [], true))['id']; $big = DB::insert('files', ['module' => 'crm', 'entity_type' => 'client_request', 'entity_id' => $id, 'category' => 'general', 'disk_path' => 'crm/none.png', 'original_name' => 'big.mov', 'mime' => 'video/quicktime', 'size' => 2000000000, 'created_at' => date('Y-m-d H:i:s')]); DB::insert('client_request_files', ['request_id' => $id, 'file_id' => $big]);
    $try = static fn () => cpo_out('POST', $u."/requests/$id/files", [], cpo_up('x.png', cpo_png()), true)->status(); assert_eq(200, $try());
    for ($k = 0; $k < 10; $k++) { $x = DB::insert('files', ['module' => 'crm', 'entity_type' => 'client_request', 'entity_id' => $id, 'category' => 'general', 'disk_path' => "crm/none$k.png", 'original_name' => 'big.mov', 'mime' => 'video/quicktime', 'size' => 2100000000, 'created_at' => date('Y-m-d H:i:s')]); DB::insert('client_request_files', ['request_id' => $id, 'file_id' => $x]); }
    assert_eq(422, $try()); DB::delete('files', 'id=?', [$big]); DB::delete('files', 'id=?', [$x]); assert_eq(200, $try());
    cpo_fx(); for ($i = 0; $i < 300; $i++) { RateLimiter::hit('portal-bad:'.($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 300, 600); } assert_eq(429, cpo_out('GET', '/c/'.str_repeat('Z', 43))->status(), 'guessing stops'); assert_eq(200, cpo_out('GET', $u)->status(), 'a real link behind the same address still opens'); cpo_fx(); DB::query('DELETE FROM client_requests WHERE sent_at IS NULL'); },

  'too large body without script: a clear message, nothing saved' => function () {
    $f = cpo_fx(); $n = (int) DB::value('SELECT COUNT(*) FROM client_requests'); $r = cpo_out('POST', cpo_url($f['a']), [], [], false, ['CONTENT_LENGTH' => '999999999']);
    assert_eq(422, $r->status()); assert_true(str_contains($r->body(), 'too large to send at once')); assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM client_requests')); },

  'who is told: project manager, else client managers, else people who see all clients' => function () {
    $f = cpo_fx(); $to = static function (int $c, array $p): array { DB::query("DELETE FROM notifications WHERE url LIKE '/client-requests%'"); cpo_send($c, $p + ['text' => 'Who?']); return array_map('intval', DB::column("SELECT user_id FROM notifications WHERE url LIKE '/client-requests%' ORDER BY user_id")); };
    assert_eq([$f['lead']], $to($f['a'], ['project_id' => $f['p']])); assert_eq([$f['cm']], $to($f['a'], ['project_id' => 0]));
    $all = $to(cpo_client('Nobodys'), []); assert_true(in_array((int) $GLOBALS['ADMIN_ID'], $all, true) && !array_intersect($all, [$f['lead'], $f['cm'], $f['out'], $f['emp']]));
    DB::update('users', ['status' => 'inactive'], 'id=?', [$f['lead']]); assert_eq([$f['cm']], $to($f['a'], ['project_id' => $f['p']]), 'the manager left'); DB::update('users', ['status' => 'active'], 'id=?', [$f['lead']]); },

  'team: requests only for people of the client or project; answers and tasks checked on the server' => function () {
    $f = cpo_fx(); $id = cpo_send($f['a'], ['text' => 'Only for the right people', 'project_id' => $f['p']], [cpo_up('own.png', cpo_png())]); $free = cpo_send($f['a'], ['text' => 'A brochure please', 'project_id' => 0], [cpo_up('free.png', cpo_png())]);
    $file = (int) DB::value('SELECT file_id FROM client_request_files WHERE request_id=?', [$free]);
    $sees = static function (int $uid) use ($id, $free, $file): array { act_as($uid); $b = http('GET', '/client-requests'); return [$b->status(), str_contains($b->body(), 'Only for the right people'), str_contains($b->body(), 'A brochure please'), http('GET', "/files/$file")->status()]; };
    assert_eq([200, true, false, 403], $sees($f['lead'])); assert_eq([200, true, true, 200], $sees($f['cm'])); assert_eq([200, false, false, 403], $sees($f['out'])); assert_eq(403, $sees($f['emp'])[0]);
    foreach ([$f['out'] => 404, $f['emp'] => 403] as $uid => $s) { act_as($uid); foreach (['task', 'decline', 'done'] as $x) { assert_eq($s, http('POST', "/client-requests/$id/$x", ['title' => 'x', 'project_id' => $f['p']])->status(), $x); } }
    act_as($f['cm']); assert_eq(419, http('POST', "/client-requests/$id/decline", [], false)->status());
    act_as($f['emp']); assert_eq(403, http('POST', '/clients/'.$f['a'].'/link')->status()); act_as($f['out']); assert_eq(404, http('POST', '/clients/'.$f['a'].'/link')->status()); $u = cpo_url($f['a']); assert_eq(200, cpo_out('GET', $u)->status(), 'link unchanged');
    act_as($f['cm']); assert_true(str_contains(http('GET', '/clients/'.$f['a'])->body(), $u)); assert_eq(302, http('POST', '/clients/'.$f['a'].'/link/switch', ['on' => '0'])->status()); cpo_closed(cpo_out('GET', $u), 'switched off by the manager'); ClientLink::enable($f['a'], true); },

  'make task: text, files and state follow; a request without a project gets one of the same client; done, reopened, deleted' => function () {
    $f = cpo_fx(); $id = cpo_send($f['a'], ['text' => "Please make the banner larger. It is hard to read.\nThanks", 'project_id' => 0], [cpo_up('banner.png', cpo_png())]); $a = make_user('manager', 'both@portal.test'); DB::insert('client_managers', ['client_id' => $f['a'], 'user_id' => $a]); foreach ([$f['p'], $f['q']] as $p) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $a]); } ProjectAccess::flush(); ClientAccess::flush();
    act_as($a); $b = http('GET', '/client-requests?make='.$id)->body(); assert_true(str_contains($b, 'value="Please make the banner larger"') && str_contains($b, 'Alma website') && !str_contains($b, 'Bruno shop'));
    foreach (['not into a project of another client' => ['project_id' => $f['q']], 'only people of the project' => ['project_id' => $f['p'], 'assignee_id' => $f['out']]] as $why => $in) { http('POST', "/client-requests/$id/task", $in + ['title' => 'Wrong one']); assert_eq(null, DB::value('SELECT task_id FROM client_requests WHERE id=?', [$id]), $why); assert_true(!DB::value("SELECT 1 FROM tasks WHERE title='Wrong one'"), $why); }
    assert_eq(302, http('POST', "/client-requests/$id/task", ['title' => '', 'project_id' => $f['p'], 'assignee_id' => $f['emp'], 'due_date' => date('Y-m-d', time() + 86400)])->status());
    $r = DB::first('SELECT * FROM client_requests WHERE id=?', [$id]); $t = TaskWrite::find((int) $r['task_id']); assert_true($t['title'] === 'Please make the banner larger' && str_contains($t['description'], 'hard to read')); assert_eq($f['emp'], (int) $t['assignee_id']);
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND url=?", [$f['emp'], '/tasks/'.$t['id']]), 'the person is told'); $file = DB::first('SELECT f.* FROM client_request_files x JOIN files f ON f.id=x.file_id WHERE x.request_id=?', [$id]); assert_true($file['module'] === 'projects' && (int) $file['entity_id'] === $f['p'] && $file['folder_id']);
    act_as($f['emp']); assert_true(str_contains(http('GET', '/tasks/'.$t['id'])->body(), 'banner.png')); assert_eq(200, http('GET', '/files/'.$file['id'])->status());
    $state = static function () use ($f, $id): string { foreach (Portal::requests($f['a'], 300) as $x) { if ((int) $x['id'] === $id) { return $x['state']; } } return ''; };
    assert_eq('accepted', $state()); act_as($a); http('POST', "/client-requests/$id/task", ['title' => 'Again', 'project_id' => $f['p']]); assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE title='Again'"), 'one task per request');
    TaskWrite::status($t, 'done', $a); assert_eq('done', $state()); $t = TaskWrite::find((int) $t['id']); TaskWrite::update($t, ['status' => 'in_progress'] + TaskWrite::input($t), $a); assert_eq('accepted', $state());
    TaskWrite::status(TaskWrite::find((int) $t['id']), 'done', $a); act_as($f['emp']); http('POST', '/tasks/'.$t['id'].'/status', ['status' => 'todo']); assert_eq('accepted', $state()); DB::delete('tasks', 'id=?', [$t['id']]); assert_eq('new', $state(), 'a deleted task asks for an answer again'); },

  'decline and done: the client reads the answer, a second answer is refused' => function () {
    $f = cpo_fx(); $id = cpo_send($f['a'], ['text' => 'Free cake', 'project_id' => $f['p']]); act_as($f['lead']); http('POST', "/client-requests/$id/decline", ['note' => str_repeat('x', 501)]); assert_eq('new', DB::value('SELECT status FROM client_requests WHERE id=?', [$id]));
    http('POST', "/client-requests/$id/decline", ['note' => 'No <b>cake</b> today']); $b = cpo_out('GET', cpo_url($f['a']))->body(); assert_true(str_contains($b, 'No &lt;b&gt;cake') && str_contains($b, 'Declined') && !str_contains($b, 'Lia'));
    act_as($f['cm']); http('POST', "/client-requests/$id/done"); assert_eq('declined', DB::value('SELECT status FROM client_requests WHERE id=?', [$id])); },

  'project moved to another client: old folders close, old requests keep no name of it, running uploads do not land there' => function () {
    $f = cpo_fx(); $x = cpo_client('Xenia'); $y = cpo_client('Yara'); $p = cpo_project('Moving house', $x, $f['lead']); $d = Folders::create($p, 'Plans', true, $f['lead']); $u = cpo_url($x);
    cpo_send($x, ['text' => 'Before the move', 'project_id' => $p]); $id = cpo_json(cpo_out('POST', $u.'/requests', ['text' => 'Running', 'project_id' => $p, 'folder_id' => $d, 'files' => 1], [], true))['id'];
    act_as((int) $GLOBALS['ADMIN_ID']); $row = DB::first('SELECT * FROM projects WHERE id=?', [$p]); assert_eq(302, http('POST', "/projects/$p", ['client_id' => (string) $y] + array_map('strval', $row))->status());
    assert_eq($y, (int) DB::value('SELECT client_id FROM projects WHERE id=?', [$p])); assert_true(!str_contains(cpo_out('GET', cpo_url($y))->body(), 'Plans') && !str_contains(cpo_out('GET', $u)->body(), 'Moving house')); cpo_closed(cpo_out('GET', $u.'/folders/'.$d), 'old client');
    assert_eq(200, cpo_out('POST', $u."/requests/$id/files", [], cpo_up('late.png', cpo_png()), true)->status()); assert_eq('client_request', DB::value('SELECT f.entity_type FROM client_request_files x JOIN files f ON f.id=x.file_id WHERE x.request_id=?', [$id])); },

  'numbers: tabs, menu badge and morning summary agree with what each person sees' => function () {
    $f = cpo_fx();
    foreach ([$f['lead'], $f['cm'], $f['out'], (int) $GLOBALS['ADMIN_ID']] as $uid) {
      act_as($uid); $u = Core\Auth::user(); $n = ClientRequests::counts($u)['new']; assert_eq($n, ClientRequests::waiting($u)); assert_eq($n, ClientRequests::page($u, ['state' => 'new'])['total']);
      $see = ProjectAccess::visibleProjectIds($u); assert_eq($n, ClientRequests::openFor($u, ClientRequests::allOpen(), $see === null ? null : array_fill_keys($see, true)), "person $uid"); }
    act_as($f['lead']); $n = ClientRequests::waiting(Core\Auth::user()); assert_true($n > 0); assert_eq([['message', plural($n, 'new client request'), '/client-requests']], Morning::forUser(Core\Auth::user())['extra']); },

  'AI apps: client_requests lists only what the person may see' => function () {
    $f = cpo_fx(); $run = static function (int $uid): ?array { act_as($uid); $m = new ReflectionMethod(Modules\Ai\Services\Tools::class, 't_client_requests'); return $m->invoke(null, Core\Auth::user(), ['state' => 'all']); };
    assert_true($run($f['lead'])['total'] > 0 && !str_contains(json_encode($run($f['lead'])), '/c/')); assert_eq(0, $run($f['out'])['total']); $d = (new ReflectionMethod(Modules\Ai\Services\Tools::class, 'defs'))->invoke(null); act_as($f['emp']); assert_true(!$d['client_requests'][3](Core\Auth::user())); },

  'deleting a client removes the files of its requests; an inactive client keeps them' => function () {
    cpo_fx(); $c = cpo_client('Zoe'); cpo_send($c, ['text' => 'Bye'], [cpo_up('bye.png', cpo_png())]); $file = DB::first("SELECT * FROM files WHERE entity_type='client_request' ORDER BY id DESC LIMIT 1"); $path = Storage::path($file['disk_path']); assert_true(is_file($path));
    act_as((int) $GLOBALS['ADMIN_ID']); $r = http('POST', "/clients/$c/delete", ['confirm' => 'DELETE', 'confirm_name' => 'Zoe Ltd']); assert_eq(302, $r->status(), strip_tags($r->body())); assert_true(!DB::value('SELECT 1 FROM clients WHERE id=?', [$c]) && !is_file($path) && !DB::value('SELECT 1 FROM files WHERE id=?', [$file['id']])); },
];
