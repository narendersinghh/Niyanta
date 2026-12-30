<?php
/** Ready task lists of services: the plan, the editor (rights, copy, suggest), the tasks of new and running projects (dates, people, waiting), one message per person, "You can start". */
use Core\{DB, Settings};
use Modules\Projects\Services\{ProjectWrite, ReadyTasks as RT, ServiceCatalog as SC, TaskSuggest, TaskWrite as TW};

function rt_fx(): array {
  static $f = null; if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $mgr = make_user('manager', 'mgr@ready.test', ['name' => 'Rt Manager']); $a = make_user('employee', 'a@ready.test', ['name' => 'Rt Asha']); $b = make_user('employee', 'b@ready.test', ['name' => 'Rt Bala']); $gone = make_user('employee', 'gone@ready.test', ['name' => 'Rt Gone']);
  $s = static fn (string $n) => DB::insert('services', ['name' => $n, 'description' => 'Pages and launch.', 'color' => 'sky', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $web = $s('Rt Web'); $seo = $s('Rt Seo'); $bare = $s('Rt Bare');
  $cl = DB::insert('clients', ['name' => 'Rt Client', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $row = static fn (string $t, ?int $who, int $d, bool $after = true, string $h = '') => ['title' => $t, 'description' => '', 'assignee_id' => (string) $who, 'days' => (string) $d, 'hours' => $h] + ($after ? ['after' => '1'] : []);
  RT::save($web, [$row('Kick-off', $a, 1, true, '2'), $row('Design', $b, 3), $row('Texts', $a, 2, false), $row('Build', $b, 2), $row('Launch', $gone, 1)], $mgr);
  RT::save($seo, [$row('Kick-off', $a, 1), $row('Keywords', $a, 2)], $mgr);
  DB::update('users', ['status' => 'inactive'], 'id=?', [$gone]);
  return $f = compact('mgr', 'a', 'b', 'gone', 'web', 'seo', 'bare', 'cl', 'row'); }
function rt_tasks(int $pid): array { $o = []; foreach (DB::all('SELECT * FROM tasks WHERE project_id=? ORDER BY position, id', [$pid]) as $t) { $o[$t['title']] = $t; } return $o; }
function rt_deps(int $pid): array { return array_map(static fn ($r) => $r['a'].'<'.$r['b'], DB::all('SELECT a.title a, b.title b FROM task_dependencies d JOIN tasks a ON a.id=d.task_id JOIN tasks b ON b.id=d.depends_on_id WHERE a.project_id=? ORDER BY a.position, b.position', [$pid])); }
function rt_new(array $x = []): int { $f = rt_fx(); return ProjectWrite::create($x + ['name' => 'Rt project '.random_int(1, 999999), 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => 'lav', 'manager_id' => $f['mgr'], 'service_ids' => [$f['web']], 'start_date' => '2027-03-05'], $f['mgr']); }
function rt_notes(int $uid): array { return DB::all('SELECT title, body, url FROM notifications WHERE user_id=? ORDER BY id', [$uid]); }
function rt_quiet(): void { $f = rt_fx(); DB::delete('notifications', 'user_id IN '.DB::in([$f['mgr'], $f['a'], $f['b'], $f['gone']]), [$f['mgr'], $f['a'], $f['b'], $f['gone']]); }

return [
  'the plan: after everything above, together with the row above, done rows take no time' => function () {
    $r = static fn (int $d, bool $a = true) => ['days' => $d, 'after' => $a];
    assert_eq([[1, 1], [2, 4], [2, 3], [5, 6]], RT::plan([$r(1), $r(3), $r(2, false), $r(2)]));
    assert_eq([[1, 2]], RT::plan([$r(2, false)]), 'the first row starts on day 1'); assert_eq(0, RT::length([])); assert_eq([1, 1], RT::plan([$r(0), $r(1)])[1]);
    assert_eq('Day 1', RT::dayLabel([1, 1])); assert_eq('Day 2-4', RT::dayLabel([2, 4])); },

  'working days skip days off and holidays' => function () {
    assert_eq(['2027-03-05', '2027-03-08', '2027-03-09'], array_values(RT::dates('2027-03-05', 3)), 'Friday, then Monday');
    assert_eq('2027-03-08', RT::dates('2027-03-06', 1)[1], 'a start on a day off moves to the next working day');
    $h = DB::insert('holidays', ['name' => 'Rt day', 'holiday_date' => '2031-03-10']); $d = RT::dates('2031-03-07', 2)[2]; DB::delete('holidays', 'id=?', [$h]);
    assert_eq('2031-03-11', $d, 'Monday is a holiday'); },

  'rows are checked: names, days, hours, unknown people' => function () {
    $f = rt_fx(); $row = $f['row'];
    assert_eq([], RT::valid([['title' => ' ', 'days' => '1', 'after' => '1']]), 'empty rows are dropped');
    assert_throws(Core\ValidationException::class, static fn () => RT::valid([['title' => '', 'hours' => '3']])); assert_throws(Core\ValidationException::class, static fn () => RT::valid([['title' => 'X', 'days' => '0']]));
    assert_throws(Core\ValidationException::class, static fn () => RT::valid([['title' => 'X', 'days' => '61']])); assert_throws(Core\ValidationException::class, static fn () => RT::valid([['title' => 'X', 'hours' => 'many']]));
    assert_throws(Core\ValidationException::class, static fn () => RT::valid(array_fill(0, RT::MAX + 1, ['title' => 'X'])));
    assert_eq([null, null], array_column(RT::valid([$row('X', $f['gone'], 1), $row('Y', 999999, 1)]), 'assignee_id')); assert_eq([], RT::valid('x')); },

  'editor: managers save, copy and see totals; employees do not' => function () {
    $f = rt_fx(); act_as($f['a']);
    foreach ([['GET', ''], ['POST', ''], ['GET', '/copy?project=1'], ['POST', '/suggest']] as [$m, $p]) { assert_eq(403, http($m, '/services/'.$f['web'].'/tasks'.$p)->status(), $m.$p); }
    act_as($f['mgr']); $h = (string) http('GET', '/services/'.$f['web'].'/tasks')->body();
    foreach (['Kick-off', 'Rt Gone', 'data-rt-tpl', 'Save list'] as $x) { assert_true(str_contains($h, $x), $x); }
    assert_eq(404, http('GET', '/services/999999/tasks')->status());
    http('POST', '/services/'.$f['bare'].'/tasks', ['tasks' => ['7' => $f['row']('Second', $f['a'], 2), '3' => $f['row']('First', null, 1, false)]]);
    $l = RT::lists([$f['bare']])[$f['bare']]; assert_eq(['Second', 'First'], array_column($l, 'title'), 'order of the form'); assert_eq([2, 2], RT::totals()[$f['bare']]);
    http('POST', '/services/'.$f['bare'].'/tasks', ['tasks' => [['title' => '', 'hours' => '4']]]); assert_eq(2, count(RT::lists([$f['bare']])[$f['bare']]), 'a mistake changes nothing');
    http('POST', '/services/'.$f['bare'].'/tasks', []); assert_eq([], RT::lists([$f['bare']]), 'an empty list'); assert_true(str_contains((string) http('GET', '/services')->body(), '5 tasks')); },

  'a person whose account was turned off stays in the list when it is saved again' => function () {
    $f = rt_fx(); $l = RT::lists([$f['web']])[$f['web']];
    RT::save($f['web'], array_map(static fn ($r) => ['assignee_id' => (string) $r['assignee_id'], 'days' => (string) $r['days'], 'hours' => (string) $r['hours'], 'after' => $r['after'] ? '1' : '0'] + $r, $l), $f['mgr']);
    assert_eq($l, RT::lists([$f['web']])[$f['web']]); },

  'new project: tasks with dates, people, team and waiting; one message per person' => function () {
    $f = rt_fx(); rt_quiet(); $pid = rt_new(['name' => 'Rt Site']); $t = rt_tasks($pid);
    assert_eq(['Kick-off', 'Design', 'Texts', 'Build', 'Launch'], array_keys($t));
    assert_eq(['2027-03-05', '2027-03-05', '2027-03-08', '2027-03-10', '2027-03-08', '2027-03-09'], [$t['Kick-off']['start_date'], $t['Kick-off']['due_date'], $t['Design']['start_date'], $t['Design']['due_date'], $t['Texts']['start_date'], $t['Texts']['due_date']]);
    assert_eq(['2027-03-11', '2027-03-12', '2027-03-15'], [$t['Build']['start_date'], $t['Build']['due_date'], $t['Launch']['due_date']]); assert_eq('2.00', $t['Kick-off']['estimated_hours']);
    assert_eq(['Design<Kick-off', 'Texts<Kick-off', 'Build<Design', 'Build<Texts', 'Launch<Build'], rt_deps($pid)); assert_eq(null, $t['Launch']['assignee_id'], 'account is off');
    $team = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$pid])); sort($team); $want = [$f['a'], $f['b']]; sort($want); assert_eq($want, $team);
    assert_eq(['2 tasks for you in Rt Site'], array_column(rt_notes($f['a']), 'title')); assert_eq(['2 tasks for you in Rt Site'], array_column(rt_notes($f['b']), 'title')); assert_eq([], rt_notes($f['mgr'])); assert_eq([], rt_notes($f['gone'])); },

  'new project without them, finished project, two services with the same step' => function () {
    $f = rt_fx(); assert_eq([], rt_tasks(rt_new(['ready_tasks' => '0']))); assert_eq([], rt_tasks(rt_new(['status' => 'completed']))); assert_eq([], rt_tasks(rt_new(['service_ids' => [$f['bare']]])));
    $p = rt_new(['service_ids' => [$f['web'], $f['seo']]]); assert_eq(6, count(rt_tasks($p)), 'Kick-off once'); assert_eq(6, (int) DB::value('SELECT COUNT(*) FROM tasks WHERE project_id=?', [$p])); assert_true(in_array('Keywords<Kick-off', rt_deps($p), true)); },

  'form and dialog: tasks by default, the tick leaves them out' => function () {
    $f = rt_fx(); act_as($f['mgr']); $h = (string) http('GET', '/projects/create')->body(); assert_true(str_contains($h, 'data-pj-ready') && str_contains($h, 'data-ready='), 'line on the form');
    $in = ['quick' => '1', 'client_id' => (string) $f['cl'], 'service_ids' => [(string) $f['web']], 'name' => 'Rt quick one'];
    http('POST', '/projects', $in + ['ready_tasks' => '1']); $id = (int) DB::value("SELECT id FROM projects WHERE name='Rt quick one'"); assert_true($id > 0); assert_eq(5, count(rt_tasks($id)));
    http('POST', '/projects', ['name' => 'Rt quick two', 'ready_tasks' => '0'] + $in); $id = (int) DB::value("SELECT id FROM projects WHERE name='Rt quick two'"); assert_true($id > 0); assert_eq([], rt_tasks($id)); },

  'bulk create: one message for all projects' => function () {
    $f = rt_fx(); rt_quiet(); $now = date('Y-m-d H:i:s'); $c = []; foreach (['Rt One', 'Rt Two'] as $n) { $c[] = DB::insert('clients', ['name' => $n, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]); }
    $r = SC::bulkCreate([$f['web']], $c, $f['mgr']); assert_eq(2, count($r['created'])); foreach ($r['created'] as $p) { assert_eq(5, count(rt_tasks($p))); assert_eq(5, count(rt_deps($p))); }
    assert_eq(['4 tasks for you in 2 projects'], array_column(rt_notes($f['a']), 'title')); },

  'running project: only what is missing, once, with rights' => function () {
    $f = rt_fx(); $p = rt_new(['ready_tasks' => '0']); $now = date('Y-m-d H:i:s');
    $k = DB::insert('tasks', ['project_id' => $p, 'title' => 'kick-off', 'status' => 'done', 'priority' => 'medium', 'position' => 1, 'created_at' => $now, 'updated_at' => $now]); $d = DB::insert('tasks', ['project_id' => $p, 'title' => 'Design', 'status' => 'in_progress', 'priority' => 'medium', 'position' => 1, 'created_at' => $now, 'updated_at' => $now]);
    assert_eq([3, 6, 2], RT::missing($p, [$f['web']])); act_as($f['mgr']); assert_true(str_contains((string) http('GET', "/projects/$p?tab=board")->body(), 'Add ready tasks'));
    act_as($f['b']); assert_eq(403, http('POST', "/projects/$p/ready-tasks", ['start_date' => '2027-03-05'])->status()); assert_eq(2, count(rt_tasks($p)));
    act_as($f['mgr']); http('POST', "/projects/$p/ready-tasks", ['start_date' => '']); assert_eq(2, count(rt_tasks($p)), 'a day is needed');
    http('POST', "/projects/$p/ready-tasks", ['start_date' => '2027-03-05']); $t = rt_tasks($p); assert_eq(5, count($t)); assert_eq(['Build<Design', 'Build<Texts', 'Launch<Build'], array_values(array_filter(rt_deps($p), static fn ($x) => !str_starts_with($x, 'Texts')))); assert_eq('2027-03-05', $t['Texts']['start_date'], 'the finished kick-off takes no day');
    http('POST', "/projects/$p/ready-tasks", ['start_date' => '2027-03-05']); assert_eq(5, count(rt_tasks($p)), 'pressed again'); assert_eq(0, RT::missing($p, [$f['web']])[0]); assert_true(!str_contains((string) http('GET', "/projects/$p?tab=board")->body(), 'id="rt-add"')); },

  'people outside the team stay out when the user may not change the project' => function () {
    $f = rt_fx(); $p = rt_new(['ready_tasks' => '0']); DB::insert('project_members', ['project_id' => $p, 'user_id' => $f['a']]); RT::addTo(DB::find('projects', $p), '2027-03-05', $f['mgr'], false);
    $t = rt_tasks($p); assert_eq([$f['a'], null], [(int) $t['Kick-off']['assignee_id'], $t['Design']['assignee_id']]); assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM project_members WHERE project_id=?', [$p])); },

  'a finished task tells the next people, only when nothing else is open' => function () {
    $f = rt_fx(); $p = rt_new(); $t = rt_tasks($p); $say = static fn (int $u) => array_column(rt_notes($u), 'title'); $f2 = static fn (string $n) => TW::find((int) rt_tasks($p)[$n]['id']);
    rt_quiet(); TW::status($f2('Kick-off'), 'in_progress', $f['a']); assert_eq([], $say($f['b']));
    TW::status($f2('Kick-off'), 'done', $f['a']); assert_eq(['You can start: Design'], $say($f['b'])); assert_eq([], $say($f['a']), 'not the person who finished it');
    assert_true(str_ends_with(rt_notes($f['b'])[0]['url'], '/tasks/'.$t['Design']['id'])); rt_quiet();
    TW::status($f2('Texts'), 'done', $f['a']); assert_eq([], array_values(array_filter($say($f['b']), static fn ($x) => str_starts_with($x, 'You can start'))), 'the design is still open');
    TW::update($f2('Design'), ['status' => 'done'] + TW::input($f2('Design')), $f['mgr']); assert_eq(['You can start: Build'], array_values(array_filter($say($f['b']), static fn ($x) => str_starts_with($x, 'You can start'))), 'also from the task form');
    rt_quiet(); TW::update($f2('Design'), TW::input($f2('Design')), $f['mgr']); assert_eq([], $say($f['b']), 'saving a finished task says nothing'); },

  'the review step tells the next person too; closed projects do not' => function () {
    $f = rt_fx(); $p = rt_new(); $id = (int) rt_tasks($p)['Kick-off']['id']; rt_quiet(); TW::status(TW::find($id), 'review', $f['a']); assert_eq([], rt_notes($f['b'])); TW::status(TW::find($id), 'done', $f['mgr']);
    assert_eq(['You can start: Design'], array_column(rt_notes($f['b']), 'title')); $p = rt_new(); DB::update('projects', ['status' => 'inactive'], 'id=?', [$p]); rt_quiet(); TW::status(TW::find((int) rt_tasks($p)['Kick-off']['id']), 'done', $f['mgr']); assert_eq([], rt_notes($f['b'])); },

  'copy from a project gives the same list back; only projects the person can see' => function () {
    $f = rt_fx(); $p = rt_new(); act_as($f['mgr']); $r = http('GET', '/services/'.$f['bare'].'/tasks/copy?project='.$p); assert_eq(200, $r->status()); $rows = json_decode((string) $r->body(), true)['rows'];
    assert_eq(['Kick-off', 'Texts', 'Design', 'Build', 'Launch'], array_column($rows, 'title')); assert_eq([1, 2, 3, 2, 1], array_column($rows, 'days')); assert_eq([true, true, false, true, true], array_column($rows, 'after')); assert_eq([], RT::lists([$f['bare']]), 'nothing is saved');
    assert_eq(404, http('GET', '/services/'.$f['bare'].'/tasks/copy?project=999999')->status()); },

  'a suggestion fills the form only, without gaps, and is counted' => function () {
    $f = rt_fx(); act_as($f['mgr']); DB::query('DELETE FROM ai_models'); DB::query('DELETE FROM rate_limits'); DB::query('DELETE FROM ai_usage'); Settings::setMany(['ai.enabled' => '1', 'ai.redact_pii' => '1', 'ai.monthly_token_budget' => '0', 'ai.user_daily_requests' => '0']);
    assert_eq(403, http('POST', '/services/'.$f['bare'].'/tasks/suggest')->status(), 'no model'); assert_true(!str_contains((string) http('GET', '/services/'.$f['bare'].'/tasks')->body(), 'data-rt-suggest='));
    DB::insert('ai_models', ['label' => 'M', 'preset' => 'custom', 'provider' => 'openai_compatible', 'base_url' => 'https://ai.example.com/v1', 'model' => 'unit', 'is_default' => 1, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    $ask = null; $say = "Here:\n```json\n".'{"tasks":[{"title":"Plan the pages — now","details":"Send it to [client name].","days":2,"hours":4,"together":false},{"title":"","days":1},{"title":"Write texts","details":"","days":99,"hours":null,"together":true}]}'."\n```";
    TaskSuggest::$transport = static function ($u, $h, $b) use (&$ask, &$say) { $ask = $b; return ['code' => 200, 'json' => ['model' => 'unit', 'choices' => [['message' => ['role' => 'assistant', 'content' => $say], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]], 'raw' => '']; };
    try {
      $r = http('POST', '/services/'.$f['bare'].'/tasks/suggest'); assert_eq(200, $r->status(), (string) $r->body()); $rows = json_decode((string) $r->body(), true)['rows'];
      assert_eq(['Plan the pages, now', 'Write texts'], array_column($rows, 'title')); assert_eq([2, RT::MAX_DAYS], array_column($rows, 'days')); assert_eq([true, false], array_column($rows, 'after')); assert_true(!str_contains((string) json_encode($rows), '['.'client')); assert_eq([], RT::lists([$f['bare']]), 'nothing is saved');
      assert_true(str_contains((string) json_encode($ask), 'Rt Bare') && !str_contains((string) json_encode($ask), 'Rt Client')); assert_eq(['task_list', 'ok'], array_values(DB::first('SELECT feature, status FROM ai_usage ORDER BY id DESC LIMIT 1')));
      $say = 'No idea.'; $r = http('POST', '/services/'.$f['bare'].'/tasks/suggest'); assert_eq(502, $r->status()); assert_eq('error', DB::value('SELECT status FROM ai_usage ORDER BY id DESC LIMIT 1')); }
    finally { TaskSuggest::$transport = null; DB::query('DELETE FROM ai_models'); } },
];
