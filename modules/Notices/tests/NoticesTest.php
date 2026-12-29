<?php
use Core\{Auth, DB};
use Modules\Notices\Services\Notices as N;

/** Admin, manager with one report (emp) and somebody outside the team (out). */
function nc_people(): array {
  static $p; if ($p && DB::value('SELECT 1 FROM users WHERE id=?', [$p['mgr']])) { return $p; }
  $mgr = make_user('manager', 'mgr@notices.test', ['name' => 'Nora Lead']);
  return $p = ['mgr' => $mgr, 'emp' => make_user('employee', 'emp@notices.test', ['name' => 'Emil Team', 'manager_id' => $mgr]), 'out' => make_user('employee', 'out@notices.test', ['name' => 'Olga Other'])]; }
function nc_add(array $f): int { http('POST', '/notices', $f + ['kind' => 'sop', 'title' => 'Nc title', 'body' => '<p>Step one</p>', 'audience' => 'people', 'notify' => '1']); return (int) DB::value('SELECT MAX(id) FROM notices WHERE created_by=?', [Auth::id()]); }

return [
  'notices: an admin writes for everyone; people get a notification, see it as new, and opening it clears that' => function () {
    $p = nc_people(); act_as($GLOBALS['ADMIN_ID']); $id = nc_add(['kind' => 'notice', 'title' => 'Office closed Friday', 'body' => '<p onclick="x()">Closed <script>alert(1)</script><b>all day</b></p>', 'audience' => 'all']);
    $n = DB::find('notices', $id); assert_eq(['<p>Closed <b>all day</b></p>', 'all'], [str_replace(['<strong>', '</strong>'], ['<b>', '</b>'], $n['body_html']), $n['audience']], 'cleaned');
    foreach ([$p['emp'], $p['out'], $p['mgr']] as $u) { assert_eq('New notice: Office closed Friday', DB::value('SELECT title FROM notifications WHERE user_id=? AND url=?', [$u, '/notices/'.$id])); }
    act_as($p['out']); $b = (string) http('GET', '/notices')->body(); assert_true(str_contains($b, 'Office closed Friday') && str_contains($b, '>New<') && !str_contains($b, '/notices/create'));
    $s = http('GET', '/notices/'.$id); assert_eq(200, $s->status()); assert_true(!str_contains((string) $s->body(), 'Who sees it') && !str_contains((string) $s->body(), "/notices/$id/edit")); assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM notice_reads WHERE notice_id=? AND user_id=?', [$id, $p['out']]));
    foreach ([['GET', '/notices/create'], ['POST', '/notices'], ['GET', "/notices/$id/edit"], ['POST', "/notices/$id"], ['POST', "/notices/$id/delete"]] as [$m, $u]) { assert_eq(403, http($m, $u)->status(), $u); } },

  'notices: a manager writes only for the own team and changes only the own ones' => function () {
    $p = nc_people(); act_as($p['mgr']); $f = (string) http('GET', '/notices/create')->body(); assert_true(str_contains($f, 'Emil Team') && !str_contains($f, 'Olga Other') && !str_contains($f, 'Everyone') && str_contains($f, 'My whole team'));
    $was = nc_add(['people' => [$p['emp']]]); assert_true($was > 0); assert_eq($was, nc_add(['people' => [$p['out']]]), 'not for people outside the team'); assert_eq($was, nc_add(['audience' => 'all']), 'not for everyone');
    $mixed = nc_add(['people' => [$p['emp'], $p['out']], 'title' => 'Mixed']); assert_eq([$p['emp']], array_map('intval', DB::column('SELECT user_id FROM notice_people WHERE notice_id=?', [$mixed])));
    act_as($p['out']); assert_eq(404, http('GET', '/notices/'.$was)->status(), 'others cannot open it'); assert_true(!str_contains((string) http('GET', '/notices')->body(), 'Mixed')); assert_true(!json_encode(N::search('Mixed', Auth::user())) || N::search('Mixed', Auth::user()) === []);
    act_as($p['emp']); assert_eq(200, http('GET', '/notices/'.$was)->status()); assert_true(str_contains((string) http('GET', '/hr/employees/'.$p['emp'].'?tab=notices')->body(), 'Nc title'), 'on the own page');
    act_as($GLOBALS['ADMIN_ID']); $a = nc_add(['audience' => 'all', 'title' => 'From admin']); assert_true(str_contains((string) http('GET', '/hr/employees/'.$p['emp'].'?tab=notices')->body(), 'person='.$p['emp']), 'admin adds from the page of a person'); act_as($p['mgr']); assert_eq(403, http('GET', "/notices/$a/edit")->status()); assert_eq(403, http('POST', "/notices/$a/delete")->status()); },

  'notices: a whole team includes people who join it later; a change can be announced again' => function () {
    $p = nc_people(); act_as($p['mgr']); $id = nc_add(['audience' => 'team', 'title' => 'Team SOP']); $new = make_user('employee', 'late@notices.test', ['name' => 'Late Joiner', 'manager_id' => $p['mgr']]);
    act_as($new); assert_eq(200, http('GET', '/notices/'.$id)->status()); assert_true(N::badge() >= 0); act_as($p['out']); assert_eq(404, http('GET', '/notices/'.$id)->status());
    act_as($p['mgr']); $c = static fn () => (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND url=?', [$p['emp'], '/notices/'.$id]); $f = ['kind' => 'sop', 'title' => 'Team SOP 2', 'body' => '<p>x</p>', 'audience' => 'team'];
    http('POST', '/notices/'.$id, $f); assert_eq([1, 1], [$c(), (int) DB::value('SELECT COUNT(*) FROM notice_reads WHERE notice_id=? AND user_id=?', [$id, $new])], 'quiet change'); http('POST', '/notices/'.$id, $f + ['notify' => '1']); assert_eq([2, 0], [$c(), (int) DB::value('SELECT COUNT(*) FROM notice_reads WHERE notice_id=? AND user_id=?', [$id, $new])], 'announced: new again');
    assert_eq(302, http('POST', "/notices/$id/delete")->status()); assert_eq([0, 0], [(int) DB::value('SELECT COUNT(*) FROM notices WHERE id=?', [$id]), $c()]); },
];
