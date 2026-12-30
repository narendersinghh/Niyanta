<?php
use Core\{Auth, DB, Features, Settings};
use Modules\Hr\Services\LeaveService;
use Modules\Projects\Services\{Morning, ProjectAccess, WorkReports};

/** Morning summary: what counts, who sees what, one notification a day. Every day is a working day here unless a test says otherwise. */
function mo_day(int $n): string { return date('Y-m-d', strtotime($n.' days')); }
function mo_task(int $p, string $title, ?int $who, array $x = []): int { return DB::insert('tasks', $x + ['project_id' => $p, 'title' => $title, 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $who, 'created_by' => $GLOBALS['ADMIN_ID'], 'created_at' => mo_day(-30).' 09:00:00', 'updated_at' => mo_day(-20).' 09:00:00']); }
function mo_time(int $u, ?int $p, ?int $t, string $at, int $sec, string $status = 'approved'): void { DB::insert('time_entries', ['user_id' => $u, 'project_id' => $p, 'task_id' => $t, 'started_at' => $at, 'ended_at' => date('Y-m-d H:i:s', strtotime($at) + $sec), 'duration_seconds' => $sec, 'source' => 'manual', 'status' => $status, 'created_at' => $at]); }
function mo_report(int $u, string $day, ?string $blockers, array $x = []): int { return DB::insert('work_reports', $x + ['user_id' => $u, 'type' => 'daily', 'period_start' => $day, 'period_end' => $day, 'summary' => 'Worked', 'blockers' => $blockers, 'status' => 'submitted', 'created_at' => $day.' 18:00:00']); }
function mo_week(string $off = ''): void { Settings::set('general.weekend_days', $off); LeaveService::flush(); }
function mo_of(int $uid, ?string $date = null, bool $people = false): ?array { act_as($uid); ProjectAccess::flush(); return Morning::forUser(Auth::user(), $date, $people); }
function mo_titles(array $l): array { $t = array_column($l, 'title'); sort($t); return $t; }
function mo_fx(): array {
  static $f = null; mo_week();
  if ($f) { return $f; }
  DB::query('DELETE FROM holidays WHERE holiday_date BETWEEN ? AND ?', [mo_day(-20), mo_day(5)]); LeaveService::flush();
  $sa = (int) $GLOBALS['ADMIN_ID']; $now = date('Y-m-d H:i:s');
  $lead = make_user('manager', 'lead@morning.test', ['name' => 'Lena Lead']); $boss = make_user('manager', 'boss@morning.test', ['name' => 'Bo Boss']); $none = make_user('manager', 'none@morning.test');
  $ann = make_user('employee', 'ann@morning.test', ['name' => 'Ann Able', 'manager_id' => $boss]); $ben = make_user('employee', 'ben@morning.test', ['name' => 'Ben Busy']);
  $p = DB::insert('projects', ['name' => 'Morning A', 'status' => 'active', 'manager_id' => $lead, 'deadline' => mo_day(-3), 'created_by' => $sa, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
  $q = DB::insert('projects', ['name' => 'Morning B', 'status' => 'active', 'created_by' => $sa, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
  $hold = DB::insert('projects', ['name' => 'Morning paused', 'status' => 'on_hold', 'manager_id' => $lead, 'deadline' => mo_day(-9), 'created_by' => $sa, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
  foreach ([[$p, $ann], [$p, $ben], [$q, $ann], [$q, $ben], [$q, $boss]] as [$a, $b]) { DB::insert('project_members', ['project_id' => $a, 'user_id' => $b]); }
  $y = mo_day(-1);
  mo_task($p, 'A done yesterday', $ann, ['status' => 'done', 'completed_at' => $y.' 15:00:00']); mo_task($p, 'A done before', $ann, ['status' => 'done', 'completed_at' => mo_day(-2).' 15:00:00']); mo_task($p, 'A done today', $ben, ['status' => 'done', 'completed_at' => date('Y-m-d 00:00:01')]);
  mo_task($q, 'B done yesterday by Ben', $ben, ['status' => 'done', 'completed_at' => $y.' 15:00:00']);
  $late = mo_task($p, 'A late', $ben, ['due_date' => mo_day(-4)]); mo_task($hold, 'Paused late', $ben, ['due_date' => mo_day(-4)]); mo_task($q, 'B late Ann', $ann, ['due_date' => mo_day(-1)]); mo_task($q, 'B late Ben', $ben, ['due_date' => mo_day(-2)]);
  $wait = mo_task($p, 'A waits', $ann, ['due_date' => mo_day(3)]); $ok = mo_task($p, 'A waits for something on time', $ann); $soon = mo_task($p, 'A on time', $ann, ['due_date' => mo_day(4)]);
  DB::insert('task_dependencies', ['task_id' => $wait, 'depends_on_id' => $late]); DB::insert('task_dependencies', ['task_id' => $ok, 'depends_on_id' => $soon]);
  mo_task($p, 'A review old', $ann, ['status' => 'review', 'updated_at' => mo_day(-3).' 10:00:00']); mo_task($p, 'A review new', $ann, ['status' => 'review', 'updated_at' => $y.' 10:00:00']);
  $idle = mo_task($p, 'A idle', $ben, ['status' => 'in_progress']); mo_time($ben, $p, $idle, mo_day(-6).' 10:00:00', 3600);
  $busy = mo_task($p, 'A busy', $ben, ['status' => 'in_progress']); mo_time($ben, $p, $busy, $y.' 10:00:00', 7200); mo_time($ben, $q, null, $y.' 14:00:00', 3600, 'rejected');
  mo_task($p, 'A no tracker', $lead, ['status' => 'in_progress']);
  mo_task($p, 'A due today', $ann, ['due_date' => date('Y-m-d')]); DB::insert('milestones', ['project_id' => $p, 'title' => 'A milestone', 'due_date' => date('Y-m-d'), 'status' => 'pending']);
  $r1 = mo_report($ann, $y, "- Client did not\n answer\n\n* No photos - yet"); $r2 = mo_report($ben, $y, 'No blockers'); mo_report($ben, mo_day(-3), 'Old blocker');
  return $f = compact('sa', 'lead', 'boss', 'none', 'ann', 'ben', 'p', 'q', 'late', 'wait', 'r1', 'r2'); }

return [
  'project manager: finished yesterday, late, stuck and due today of their projects only' => function () {
    $f = mo_fx(); $r = mo_of($f['lead']);
    assert_eq(['A done yesterday'], mo_titles($r['done'])); assert_eq(['A late'], mo_titles($r['late']), 'no paused project, no project of others'); assert_eq(4, $r['late'][0]['days']);
    assert_eq(['Morning A'], mo_titles($r['projects']), 'past the deadline, not the paused one');
    assert_eq(['A idle', 'A review old', 'A waits', 'Client did not answer; No photos - yet'], mo_titles($r['stuck']), 'not: on time, reviewed since yesterday, time tracked, somebody who never tracks, "No blockers", old reports');
    assert_eq(['A due today', 'A milestone'], mo_titles($r['today'])); assert_eq(['done' => 1, 'late' => 2, 'stuck' => 4, 'today' => 2], $r['n']);
    assert_true(str_contains(array_column($r['stuck'], 'note', 'title')['A waits'], 'Waits for “A late” (Ben Busy), 4 days late')); },

  'reporting manager: the direct report\'s tasks in projects they are on, nothing of colleagues' => function () {
    $f = mo_fx(); $r = mo_of($f['boss']);
    assert_eq([], $r['done'], 'Ann finished work in a project the boss may not open'); assert_eq(['B late Ann'], mo_titles($r['late'])); assert_eq([], $r['projects']);
    assert_eq(['Client did not answer; No photos - yet'], mo_titles($r['stuck'])); assert_eq([], $r['today']); },

  'nobody to manage: no page, no card; the page itself opens for managers' => function () {
    $f = mo_fx();
    foreach ([$f['ann'], $f['none']] as $u) { assert_eq(null, mo_of($u)); assert_eq('', Morning::widget(Auth::user())); assert_eq(403, http('GET', '/projects/summary')->status()); }
    act_as($f['lead']); $h = http('GET', '/projects/summary'); assert_eq(200, $h->status()); assert_true(str_contains($h->body(), 'A late') && !str_contains($h->body(), 'B late'));
    assert_true(str_contains(Morning::widget(Auth::user())['html'], 'A late')); assert_eq(200, http('GET', '/projects/summary?date=nonsense')->status());
    act_as($f['sa']); assert_true(str_contains(http('GET', '/projects/summary')->body(), 'B late Ben')); },

  'reports follow the rule of the work reports page' => function () {
    $f = mo_fx(); $since = mo_day(-1);
    foreach ([$f['sa'], $f['lead'], $f['boss']] as $u) { $r = mo_of($u); [$w, $p] = WorkReports::scope(Auth::user());
      $want = array_map('intval', DB::column("SELECT w.id FROM work_reports w JOIN users a ON a.id=w.user_id WHERE w.period_start=? AND w.period_end=? AND $w ORDER BY w.id", [$since, $since, ...$p])); $got = array_values($r['sent']); sort($got); assert_eq($want, $got); } },

  'people: hours without rejected time, finished, update sent or missing, leave without a reason' => function () {
    $f = mo_fx(); $y = mo_day(-1); $type = (int) DB::value('SELECT MIN(id) FROM leave_types');
    $x = array_column(mo_of($f['lead'], null, true)['people'], null, 'id');
    assert_eq([$f['ann'], $f['ben']], array_keys($x)); assert_eq(7200, $x[$f['ben']]['sec']); assert_eq(['Morning A'], $x[$f['ben']]['on']); assert_eq(1, $x[$f['ann']]['done']); assert_eq($f['r2'], $x[$f['ben']]['report']);
    DB::query('DELETE FROM work_reports WHERE id=?', [$f['r2']]); assert_true(array_column(mo_of($f['lead'], null, true)['people'], 'missing', 'id')[$f['ben']], 'missing');
    $l = DB::insert('leave_requests', ['user_id' => $f['ben'], 'leave_type_id' => $type, 'start_date' => $y, 'end_date' => date('Y-m-d'), 'days' => 2, 'status' => 'approved', 'reason' => 'Dentist secret', 'created_at' => $y.' 08:00:00']);
    $r = mo_of($f['lead'], null, true); $b = array_column($r['people'], null, 'id')[$f['ben']]; assert_eq(['full', false], [$b['away'], $b['missing']], 'on leave: no update expected'); assert_eq([$f['ben']], array_map('intval', array_column($r['away'], 'id')));
    $h = http('GET', '/projects/summary')->body(); assert_true(str_contains($h, 'On leave') && !str_contains($h, 'Dentist secret') && !str_contains($h, (string) DB::value('SELECT name FROM leave_types WHERE id=?', [$type])));
    DB::query('DELETE FROM leave_requests WHERE id=?', [$l]); },

  'days: weekend and holiday belong to the working day before; never the future' => function () {
    mo_fx(); $y = mo_day(-1);
    mo_week((string) date('N', strtotime($y))); $d = Morning::day(); assert_eq([mo_day(-2), date('Y-m-d'), true], [$d['day'], $d['to'], $d['current']]); mo_week();
    assert_eq($y, Morning::day()['day']); $h = DB::insert('holidays', ['name' => 'Test holiday', 'holiday_date' => $y, 'optional' => 0]); LeaveService::flush();
    assert_eq(mo_day(-2), Morning::day()['day']); assert_eq(mo_day(-2), Morning::day($y)['day'], 'a day off shows the working day before'); DB::query('DELETE FROM holidays WHERE id=?', [$h]); LeaveService::flush();
    assert_eq($y, Morning::day(mo_day(3))['day'], 'future'); assert_eq(null, Morning::day(date('Y-m-d'))['next']); $o = Morning::day(mo_day(-5)); assert_eq([mo_day(-6), mo_day(-4), false], [$o['prev'], $o['next'], $o['current']]); },

  'an older day shows what was finished and written then, not what is late now' => function () {
    $f = mo_fx(); $r = mo_of($f['lead'], mo_day(-2)); assert_eq(['A done before'], mo_titles($r['done'])); assert_eq([[], [], []], [$r['late'], $r['projects'], $r['today']]);
    assert_eq(['Old blocker'], mo_titles(mo_of($f['lead'], mo_day(-3))['stuck'])); },

  'to-dos somebody else asked for count, own ones and routines do not' => function () {
    $f = mo_fx(); $add = static fn (string $t, int $by, int $to) => DB::insert('todos', ['title' => $t, 'assignee_id' => $to, 'created_by' => $by, 'due_date' => mo_day(-1), 'status' => 'open', 'created_at' => mo_day(-5).' 09:00:00']);
    $ids = [$add('Asked by boss', $f['boss'], $f['ann']), $add('Private of Ann', $f['ann'], $f['ann']), $add('Asked by admin of Ben', $f['sa'], $f['ben'])];
    assert_eq(['Asked by boss', 'B late Ann'], mo_titles(mo_of($f['boss'])['late'])); assert_eq(['A late'], mo_titles(mo_of($f['lead'])['late']));
    $all = mo_titles(mo_of($f['sa'])['late']); assert_true(in_array('Asked by admin of Ben', $all, true) && !in_array('Private of Ann', $all, true));
    Features::set('feature:todos', false); try { assert_eq(['B late Ann'], mo_titles(mo_of($f['boss'])['late'])); } finally { Features::set('feature:todos', true); }
    DB::query('DELETE FROM todos WHERE id IN (?,?,?)', $ids); },

  'switched-off time tracking and work reports leave their parts out' => function () {
    $f = mo_fx(); Features::set('feature:attendance', false); Features::set('feature:work_reports', false);
    try { $r = mo_of($f['lead'], null, true); assert_eq(['A review old', 'A waits'], mo_titles($r['stuck'])); assert_eq([null, false], [$r['people'][0]['sec'], $r['people'][0]['missing']]); assert_eq(200, http('GET', '/projects/summary')->status()); }
    finally { Features::set('feature:attendance', true); Features::set('feature:work_reports', true); } },

  'notification: once a day, only to managers with something to show, same numbers as the page' => function () {
    $f = mo_fx(); act_as(null); $get = static fn (int $u): array => DB::all('SELECT title, body FROM notifications WHERE user_id=? AND url=?', [$u, Morning::URL]);
    Settings::set('projects.morning_sent_on', ''); Settings::set('projects.morning', '0'); assert_eq('switched off', Morning::send()); Settings::set('projects.morning', '1');
    mo_week((string) date('N')); assert_eq('not a working day', Morning::send()); mo_week(); assert_eq([], $get($f['lead']));
    Morning::send(); $n = $get($f['lead']); assert_eq(1, count($n)); assert_eq('Morning summary: 1 finished, 2 late, 4 stuck', $n[0]['title']); assert_true(str_contains($n[0]['body'], 'A late (Ben Busy, 4 days late)'));
    assert_eq(1, count($get($f['boss']))); assert_eq([[], [], []], [$get($f['none']), $get($f['ann']), $get($f['ben'])]);
    assert_eq('already sent today', Morning::send()); assert_eq(1, count($get($f['lead'])));
    foreach (['lead', 'boss', 'sa'] as $k) { assert_eq(Morning::headline(mo_of($f[$k])['n']), $get($f[$k])[0]['title'], $k); } },

  'notification: more managers do not mean more queries' => function () {
    $f = mo_fx(); act_as(null); $run = static function (): int { Settings::set('projects.morning_sent_on', ''); DB::query("DELETE FROM notifications WHERE url=?", [Morning::URL]); $a = (int) DB::first("SHOW SESSION STATUS LIKE 'Com_select'")['Value']; Morning::send(); return (int) DB::first("SHOW SESSION STATUS LIKE 'Com_select'")['Value'] - $a; };
    $run(); $few = $run(); for ($i = 0; $i < 6; $i++) { $m = make_user('manager', "m$i@morning.test"); DB::insert('projects', ['name' => "Extra $i", 'status' => 'active', 'manager_id' => $m, 'deadline' => mo_day(-1), 'created_by' => $f['sa'], 'color' => 'lav', 'created_at' => date('Y-m-d H:i:s')]); }
    assert_eq($few, $run()); },

  'headline leaves out empty parts' => function () {
    assert_eq('Morning summary: 6 finished, 3 late, 2 stuck', Morning::headline(['done' => 6, 'late' => 3, 'stuck' => 2, 'today' => 4])); assert_eq('Morning summary: 2 due today', Morning::headline(['done' => 0, 'late' => 0, 'stuck' => 0, 'today' => 2]));
    assert_eq('', Morning::headline(['done' => 0, 'late' => 0, 'stuck' => 0, 'today' => 0])); Settings::set('projects.morning_time', '99:99'); assert_eq('09:30', Morning::time()); Settings::set('projects.morning_time', '08:15'); assert_eq('08:15', Morning::time()); },

  'date and person change from the summary: only for who may manage the task, only these two fields' => function () {
    $f = mo_fx(); $u = '/tasks/'.$f['late'].'/plan'; $json = static function (string $p, array $in): Core\Response { $_SERVER['HTTP_ACCEPT'] = 'application/json'; try { return http('POST', $p, $in); } finally { unset($_SERVER['HTTP_ACCEPT']); } };
    act_as($f['boss']); assert_true(in_array($json($u, ['due_date' => mo_day(2)])->status(), [403, 404], true), 'not their project'); act_as($f['ben']); assert_eq(403, $json($u, ['due_date' => mo_day(2)])->status()); assert_eq(mo_day(-4), DB::value('SELECT due_date FROM tasks WHERE id=?', [$f['late']]));
    act_as($f['lead']); $r = $json($u, ['due_date' => mo_day(2), 'assignee_id' => (string) $f['ann'], 'title' => 'Hacked', 'status' => 'done']); assert_eq(200, $r->status()); assert_true(str_contains($r->body(), 'Ann Able'));
    assert_eq([mo_day(2), $f['ann'], 'A late', 'todo'], array_values(DB::first('SELECT due_date, assignee_id, title, status FROM tasks WHERE id=?', [$f['late']])));
    assert_true($json($u, ['due_date' => mo_day(2), 'assignee_id' => (string) $f['none']])->status() >= 400, 'not on the project');
    $r = $json('/tasks/'.$f['late'].'/comments', ['body' => 'How far is it?']); assert_eq([200, true], [$r->status(), json_decode($r->body(), true)['ok']]); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM task_comments WHERE task_id=? AND body='How far is it?'", [$f['late']]));
    DB::update('tasks', ['due_date' => mo_day(-4), 'assignee_id' => $f['ben']], 'id=?', [$f['late']]); mo_week('6,7'); Settings::set('projects.morning_time', '09:30'); }];
