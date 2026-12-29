<?php
use Core\{DB, Features};
use Modules\Notes\Services\{Notes as N, NoteStore as S};

/** Fixture: three people who do not work together and nobody else involved. */
function pn_fx(): array {
  static $f = null;
  $_SERVER['HTTP_ACCEPT'] = 'application/json';
  return $f ??= ['a' => make_user('employee', 'a@notesunit.test'), 'b' => make_user('employee', 'b@notesunit.test'), 'c' => make_user('manager', 'c@notesunit.test')]; }

/** Send a request as a person; returns [status, data]. */
function pn_req(int $uid, string $method, string $path, array $post = []): array {
  $_SERVER['HTTP_ACCEPT'] = 'application/json'; act_as($uid);
  $r = http($method, $path, array_map('strval', $post)); /* a browser only sends text */
  return [$r->status(), (array) json_decode($r->body(), true), $r->body()]; }
function pn_ok(int $uid, string $method, string $path, array $post = []): array { [$s, $d, $b] = pn_req($uid, $method, $path, $post); assert_eq(200, $s, "$method $path ".substr($b, 0, 200)); return $d; }

/** A new note, made the way the page does it. */
function pn_new(int $uid, string $title, string $html = '<p>Text</p>', array $x = []): array { static $i = 0; return pn_ok($uid, 'POST', '/notes', $x + ['title' => $title, 'body' => $html, 'ckey' => 'testkey'.(++$i)])['note']; }
function pn_share(int $owner, int $note, array $to, int $edit = 0, string $msg = ''): array { return pn_ok($owner, 'POST', "/notes/$note/share", ['user_ids' => implode(',', $to), 'can_edit' => $edit, 'message' => $msg]); }
function pn_ids(int $uid, string $q = ''): array { preg_match_all('/data-nt-row="(\d+)"/', pn_ok($uid, 'GET', '/notes?'.$q)['html'], $m); return array_map('intval', $m[1]); }
function pn_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }

return [
  'the page renders for every role, with the list and with a note open' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Page check'); unset($_SERVER['HTTP_ACCEPT']);
    foreach ([$f['a'], $f['c'], $GLOBALS['ADMIN_ID'], make_user('hr', 'hr@notesunit.test')] as $u) { act_as($u); assert_eq(200, http('GET', '/notes')->status()); }
    act_as($f['a']); $h = http('GET', '/notes/'.$n['id']); assert_eq(200, $h->status()); assert_true(str_contains($h->body(), 'Page check') && str_contains($h->body(), 'data-rte-host')); },

  'a note belongs to its writer: everybody else gets 404 on every address, super admins too' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Secret plan', '<p>zebra crossing</p>'); $id = $n['id'];
    foreach ([$f['b'], $f['c'], $GLOBALS['ADMIN_ID']] as $u) {
      foreach (['', '/versions', '/versions/1'] as $p) { assert_eq(404, pn_req($u, 'GET', "/notes/$id$p")[0], "GET $p"); }
      foreach (['' => ['title' => 'x', 'body' => 'x', 'rev' => 1], '/meta' => ['field' => 'pin', 'value' => 1], '/state' => ['do' => 'trash'], '/duplicate' => [], '/share' => ['user_ids' => $u], '/share/'.$u => ['can_edit' => 1], '/leave' => [], '/files' => [], '/task' => ['title' => 'x'], '/versions/1/restore' => []] as $p => $b) { assert_eq(404, pn_req($u, 'POST', "/notes/$id$p", $b)[0], "POST $p"); }
      assert_true(!in_array($id, pn_ids($u), true) && !in_array($id, pn_ids($u, 'q=zebra'), true)); }
    assert_eq('Secret plan', DB::value('SELECT title FROM notes WHERE id=?', [$id])); assert_eq([$id], pn_ids($f['a'], 'q=zebra')); },

  'images in a note are for the people who can open it, not for super admins' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'With image'); $sa = pn_user($GLOBALS['ADMIN_ID']);
    assert_true(N::fileAccess(pn_user($f['a']), $n['id'], [])); assert_true(!N::fileAccess($sa, $n['id'], []) && !N::fileAccess(pn_user($f['b']), $n['id'], []));
    $file = DB::insert('files', ['module' => 'notes', 'entity_type' => 'note', 'entity_id' => $n['id'], 'disk_path' => 'notes/none.png', 'original_name' => 'note.png', 'mime' => 'image/png', 'size' => 10, 'uploaded_by' => $f['a'], 'created_at' => date('Y-m-d H:i:s')]);
    assert_true(in_array(pn_req($GLOBALS['ADMIN_ID'], 'GET', '/files/'.$file)[0], [403, 404], true)); },

  'autosave: revision, retry after a lost answer, and a conflict that never overwrites' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Draft'); $u = '/notes/'.$n['id'];
    $r = pn_ok($f['a'], 'POST', $u, ['title' => 'Draft', 'body' => '<p>two</p>', 'rev' => 1, 'tok' => 'tokent1']); assert_eq(2, $r['rev']);
    /* the answer got lost: the browser sends newer text, still on revision 1, and names the save it is not sure about */
    $r = pn_ok($f['a'], 'POST', $u, ['title' => 'Draft', 'body' => '<p>three</p>', 'rev' => 1, 'tok' => 'tokent2', 'prev' => 'tokent1']); assert_eq(3, $r['rev']);
    [$s, $d] = pn_req($f['a'], 'POST', $u, ['title' => 'Draft', 'body' => '<p>old tab</p>', 'rev' => 1, 'tok' => 'tokent9']);
    assert_eq(409, $s); assert_true($d['conflict'] && $d['theirs']['html'] === '<p>three</p>' && $d['theirs']['rev'] === 3); assert_eq('<p>three</p>', DB::value('SELECT body_html FROM notes WHERE id=?', [$n['id']]));
    /* "Keep both" stores the unsaved version as its own note */
    $c = pn_ok($f['a'], 'POST', $u.'/duplicate', ['mine' => 1, 'title' => 'Draft', 'body' => '<p>old tab</p>'])['note']; assert_eq('<p>old tab</p>', $c['html']); assert_true($c['id'] !== $n['id']); },

  'a new note sent twice is one note; the text is cleaned' => function () {
    $f = pn_fx(); $x = ['title' => 'Once', 'body' => '<p onclick="x()">Hi<script>alert(1)</script></p>', 'ckey' => 'samekey01'];
    $a = pn_ok($f['a'], 'POST', '/notes', $x); $b = pn_ok($f['a'], 'POST', '/notes', $x);
    assert_eq($a['note']['id'], $b['note']['id']); assert_true(!$a['existing'] && $b['existing']); assert_true(!preg_match('/script|onclick/', $a['note']['html']));
    assert_true(pn_ok($f['b'], 'POST', '/notes', $x)['note']['id'] !== $a['note']['id']); },

  'checklists are counted for the list' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], '', '<ul data-checklist="1"><li data-checked="true">One</li><li data-checked="false">Two</li></ul>');
    $r = DB::first('SELECT checks_total, checks_done, excerpt FROM notes WHERE id=?', [$n['id']]); assert_eq([2, 1], [(int) $r['checks_total'], (int) $r['checks_done']]); assert_true(str_contains($r['excerpt'], 'One')); },

  'sharing: the person is told, sees it as new, reads it, and cannot do more than allowed' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Launch list'); $id = $n['id']; $u = "/notes/$id"; $before = N::unread($f['b']);
    pn_share($f['a'], $id, [$f['b']], 0, 'Please read'); pn_share($f['a'], $id, [$f['b']], 0);
    assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND url LIKE ?', [$f['b'], "%/notes/$id"])); assert_eq($before + 1, N::unread($f['b']));
    act_as($f['b']); assert_true(str_contains(N::sharedWidget(pn_user($f['b'])), 'Launch list')); assert_true(in_array($id, pn_ids($f['b'], 'view=with_me'), true) && in_array($id, pn_ids($f['a'], 'view=by_me'), true));
    $p = pn_ok($f['b'], 'GET', $u)['note']; assert_true(!$p['mine'] && !$p['edit'] && $p['owner']['message'] === 'Please read' && $p['shares'] === []); assert_eq($before, N::unread($f['b']));
    assert_eq(403, pn_req($f['b'], 'POST', $u, ['title' => 'x', 'body' => 'x', 'rev' => 1])[0]);
    foreach (['/state' => ['do' => 'trash'], '/share' => ['user_ids' => $f['c']], '/meta' => ['field' => 'color', 'value' => 'mint']] as $q => $b) { assert_eq(403, pn_req($f['b'], 'POST', $u.$q, $b)[0], $q); }
    assert_eq(403, pn_req($f['b'], 'GET', $u.'/versions')[0]);
    /* an edit by the owner marks it as updated, and the owner sees who opened it */
    pn_ok($f['a'], 'POST', $u, ['title' => 'Launch list', 'body' => '<p>new</p>', 'rev' => 1]); assert_true(str_contains(pn_ok($f['b'], 'GET', '/notes?view=with_me')['html'], 'Updated')); assert_true(!str_contains(json_encode(N::shares($id)), 'Not opened'));
    pn_ok($f['a'], 'POST', $u.'/share/'.$f['b'], ['can_edit' => 1]); assert_eq(3, pn_ok($f['b'], 'POST', $u, ['title' => 'Launch list', 'body' => '<p>by b</p>', 'rev' => 2])['rev']);
    assert_eq('<p>by b</p>', pn_ok($f['a'], 'GET', $u.'?since=2')['note']['html']); assert_true(pn_ok($f['a'], 'GET', $u.'?since=3')['same']);
    pn_ok($f['a'], 'POST', $u.'/share/'.$f['b'], ['remove' => 1]); assert_eq(404, pn_req($f['b'], 'GET', $u)[0]); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND url LIKE ? AND read_at IS NULL', [$f['b'], "%/notes/$id"])); },

  'a receiver can take a note off the list; a note in the trash is hidden from receivers' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Leave me'); $id = $n['id']; pn_share($f['a'], $id, [$f['b'], $f['c']]);
    pn_ok($f['b'], 'POST', "/notes/$id/leave"); assert_eq(404, pn_req($f['b'], 'GET', "/notes/$id")[0]);
    pn_ok($f['a'], 'POST', "/notes/$id/state", ['do' => 'trash']); assert_eq(404, pn_req($f['c'], 'GET', "/notes/$id")[0]); assert_true(!in_array($id, pn_ids($f['c'], 'view=with_me'), true));
    pn_ok($f['a'], 'POST', "/notes/$id/state", ['do' => 'restore']); assert_eq(200, pn_req($f['c'], 'GET', "/notes/$id")[0]); },

  'notes can only be shared with active people who use Niyanta notes' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'To nobody'); $off = make_user('employee', 'off@notesunit.test', ['status' => 'inactive']);
    [$s] = pn_req($f['a'], 'POST', '/notes/'.$n['id'].'/share', ['user_ids' => $off.','.$f['a'].',999999']); assert_eq(422, $s); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM note_shares WHERE note_id=?', [$n['id']])); },

  'the right to use notes may come from an extra role' => function () {
    $f = pn_fx(); $r = DB::insert('roles', ['slug' => 'notes_guest', 'name' => 'Guest', 'created_at' => date('Y-m-d H:i:s')]); $x = make_user('employee', 'extra@notesunit.test'); DB::update('users', ['role_id' => $r], 'id=?', [$x]); $n = pn_new($f['a'], 'For the guest'); $ids = static fn () => array_map('intval', array_column(N::people($f['a']), 'id'));
    \Core\Gate::flush(); assert_true(!in_array($x, $ids(), true)); assert_eq(403, pn_req($x, 'GET', '/notes')[0]);
    \Core\Gate::setExtraRoles($x, $r, [(int) DB::value("SELECT id FROM roles WHERE slug='employee'"), (int) DB::value("SELECT id FROM roles WHERE slug='hr'")]); \Core\Gate::flush();
    assert_eq(1, count(array_keys($ids(), $x, true)), 'listed once'); pn_share($f['a'], $n['id'], [$x]); assert_eq(200, pn_req($x, 'GET', '/notes/'.$n['id'])[0]); },

  'views: pinned, archived and trash; pins and folders are personal' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Organise'); $id = $n['id']; pn_share($f['a'], $id, [$f['b']]);
    pn_ok($f['a'], 'POST', "/notes/$id/meta", ['field' => 'pin', 'value' => 1]); assert_true(in_array($id, pn_ids($f['a'], 'view=pinned'), true) && !in_array($id, pn_ids($f['b'], 'view=pinned'), true));
    $l = pn_ok($f['b'], 'POST', '/notes/folders', ['name' => 'Mine']); assert_eq($l['id'], pn_ok($f['b'], 'POST', '/notes/folders', ['name' => 'mine'])['id']);
    pn_ok($f['b'], 'POST', "/notes/$id/meta", ['field' => 'folder', 'value' => $l['id']]); assert_eq([$id], pn_ids($f['b'], 'folder='.$l['id'])); assert_eq([], pn_ok($f['a'], 'GET', "/notes/$id")['note']['folders']);
    assert_eq(422, pn_req($f['a'], 'POST', "/notes/$id/meta", ['field' => 'folder', 'value' => $l['id']])[0], 'folder of another person'); assert_eq([], pn_ids($f['a'], 'folder='.$l['id']));
    pn_ok($f['a'], 'POST', "/notes/$id/state", ['do' => 'archive']); assert_true(!in_array($id, pn_ids($f['a']), true) && in_array($id, pn_ids($f['a'], 'view=archived'), true) && in_array($id, pn_ids($f['a'], 'q=Organise'), true)); },

  'folders: a note is in one at a time, new notes start in the open one, many can be added at once and deleting a folder keeps them' => function () {
    $f = pn_fx(); $u = make_user('employee', 'fold@notesunit.test'); $cnt = static fn () => array_column(pn_ok($u, 'GET', '/notes/options?what=folders')['folders'], 'n', 'name');
    $x = pn_ok($u, 'POST', '/notes/folders', ['name' => 'Ideas', 'color' => 'mint'])['id']; $y = pn_ok($u, 'POST', '/notes/folders', ['name' => 'Calls', 'color' => 'nonsense'])['id']; assert_eq('mint', DB::value('SELECT color FROM note_labels WHERE id=?', [$x]));
    $a = pn_new($u, 'One', '<p>1</p>', ['folder' => $x]); $b = pn_new($u, 'Two'); $c = pn_new($u, 'Three'); assert_eq([$x], $a['folders']); assert_eq([$a['id']], pn_ids($u, "folder=$x"));
    assert_eq([], array_diff([$b['id'], $c['id']], pn_ids($u, 'folder=-1'))); assert_eq(2, pn_ok($u, 'GET', '/notes/options?what=folders')['loose']);
    pn_ok($u, 'POST', "/notes/{$a['id']}/meta", ['field' => 'folder', 'value' => $y]); assert_eq([], pn_ids($u, "folder=$x"), 'moved, not copied'); assert_eq(['Calls' => 1, 'Ideas' => 0], $cnt());
    assert_eq([], array_diff([$a['id'], $b['id'], $c['id']], array_column(pn_ok($u, 'GET', "/notes/options?what=fill&folder=$x")['notes'], 0)));
    $other = pn_new($f['a'], 'Not yours'); pn_ok($u, 'POST', "/notes/folders/$x/notes", ['note_ids' => implode(',', [$a['id'], $b['id'], $other['id']])]); assert_eq(['Calls' => 0, 'Ideas' => 2], $cnt()); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM note_label_map WHERE note_id=?', [$other['id']]));
    assert_eq(422, pn_req($u, 'POST', "/notes/folders/$x/notes", ['note_ids' => (string) $other['id']])[0]); assert_eq(422, pn_req($f['b'], 'POST', "/notes/folders/$x/notes", ['note_ids' => (string) $b['id']])[0], 'folder of somebody else');
    $copy = pn_ok($u, 'POST', "/notes/{$b['id']}/duplicate", ['x' => 1])['note']; assert_eq([$x], $copy['folders'], 'a copy stays in the folder'); pn_ok($u, 'POST', "/notes/{$copy['id']}/state", ['do' => 'trash']); assert_eq(2, $cnt()['Ideas'], 'the trash does not count');
    assert_eq(422, pn_req($u, 'POST', "/notes/folders/$y", ['name' => 'IDEAS'])[0]); pn_ok($u, 'POST', "/notes/folders/$y", ['name' => 'Phone calls', 'color' => 'sky']); pn_ok($f['b'], 'POST', "/notes/folders/$x/delete", ['x' => 1]); assert_eq(2, $cnt()['Ideas'], 'only the owner deletes');
    pn_ok($u, 'POST', "/notes/{$a['id']}/meta", ['field' => 'folder', 'value' => 0]); assert_eq(1, $cnt()['Ideas']); pn_ok($u, 'POST', "/notes/folders/$x/delete", ['x' => 1]); assert_eq(3, count(pn_ids($u))); assert_eq(['Phone calls' => 0], $cnt());
    unset($_SERVER['HTTP_ACCEPT']); act_as($u); $h = http('GET', "/notes?folder=$y")->body(); assert_true(str_contains($h, 'data-folder="'.$y.'"')); assert_true(str_contains(http('GET', '/notes?folder=999999')->body(), 'data-folder="0"'), 'a folder that is gone opens all notes'); },

  'versions: at most one per ten minutes, the last twenty, restore keeps the text from before' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'History', '<p>v1</p>'); $id = $n['id']; $rev = 1;
    foreach (['v2', 'v3'] as $t) { $rev = pn_ok($f['a'], 'POST', "/notes/$id", ['title' => 'History', 'body' => "<p>$t</p>", 'rev' => $rev])['rev']; }
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM note_versions WHERE note_id=?', [$id]));
    for ($i = 0; $i < 23; $i++) { DB::update('notes', ['versioned_at' => date('Y-m-d H:i:s', time() - 700)], 'id=?', [$id]); $rev = pn_ok($f['a'], 'POST', "/notes/$id", ['title' => 'History', 'body' => "<p>w$i</p>", 'rev' => $rev])['rev']; }
    $v = pn_ok($f['a'], 'GET', "/notes/$id/versions")['items']; assert_eq(S::KEEP, count($v)); $old = end($v);
    $html = pn_ok($f['a'], 'GET', "/notes/$id/versions/".$old['id'])['html']; assert_eq($html, pn_ok($f['a'], 'POST', "/notes/$id/versions/".$old['id'].'/restore')['note']['html']);
    assert_eq('<p>w22</p>', DB::value('SELECT body_html FROM note_versions WHERE note_id=? ORDER BY id DESC LIMIT 1', [$id])); },

  'trash: deleted after 30 days, not earlier; delete now needs the trash first' => function () {
    $f = pn_fx(); $a = pn_new($f['a'], 'Old'); $b = pn_new($f['a'], 'Newer'); assert_eq(422, pn_req($f['a'], 'POST', '/notes/'.$a['id'].'/state', ['do' => 'purge'])[0]);
    foreach ([$a, $b] as $n) { pn_ok($f['a'], 'POST', '/notes/'.$n['id'].'/state', ['do' => 'trash']); }
    DB::update('notes', ['trashed_at' => date('Y-m-d H:i:s', time() - 31 * 86400)], 'id=?', [$a['id']]); DB::update('notes', ['trashed_at' => date('Y-m-d H:i:s', time() - 29 * 86400)], 'id=?', [$b['id']]);
    S::cleanup(); assert_eq(null, DB::value('SELECT id FROM notes WHERE id=?', [$a['id']])); assert_true((bool) DB::value('SELECT id FROM notes WHERE id=?', [$b['id']]));
    pn_ok($f['a'], 'POST', '/notes/trash/empty'); assert_eq(null, DB::value('SELECT id FROM notes WHERE id=?', [$b['id']])); },

  'an emptied note is dropped, one with text is not' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Stay', '<p>Short</p>'); assert_true(!pn_ok($f['a'], 'POST', '/notes/'.$n['id'].'/state', ['do' => 'discard'])['gone']);
    pn_ok($f['a'], 'POST', '/notes/'.$n['id'], ['title' => '', 'body' => '<p><br></p>', 'rev' => 1]); assert_true(pn_ok($f['a'], 'POST', '/notes/'.$n['id'].'/state', ['do' => 'discard'])['gone']); },

  'emptying a note with real text keeps that text: history plus trash, never gone at once' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Trip', '<p>Everything I need to remember about the trip</p>'); $u = '/notes/'.$n['id'];
    pn_ok($f['a'], 'POST', $u, ['title' => '', 'body' => '<p><br></p>', 'rev' => 1]); assert_true(pn_ok($f['a'], 'POST', $u.'/state', ['do' => 'discard'])['gone']);
    assert_eq('trash', DB::value('SELECT state FROM notes WHERE id=?', [$n['id']])); assert_true(str_contains((string) DB::value('SELECT body_html FROM note_versions WHERE note_id=?', [$n['id']]), 'about the trip')); },

  'a save that lost its text on the way, or comes from a page of another account, changes nothing' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Whole'); $u = '/notes/'.$n['id']; $all = static fn () => (int) DB::value('SELECT COUNT(*) FROM notes');
    $c = $all(); assert_eq(422, pn_req($f['a'], 'POST', $u, ['rev' => 1])[0]); assert_eq(422, pn_req($f['a'], 'POST', '/notes')[0]); assert_eq(422, pn_req($f['a'], 'POST', $u.'/duplicate')[0]);
    assert_eq(401, pn_req($f['b'], 'POST', '/notes', ['uid' => $f['a'], 'title' => 'Not yours', 'body' => '<p>x</p>'])[0]); assert_eq(401, pn_req($f['a'], 'POST', $u, ['uid' => $f['b'], 'title' => 'x', 'body' => '<p>x</p>', 'rev' => 1])[0]);
    assert_eq($c, $all()); assert_eq('<p>Text</p>', DB::value('SELECT body_html FROM notes WHERE id=?', [$n['id']])); },

  'a save sent while the page closed is recognised later, also after more edits elsewhere' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Bye'); $u = '/notes/'.$n['id'];
    pn_ok($f['a'], 'POST', $u, ['title' => 'Bye', 'body' => '<p>last words</p>', 'rev' => 1, 'tok' => 'byetoken1', 'bye' => 1]); pn_ok($f['a'], 'POST', $u, ['title' => 'Bye', 'body' => '<p>from the phone</p>', 'rev' => 2, 'tok' => 'phone0001']);
    assert_eq(['byetoken1'], pn_ok($f['a'], 'GET', $u)['note']['toks']); assert_eq(3, pn_ok($f['a'], 'POST', $u, ['title' => 'Bye', 'body' => '<p>last words</p>', 'rev' => 1, 'last' => 'byetoken1'])['rev']);
    pn_ok($f['a'], 'POST', $u, ['title' => 'Bye', 'body' => '<p>from the phone</p>', 'rev' => 2, 'tok' => 'byetoken2', 'bye' => 1]); assert_eq(['byetoken1', 'byetoken2'], pn_ok($f['a'], 'GET', $u)['note']['toks'], 'same text again: remembered, no new revision');
    assert_eq('<p>from the phone</p>', DB::value('SELECT body_html FROM notes WHERE id=?', [$n['id']])); assert_eq(409, pn_req($f['a'], 'POST', $u, ['title' => 'Bye', 'body' => '<p>last words</p>', 'rev' => 1, 'last' => 'neverseen'])[0]); },

  'notifications never store a title, text or message; the bell shows them to the person only' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Pelican party', '<p>pelican details</p>'); $id = $n['id']; pn_share($f['a'], $id, [$f['b']], 0, 'pelican message'); DB::update('notes', ['remind_at' => date('Y-m-d H:i:s', time() - 60)], 'id=?', [$id]); N::remind();
    foreach (DB::all('SELECT title, body FROM notifications WHERE url=?', ["/notes/$id"]) as $r) { assert_true(stripos(json_encode($r), 'pelican') === false); }
    $b = pn_req($f['b'], 'GET', '/notifications/feed')[2]; assert_true(str_contains($b, 'shared a note with you: Pelican party') && str_contains($b, 'pelican message')); assert_true(str_contains(pn_req($f['a'], 'GET', '/notifications/feed')[2], 'Reminder: Pelican party'));
    pn_ok($f['a'], 'POST', "/notes/$id/state", ['do' => 'trash']); assert_true(!str_contains(pn_req($f['b'], 'GET', '/notifications/feed')[2], 'Pelican')); },

  'a Super Admin logged in as a team member finds no trace of the notes' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Narwhal letter', '<p>narwhal text</p>'); $id = $n['id']; pn_share($f['a'], $id, [$f['b']], 1, 'narwhal hello');
    foreach (['a', 'b'] as $w) { pn_ok($f[$w], 'POST', "/notes/$id/meta", ['field' => 'pin', 'value' => 1]); } DB::update('note_shares', ['seen_rev' => null], 'note_id=?', [$id]); DB::update('notes', ['remind_at' => date('Y-m-d H:i:s', time() - 60)], 'id=?', [$id]); N::remind();
    $file = DB::insert('files', ['module' => 'notes', 'entity_type' => 'note', 'entity_id' => $id, 'disk_path' => 'notes/none.png', 'original_name' => 'note.png', 'mime' => 'image/png', 'size' => 10, 'uploaded_by' => $f['a'], 'created_at' => date('Y-m-d H:i:s')]);
    $page = static function (string $p): array { \Core\Gate::flush(); $r = http('GET', $p); return [$r->status(), $r->body()]; }; $traces = '~narwhal|/notes\b|nt-quick|nt-w\b~i';
    foreach ([$f['a'], $f['b']] as $u) {
      act_as($u); unset($_SERVER['HTTP_ACCEPT']); [, $h] = $page('/'); assert_true(str_contains($h, 'Narwhal letter') && str_contains($h, 'nt-quick') && str_contains($h, 'href="'.e(url('/notes')).'"'), 'the person sees all of it');
      $_SESSION['as'] = ['uid' => $GLOBALS['ADMIN_ID'], 'sv' => (int) DB::value('SELECT session_version FROM users WHERE id=?', [$GLOBALS['ADMIN_ID']])]; \Core\Auth::forget(); assert_true(\Core\Auth::user() !== null && \Core\Auth::impersonator() !== null);
      foreach (['/', '/notifications', '/search?q=narwhal'] as $p) { [$s, $h] = $page($p); assert_eq(200, $s, $p); $h = str_replace('value="narwhal"', '', preg_replace('~<title>.*?</title>|“narwhal”|&quot;narwhal&quot;~i', '', $h)); assert_true(!preg_match($traces, $h, $m), "$p shows ".($m[0] ?? '')); }
      foreach (['/notes', "/notes/$id", '/notes/options?what=people'] as $p) { assert_eq(403, $page($p)[0], $p); } assert_true(in_array($page("/files/$file/view")[0], [403, 404], true));
      $_SERVER['HTTP_ACCEPT'] = 'application/json'; foreach (['/notifications/feed', '/search?q=narwhal'] as $p) { [, $h] = $page($p); assert_true(!preg_match('~narwhal (letter|text|hello)|notes~i', stripslashes($h)), "$p: $h"); }
      http('POST', '/notifications/read'); assert_true((int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND url=? AND read_at IS NULL', [$u, "/notes/$id"]) > 0, 'still unread for the person'); unset($_SESSION['as']); }
    \Core\Auth::forget(); \Core\Gate::flush(); },

  'reminder: sent once, only to the writer, not for trashed notes' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Call back'); $id = $n['id']; pn_share($f['a'], $id, [$f['b']]);
    assert_eq(422, pn_req($f['a'], 'POST', "/notes/$id/meta", ['field' => 'remind', 'value' => date('Y-m-d\TH:i', time() - 3600)])[0]);
    pn_ok($f['a'], 'POST', "/notes/$id/meta", ['field' => 'remind', 'value' => date('Y-m-d\TH:i', time() + 7200)]);
    $c = static fn (int $u) => (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND title LIKE 'Reminder%' AND url=?", [$u, "/notes/$id"]);
    N::remind(); assert_eq(0, $c($f['a'])); $t = date('Y-m-d H:i:s', time() + 7300); N::remind($t); N::remind($t); assert_eq([1, 0], [$c($f['a']), $c($f['b'])]); },

  'global search finds own and shared notes only; the assistant and AI apps never see notes' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Quokka budget'); $has = static function (int $u): bool { act_as($u); return str_contains(json_encode(N::search('Quokka', pn_user($u))), 'Quokka budget'); };
    assert_true($has($f['a'])); assert_true(!$has($f['b']) && !$has($GLOBALS['ADMIN_ID'])); pn_share($f['a'], $n['id'], [$f['b']]); assert_true($has($f['b']) && !$has($GLOBALS['ADMIN_ID']));
    act_as($f['a']); $m = new ReflectionMethod(\Modules\Ai\Services\Tools::class, 't_search_records'); assert_true(!str_contains(json_encode($m->invoke(null, pn_user($f['a']), ['query' => 'Quokka'])), 'Quokka budget')); },

  'a linked project shows only to people who may see it, and only such projects can be linked' => function () {
    $f = pn_fx(); $p = DB::insert('projects', ['name' => 'Blue Harbour site', 'status' => 'active', 'manager_id' => $f['c'], 'created_by' => $f['c'], 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    \Modules\Projects\Services\ProjectAccess::flush(); $n = pn_new($f['c'], 'Kickoff'); $id = $n['id']; $x = pn_ok($f['c'], 'POST', "/notes/$id/meta", ['field' => 'link', 'project_id' => $p]); assert_eq('Blue Harbour site', $x['note']['project']['name']); assert_true(in_array($id, pn_ids($f['c'], 'q=Harbour'), true));
    pn_share($f['c'], $id, [$f['b']]); $r = pn_req($f['b'], 'GET', "/notes/$id"); assert_true(!str_contains($r[2], 'Blue Harbour')); assert_true(!str_contains(pn_req($f['b'], 'GET', '/notes')[2], 'Blue Harbour') && !in_array($id, pn_ids($f['b'], 'q=Harbour'), true));
    $o = pn_new($f['b'], 'Other'); assert_eq(422, pn_req($f['b'], 'POST', '/notes/'.$o['id'].'/meta', ['field' => 'link', 'project_id' => $p])[0]); },

  'a line becomes a task on my own list' => function () {
    $f = pn_fx(); $n = pn_new($f['a'], 'Plan'); pn_ok($f['a'], 'POST', '/notes/'.$n['id'].'/task', ['title' => 'Order the printer paper']); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM todos WHERE title='Order the printer paper' AND assignee_id=?", [$f['a']])); },

  'the activity log never holds a title or text; a deleted person takes the notes along' => function () {
    $f = pn_fx(); $u = make_user('employee', 'gone@notesunit.test'); $n = pn_new($u, 'Walrus title', '<p>walrus body</p>'); pn_share($u, $n['id'], [$f['b']], 0, 'walrus message'); pn_ok($u, 'POST', '/notes/'.$n['id'].'/state', ['do' => 'trash']); pn_ok($u, 'POST', '/notes/'.$n['id'].'/state', ['do' => 'purge']);
    foreach (DB::all("SELECT * FROM audit_logs WHERE action LIKE 'notes.%'") as $a) { assert_true(stripos(json_encode($a), 'walrus') === false); } assert_true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'notes.%' AND user_id=?", [$u]) >= 2);
    /* deleting the account relies on the foreign keys; a stand-in database without them cannot show it */
    $pdo = DB::pdo(); if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' && !$pdo->query('PRAGMA foreign_keys')->fetchColumn()) { return; }
    $m = pn_new($u, 'Last one'); pn_share($u, $m['id'], [$f['b']]); DB::delete('users', 'id=?', [$u]); assert_eq(null, DB::value('SELECT id FROM notes WHERE id=?', [$m['id']])); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM note_shares WHERE note_id=?', [$m['id']])); },

  'the Notes feature can be switched off' => function () {
    $f = pn_fx(); Features::set('feature:notes', false);
    try { act_as($f['a']); assert_true(in_array(http('GET', '/notes')->status(), [403, 404], true)); } finally { Features::set('feature:notes', true); } },
];
