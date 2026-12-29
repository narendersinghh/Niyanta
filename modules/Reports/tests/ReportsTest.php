<?php
use Core\{DB, Features, Gate};
use Modules\Reports\Services\{Download, Health, Metrics, Notes, Period, Reports, Ui};

/** Fixture: two project managers, a client manager without projects of their own, two team members, tasks, time and a client log. */
function rp_fx(): array {
  static $f = null;
  unset($_SERVER['HTTP_ACCEPT']);
  if ($f) { return $f; }
  Features::set('feature:meetings', true);
  $now = date('Y-m-d H:i:s'); $t = strtotime('today 12:00'); $day = static fn (int $n): string => date('Y-m-d', $t + $n * 86400);
  $pm = make_user('manager', 'pm@reports.test', ['name' => 'Priya Planner']); $cm = make_user('manager', 'cm@reports.test', ['name' => 'Colin Contact']); $idle = make_user('manager', 'idle@reports.test', ['name' => 'Ida Nothing']);
  $a = make_user('employee', 'a@reports.test', ['name' => 'Arun Builder', 'manager_id' => $pm]); $b = make_user('employee', 'b@reports.test', ['name' => 'Bela Writer', 'manager_id' => $pm]);
  $client = DB::insert('clients', ['name' => 'Dana', 'company' => 'Delta Reports Ltd', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('client_managers', ['client_id' => $client, 'user_id' => $cm]);
  $proj = static fn (string $n, ?int $m, array $x = []): int => DB::insert('projects', $x + ['name' => $n, 'client_id' => $client, 'status' => 'active', 'manager_id' => $m, 'progress' => 40, 'budget' => 987654, 'created_by' => $pm, 'created_at' => $now, 'updated_at' => $now]);
  $late = $proj('Report late project', $pm, ['deadline' => $day(-3), 'progress' => 60]); $fine = $proj('Report fine project', $pm, ['deadline' => $day(60), 'progress' => 20]); $free = $proj('Report unmanaged project', null);
  $proj('Report finished project', $pm, ['status' => 'completed', 'progress' => 100]);
  foreach ([[$late, $a], [$fine, $a], [$fine, $b]] as [$p, $u]) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $u]); }
  $task = static fn (int $p, ?int $u, string $title, array $x): int => DB::insert('tasks', $x + ['project_id' => $p, 'assignee_id' => $u, 'title' => $title, 'status' => 'todo', 'created_by' => $pm, 'created_at' => $now, 'updated_at' => $now]);
  $task($late, $a, 'RP on time', ['status' => 'done', 'due_date' => $day(0), 'completed_at' => $now]);
  $task($late, $a, 'RP finished late', ['status' => 'done', 'due_date' => $day(-1), 'completed_at' => $now]);
  $task($late, $a, 'RP missed', ['due_date' => $day(-1)]);
  $task($fine, $b, 'RP future', ['due_date' => $day(9)]);
  $task($free, $b, 'RP unmanaged done', ['status' => 'done', 'completed_at' => $now]);
  DB::insert('todos', ['title' => 'RP private to-do', 'assignee_id' => $a, 'created_by' => $a, 'priority' => 'medium', 'status' => 'done', 'due_date' => $day(0), 'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
  $time = static fn (int $u, int $p, int $sec, string $s = 'approved'): int => DB::insert('time_entries', ['user_id' => $u, 'project_id' => $p, 'started_at' => $day(0).' 00:00:01', 'ended_at' => $day(0).' 00:00:02', 'duration_seconds' => $sec, 'status' => $s, 'is_running' => 0, 'created_at' => $now]);
  $time($a, $late, 7200); $time($b, $fine, 3600); $time($a, $late, 9999, 'rejected'); $time($a, $late, 9999, 'pending'); $time($pm, $late, 1800);
  DB::insert('milestones', ['project_id' => $late, 'title' => 'RP milestone', 'due_date' => $day(-2), 'status' => 'pending']);
  DB::insert('client_activities', ['client_id' => $client, 'user_id' => $cm, 'type' => 'call', 'title' => 'RP call', 'occurred_at' => $day(0).' 00:00:01', 'created_at' => $now]);
  \Modules\Projects\Services\ProjectAccess::flush(); \Modules\Crm\Services\ClientAccess::flush();
  return $f = compact('pm', 'cm', 'idle', 'a', 'b', 'client', 'late', 'fine', 'free'); }

/** A range around today, so the numbers do not depend on the day the tests run. */
function rp_range(): Period { return Period::make(['p' => 'custom', 'from' => date('Y-m-d', strtotime('-6 day')), 'to' => date('Y-m-d')]); }
function rp_q(): string { return '?'.http_build_query(rp_range()->query()); }
function rp_note(int $to, array $x = []): int { http('POST', '/reports/notes', $x + ['user_id' => $to, 'type' => 'complaint', 'body' => 'RP secret text', 'about' => '', 'return' => '/reports/members']); return (int) DB::value('SELECT MAX(id) FROM report_notes WHERE user_id=?', [$to]); }

return [
  'period: presets, steps and the range compared with' => function () {
    $m = Period::make([], '2026-12-15');
    assert_eq(['2026-12-01', '2026-12-31', '2026-12-15', '2026-11-01', '2026-11-15'], [$m->from, $m->to, $m->end, $m->prevFrom, $m->prevEnd], 'running month against the same days of the last one');
    $n = Period::make(['p' => 'month', 'd' => '2026-03-10'], '2026-12-15');
    assert_eq(['2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'], [$n->from, $n->end, $n->prevFrom, $n->prevEnd], 'a finished month against the whole month before');
    $w = Period::make(['p' => 'week'], '2026-12-16');
    assert_eq(['2026-12-14', '2026-12-20', '2026-12-07', '2026-12-09'], [$w->from, $w->to, $w->prevFrom, $w->prevEnd]);
    assert_eq(null, $w->step(1), 'no step into the future'); assert_eq(['p' => 'week', 'd' => '2026-12-13'], $w->step(-1));
    $c = Period::make(['p' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-01'], '2026-12-15');
    assert_eq(['2026-12-01', '2026-12-10', '2026-11-21', '2026-11-30'], [$c->from, $c->to, $c->prevFrom, $c->prevEnd], 'swapped dates are put in order');
    assert_eq('month', Period::make(['p' => 'custom', 'from' => 'x'], '2026-12-15')->kind); assert_eq('2026-12-15', Period::make(['p' => 'day', 'd' => '2031-01-01'], '2026-12-15')->from);
    assert_eq(366, Period::make(['p' => 'custom', 'from' => '2020-01-01', 'to' => '2026-01-01'], '2026-12-15')->days(), 'at most a year');
    assert_eq(14, count(Period::make(['p' => 'day'], '2026-12-15')->buckets()[1]), 'a day shows the two weeks up to it'); },

  'status rules: plain reasons, the worst one decides' => function () {
    $now = '2026-12-15 10:00:00'; $t = static fn (int $o, int $open, int $j = 0, ?int $r = null): array => ['overdue' => $o, 'open' => $open, 'judged' => $j, 'rate' => $r];
    assert_eq('ok', Health::manager(['projects' => ['active' => 3, 'overdue' => 0], 'tasks' => $t(1, 20, 10, 90), 'last_active' => $now], $now)[0]);
    $h = Health::manager(['projects' => ['active' => 5, 'overdue' => 2], 'tasks' => $t(3, 20, 10, 70), 'last_active' => $now], $now);
    assert_eq('risk', $h[0]); assert_eq('2 projects past the deadline', $h[1][0], 'worst reason first'); assert_eq(3, count($h[1]));
    assert_eq('warn', Health::manager(['projects' => ['active' => 1, 'overdue' => 1], 'tasks' => $t(0, 5)], $now)[0], 'the only project being late is not yet a risk');
    assert_eq('warn', Health::member(['tasks' => $t(0, 4), 'workdays' => 10, 'expected' => 288000, 'hours' => 144000])[0], 'half of the scheduled hours');
    assert_eq('ok', Health::member(['tasks' => $t(0, 4, 2, 0), 'workdays' => 2, 'expected' => 57600, 'hours' => 0])[0], 'too little to judge');
    assert_eq('hold', Health::project(['status' => 'on_hold', 'deadline' => '2020-01-01', 'progress' => 1], '2026-12-15')[0]);
    assert_eq('risk', Health::project(['status' => 'active', 'deadline' => '2026-12-14', 'progress' => 99], '2026-12-15')[0]); },

  'change arrows: coloured by whether it is good news' => function () {
    assert_eq(['50%', true, 'good'], Ui::change(15, 10)); assert_eq(['50%', true, 'bad'], Ui::change(15, 10, false)); assert_eq('flat', Ui::change(15, 10, null)[2]);
    assert_eq(['5 pts', false, 'bad'], Ui::change(80, 85, true, true)); assert_eq(null, Ui::change(0, 0)); assert_eq(null, Ui::change(null, 5)); },

  'access: only with reports.view, for the whole company, never money' => function () {
    $f = rp_fx(); $urls = ['/reports', '/reports/members', '/reports/projects', '/reports/clients', '/reports/managers/'.$f['pm'], '/reports/members/'.$f['a'], '/reports/projects/'.$f['late'], '/reports/clients/'.$f['client'], '/reports/members/csv', '/reports/projects/pdf', '/reports/clients/'.$f['client'].'/pdf'];
    foreach ([$f['pm'], $f['a'], make_user('hr', 'hr@reports.test')] as $u) {
      act_as($u);
      foreach ($urls as $x) { assert_eq(403, http('GET', $x)->status(), $x.' blocked'); }
      assert_eq(403, http('POST', '/reports/notes', ['user_id' => $f['b'], 'type' => 'idea', 'body' => 'x'])->status());
      assert_true(!str_contains(http('GET', '/')->body(), 'Company Reports'), 'no menu entry'); }
    act_as($GLOBALS['ADMIN_ID']);
    foreach ($urls as $x) { assert_eq(200, http('GET', $x.(str_contains($x, 'csv') || str_contains($x, 'pdf') ? '' : rp_q()))->status(), $x); }
    foreach (['/reports/managers/999999', '/reports/projects/999999', '/reports/clients/999999', '/reports/nothing'] as $x) { assert_eq(404, http('GET', $x)->status(), $x); }
    $all = ''; foreach (array_slice($urls, 0, 8) as $x) { $all .= http('GET', $x.rp_q())->body(); }
    assert_true(!str_contains($all, '987,654') && !str_contains($all, '987654') && !str_contains($all, 'RP private to-do'), 'no budget and no to-do titles');
    assert_true(str_contains($all, 'Company Reports') && str_contains($all, 'RP missed'), 'overdue task listed');
    /* another role can be given it */
    $role = DB::insert('roles', ['slug' => 'rp_watcher', 'name' => 'Watcher', 'created_at' => date('Y-m-d H:i:s')]); DB::insert('role_permissions', ['role_id' => $role, 'permission' => 'reports.view']);
    $w = make_user('rp_watcher', 'watch@reports.test'); act_as($w);
    $r = http('GET', '/reports'.rp_q()); assert_eq(200, $r->status()); assert_true(str_contains($r->body(), 'Priya Planner') && str_contains(http('GET', '/')->body(), 'Company Reports'));
    $d = http('GET', '/reports/projects/'.$f['late'].rp_q())->body(); assert_true(str_contains($d, 'RP missed') && !str_contains($d, '/tasks/'), 'names without links the reader may not open'); },

  'managers: numbers of the people who report to them, else of their projects' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']); $rows = Reports::managers(rp_range());
    assert_true(isset($rows[$f['pm']], $rows[$f['cm']], $rows[$f['idle']]) && !isset($rows[$f['a']]) && !isset($rows[$f['b']]), 'who counts as a project manager');
    $r = $rows[$f['pm']];
    assert_eq([2, 0, 1, 40], [$r['projects']['active'], $r['projects']['on_hold'], $r['projects']['overdue'], (int) $r['projects']['progress']]);
    assert_eq(['team', [$f['a'], $f['b']]], [$r['of'], array_values(array_intersect([$f['a'], $f['b']], array_keys($r['staff'])))]); assert_eq([1, 1, 1], [$r['delivery']['ontime'], $r['delivery']['late'], $r['delivery']['undated'] + 1]);
    assert_eq([4, 1, 2, 2, 4, 50], [$r['tasks']['done'], $r['tasks']['overdue'], $r['tasks']['open'], $r['tasks']['ontime'], $r['tasks']['judged'], $r['tasks']['rate']]);
    assert_eq([1800, 10800], [$r['hours']['cur'], $r['team_hours']['cur']], 'rejected and waiting time never counts');
    assert_true($r['health'][0] !== 'ok' && in_array('1 project past the deadline', $r['health'][1], true));
    $c = $rows[$f['cm']]; assert_eq(['projects', []], [$c['of'], $c['staff']]);
    assert_eq([1, 1, 1, 1], [$c['projects']['active'], $c['tasks']['done'], $c['clients'], $c['logs']['cur']], 'the unmanaged project of their client');
    $d = Reports::detail('managers', $f['pm'], rp_range());
    assert_eq(2, count($d['projects'])); assert_eq(['RP missed'], array_column($d['overdue'], 'title')); assert_eq(4, (int) array_sum($d['trend']['tasks'])); assert_eq(3.0, round(array_sum($d['trend']['hours']), 1));
    assert_eq($r['tasks'], $d['row']['tasks'], 'list and detail page agree');
    /* reporting to somebody is enough, without the role or a project */
    $lead = make_user('employee', 'tl@reports.test', ['name' => 'Tara Teamlead']); assert_true(!isset(Reports::managers(rp_range())[$lead]));
    $new = make_user('employee', 'nw@reports.test', ['name' => 'Nico New', 'manager_id' => $lead]); $t = Reports::managers(rp_range())[$lead]; assert_eq([$new], array_keys($t['staff']));
    $b = http('GET', '/reports/managers/'.$lead.rp_q())->body(); assert_true(str_contains($b, 'Their team') && str_contains($b, 'Nico New') && str_contains($b, 'Own performance'));
    $b = http('GET', '/reports/members'.rp_q())->body(); assert_true(str_contains($b, 'Team member performance') && str_contains($b, 'All team members') && !str_contains($b, 'As team member'));
    $r = http('GET', '/reports/members'.rp_q().'&id='.$new); assert_eq(302, $r->status()); assert_true(str_contains((string) $r->headers()['Location'], '/reports/members/'.$new.'?p=custom'), 'the menu opens one report'); assert_true(str_contains(http('GET', '/reports/members/'.$new)->body(), 'reports to Tara Teamlead'));
    DB::query("UPDATE users SET status='inactive' WHERE id IN (?,?)", [$lead, $new]); },

  'clients: projects and payments on time, amounts only with invoice access' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']); $now = date('Y-m-d H:i:s'); $d = static fn (int $n): string => Period::add(date('Y-m-d'), $n);
    $c = DB::insert('clients', ['name' => 'Payer', 'company' => 'RP Payer Ltd', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $inv = static function (string $no, string $st, ?string $due, ?string $paid = null) use ($c, $now, $d): void { $i = DB::insert('invoices', ['client_id' => $c, 'number' => $no, 'issue_date' => $d(-40), 'due_date' => $due, 'status' => $st, 'total' => 4321, 'amount_paid' => $paid ? 4321 : 0, 'created_at' => $now, 'updated_at' => $now]); if ($paid) { DB::insert('payments', ['invoice_id' => $i, 'client_id' => $c, 'amount' => 4321, 'paid_on' => $paid, 'created_at' => $now]); } };
    assert_eq('hold', Health::project(['status' => 'inactive', 'deadline' => null, 'progress' => 1], $d(0))[0]);
    $inv('RP-1', 'paid', $d(-3), $d(-3)); $inv('RP-2', 'paid', $d(-4), $d(-1)); $inv('RP-3', 'paid', $d(-60), $d(-50)); $inv('RP-4', 'draft', $d(-2));
    $x = Reports::clients(rp_range(), $c)[$c]['pay']; assert_eq([3, 1, 1, 0, 2, 50, 0, 3, 33], [$x['n'], $x['ontime'], $x['late'], $x['unpaid'], $x['judged'], $x['rate'], $x['overdue'], $x['year'], $x['year_rate']], 'drafts never count'); assert_eq(7, $x['days_late'], '3 and 10 days late');
    $inv('RP-5', 'sent', $d(-2)); $r = Reports::clients(rp_range(), $c)[$c]; assert_eq([1, $d(-2), 'warn'], [$r['pay']['overdue'], $r['pay']['oldest'], $r['health'][0]]); assert_eq('1 invoice overdue, for 2 days', $r['health'][1][0]);
    $inv('RP-6', 'overdue', $d(-45)); assert_eq('risk', Reports::clients(rp_range(), $c)[$c]['health'][0]);
    $p = static fn (string $n, array $v): int => DB::insert('projects', $v + ['name' => $n, 'client_id' => $c, 'manager_id' => $f['cm'], 'created_at' => $now, 'updated_at' => $now]);
    $ok = $p('RP done early', ['status' => 'completed', 'deadline' => $d(0), 'completed_on' => $d(-1)]); $bad = $p('RP done late', ['status' => 'completed', 'deadline' => $d(-3), 'completed_on' => $d(-1)]); $p('RP open-ended', ['status' => 'active']);
    $v = Reports::clients(rp_range(), $c)[$c]['delivery']; assert_eq([1, 1, 50, 1, 2], [$v['ontime'], $v['late'], $v['rate'], $v['undated'], $v['finished']]);
    assert_eq(['Finished on time', 'Finished 2 days late'], [Reports::projects(rp_range(), ['id' => $ok])[$ok]['health'][1][0], Reports::projects(rp_range(), ['id' => $bad])[$bad]['health'][1][0]]);
    $b = http('GET', '/reports/clients/'.$c.rp_q())->body(); foreach (['RP-2', 'Paid 3 days late', 'Overdue 45 days', '4,321', 'Paid on time'] as $s) { assert_true(str_contains($b, $s), $s); } assert_true(!str_contains($b, 'RP-4'), 'no drafts');
    act_as((int) DB::value("SELECT id FROM users WHERE email='watch@reports.test'")); $b = http('GET', '/reports/clients/'.$c.rp_q())->body(); assert_true(str_contains($b, 'Paid 3 days late') && !str_contains($b, '4,321'), 'no amounts without invoice access'); act_as($GLOBALS['ADMIN_ID']);
    assert_true(!str_contains((string) json_encode(Download::table('clients', Reports::clients(rp_range()))), '4321') && str_starts_with(http('GET', '/reports/clients/'.$c.'/pdf'.rp_q())->body(), '%PDF-'));
    /* the finish day is kept by every way to complete a project */
    http('POST', '/projects/'.$ok.'/status', ['status' => 'active']); assert_eq(null, DB::find('projects', $ok)['completed_on']); http('POST', '/projects/'.$ok.'/status', ['status' => 'completed']); assert_eq($d(0), DB::find('projects', $ok)['completed_on']);
    DB::query("UPDATE clients SET status='inactive' WHERE id=?", [$c]); },

  'notes: about a stat, project, client, task or meeting, named in the notification' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']); $now = date('Y-m-d H:i:s');
    $met = DB::insert('client_activities', ['client_id' => $f['client'], 'user_id' => $f['a'], 'type' => 'meeting', 'title' => 'RP kickoff', 'occurred_at' => date('Y-m-d').' 00:00:01', 'created_at' => $now]); $task = (int) DB::value("SELECT id FROM tasks WHERE title='RP finished late'");
    $b = http('GET', '/reports/members/'.$f['a'].rp_q())->body(); foreach (['RP kickoff', 'stat:finished-on-time', 'task:'.$task, 'meeting:'.$met, 'project:'.$f['late'], '1 day late'] as $s) { assert_true(str_contains($b, $s), $s); }
    $say = static function (string $about, string $on = '') use ($f): array { $id = rp_note($f['a'], ['about' => $about, 'on' => $on, 'type' => 'appreciation'] + rp_range()->query()); $n = DB::find('report_notes', $id); return [$n, (string) DB::value('SELECT CONCAT(title, \' | \', body) FROM notifications WHERE url=?', ['/reports/my-notes?note='.$id])]; };
    $lb = rp_range()->label(); $rate = Reports::members(rp_range(), $f['a'])[$f['a']]['tasks']['rate'];
    [$n, $t] = $say('performance'); assert_eq(['performance', $lb], [$n['subject'], $n['span']]); assert_true(str_contains($t, 'left you a note about your performance | '.$lb));
    [$n, $t] = $say('stat:finished-on-time', 'members/'.$f['a']); assert_eq('Finished on time: '.$rate.'%', $n['label']); assert_true(str_contains($t, 'about "Finished on time: '.$rate.'%"') && !preg_match('/secret|appreciation/i', $t), 'the number comes from the server, the text stays inside');
    [$n, $t] = $say('stat:overdue-now', 'projects/'.$f['late']); assert_eq(['Overdue now: 1 (Report late project)', $f['late'], $f['client']], [$n['label'], (int) $n['project_id'], (int) $n['client_id']]);
    [$n, $t] = $say('project:'.$f['late']); assert_true(str_contains($t, 'about project Report late project')); [$n, $t] = $say('client:'.$f['client']); assert_true(str_contains($t, 'about client Delta Reports Ltd'));
    [$n, $t] = $say('task:'.$task); assert_true(str_contains($t, 'about task "RP finished late"')); [$n, $t] = $say('meeting:'.$met); assert_true(str_contains($t, 'about meeting "RP kickoff"'));
    foreach (['projects/'.$f['late'], 'clients/'.$f['client']] as $x) { $b = http('GET', '/reports/'.$x)->body(); assert_true(str_contains($b, 'to Arun Builder') && str_contains($b, 'RP secret text'), $x.' lists its notes'); }
    $c = (int) DB::value('SELECT COUNT(*) FROM report_notes'); foreach (['task:999999', 'stat:nothing', 'salary:1', 'meeting:'.$task.'9999', 'project:x'] as $x) { rp_note($f['a'], ['about' => $x, 'on' => 'members/'.$f['a']]); } rp_note($f['a'], ['about' => 'stat:overdue-now', 'on' => '../x']); assert_eq($c, (int) DB::value('SELECT COUNT(*) FROM report_notes')); $_SESSION['_flash'] = [];
    act_as($f['a']); $b = http('GET', '/reports/my-notes')->body(); foreach (['RP kickoff', 'Finished on time: '.$rate.'%', '/projects/'.$f['late'].'"', '/tasks/'.$task.'"', 'Delta Reports Ltd'] as $s) { assert_true(str_contains($b, $s), $s); } assert_true(!str_contains($b, '/clients/'.$f['client'].'"'), 'a client they may not open is named, not linked');
    $b = http('GET', '/notifications')->body(); assert_true(str_contains($b, 'notif unread') && str_contains($b, 'about client Delta Reports Ltd'));
    act_as($GLOBALS['ADMIN_ID']); DB::delete('report_notes', 'user_id=?', [$f['a']]); DB::delete('notifications', 'user_id=?', [$f['a']]); DB::delete('client_activities', 'id=?', [$met]); },

  'several roles: HR with the manager role as an extra one is a project manager and a team member' => function () {
    rp_fx(); act_as($GLOBALS['ADMIN_ID']); $role = static fn (string $s): int => (int) DB::value('SELECT id FROM roles WHERE slug=?', [$s]); $now = date('Y-m-d H:i:s');
    $both = make_user('hr', 'both@reports.test', ['name' => 'Hana Both']); $hr = make_user('hr', 'lead@reports.test', ['name' => 'Hugo Lead']);
    assert_true(!isset(Reports::managers(rp_range())[$both]) && !Reports::isManager($both), 'HR alone is no project manager');
    Gate::setExtraRoles($both, $role('hr'), [$role('manager')]);
    $m = Reports::managers(rp_range()); assert_true(isset($m[$both]) && !isset($m[$hr])); assert_eq(['HR, Manager', 'ok'], [$m[$both]['role'], $m[$both]['health'][0]]);
    assert_true(isset(Reports::members(rp_range())[$both]) && Reports::detail('members', $both, rp_range())['also'] === 'managers', 'listed in both tabs, each page links to the other');
    foreach (['managers', 'members'] as $t) { $r = http('GET', '/reports/'.$t.'/'.$both.rp_q()); assert_eq(200, $r->status()); assert_true(str_contains($r->body(), $t === 'managers' ? 'Own performance' : 'As a manager') && str_contains($r->body(), 'HR, Manager')); }
    $p = DB::insert('projects', ['name' => 'RP led by HR', 'status' => 'active', 'manager_id' => $hr, 'created_at' => $now, 'updated_at' => $now]);
    assert_true(isset(Reports::managers(rp_range())[$hr]), 'managing a project is enough, whatever the role'); DB::delete('projects', 'id=?', [$p]);
    /* reports.view through an extra role opens the reports */
    $w = make_user('employee', 'extra@reports.test'); act_as($w); assert_eq(403, http('GET', '/reports')->status());
    $x = DB::insert('roles', ['slug' => 'rp_extra', 'name' => 'Extra', 'created_at' => $now]); DB::insert('role_permissions', ['role_id' => $x, 'permission' => 'reports.view']); Gate::setExtraRoles($w, $role('employee'), [$x]);
    act_as($w); assert_eq(200, http('GET', '/reports')->status()); },

  'team members, projects and clients: counts of the period' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']); $p = rp_range(); $m = Reports::members($p);
    assert_eq([3, 1, 7200, 2], [$m[$f['a']]['tasks']['done'], $m[$f['a']]['tasks']['overdue'], $m[$f['a']]['hours'], $m[$f['a']]['project_n']], 'project tasks and to-dos together');
    assert_eq($m[$f['a']]['tasks'], Reports::members($p, $f['a'])[$f['a']]['tasks']);
    $x = Reports::projects($p); $l = $x[$f['late']];
    assert_eq(['risk', 2, 1, 1, 9000], [$l['health'][0], $l['by_status']['done'], $l['by_status']['todo'], $l['ms_late'], $l['hours']['cur']]);
    assert_true(!in_array('Report finished project', array_column($x, 'name'), true) && in_array('Report finished project', array_column(Reports::projects($p, ['show' => 'completed']), 'name'), true));
    $c = Reports::clients($p)[$f['client']];
    assert_eq([3, 1, 3, 1], [$c['projects']['active'], $c['projects']['overdue'], $c['tasks']['done'], $c['logs']['cur']]); assert_true($c['last_contact'] !== null);
    $t = Reports::totals('managers', $p, Reports::managers($p)); assert_true($t['tasks']['done'] >= 3 && $t['n'] >= 2);
    foreach (['managers', 'members', 'projects', 'clients'] as $k) { $s = Reports::totals($k, $p, Reports::rows($k, $p)); $g = Metrics::trend($p, Reports::scope($k)); assert_eq($s['tasks']['done'], (int) array_sum($g['tasks']), $k.': chart and tile agree'); }
    $old = Period::make(['p' => 'custom', 'from' => '2020-01-01', 'to' => '2020-01-10']);
    assert_eq([0, 0], [Reports::members($old, $f['a'])[$f['a']]['tasks']['done'], Reports::members($old, $f['a'])[$f['a']]['hours']], 'another period'); },

  'downloads: spreadsheet columns match the lines, PDF for every tab and page' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']); $p = rp_range();
    foreach (['managers', 'members', 'projects', 'clients'] as $t) {
      [$h, $rows] = Download::table($t, Reports::rows($t, $p)); assert_true($rows !== [] && count($rows[0]) === count($h), $t); assert_true(!preg_match('/salary|budget|amount|invoice|note/i', implode(' ', $h)), 'no money or notes');
      $r = http('GET', '/reports/'.$t.'/pdf'.rp_q()); assert_eq(200, $r->status()); assert_true(str_starts_with($r->body(), '%PDF-'), $t.' PDF'); }
    foreach (['managers/'.$f['pm'], 'members/'.$f['a'], 'projects/'.$f['late'], 'clients/'.$f['client']] as $x) { $r = http('GET', '/reports/'.$x.'/pdf'.rp_q()); assert_eq(200, $r->status(), $x); assert_true(str_starts_with($r->body(), '%PDF-'), $x); }
    assert_true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action='reports.report.export'") >= 8, 'downloads are logged'); },

  'notes: neutral notification, own page, read once, one reply, taken back while unread' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']);
    $id = rp_note($f['a'], ['about' => 'project:'.$f['late']]); $n = DB::find('report_notes', $id);
    assert_eq(['complaint', 'RP secret text', $f['late'], null], [$n['type'], $n['body'], (int) $n['project_id'], $n['read_at']]);
    $x = DB::first('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 1', [$f['a']]);
    assert_eq('/reports/my-notes?note='.$id, $x['url']); assert_true(!preg_match('/secret|complaint/i', $x['title'].$x['body']) && str_contains($x['title'], 'left you a note'));
    assert_true(!str_contains((string) json_encode(DB::all("SELECT meta FROM audit_logs WHERE action LIKE 'reports.note.%'")), 'secret'), 'the activity log keeps no text');
    assert_true(str_contains(http('GET', '/reports/members/'.$f['a'])->body(), 'Not read yet'));
    act_as($f['b']);
    assert_true(!str_contains(http('GET', '/reports/my-notes')->body(), 'RP secret text')); assert_eq(404, http('POST', '/reports/my-notes/'.$id.'/read')->status()); assert_eq(404, http('POST', '/reports/my-notes/'.$id.'/reply', ['reply' => 'x'])->status());
    act_as($f['a']);
    $dash = http('GET', '/')->body(); assert_true(str_contains($dash, 'You have a new note') && !str_contains($dash, 'RP secret text'), 'dashboard card without the text');
    assert_true(str_contains(http('GET', '/reports/my-notes?note='.$id)->body(), 'RP secret text'));
    http('POST', '/reports/my-notes/'.$id.'/read'); assert_true(DB::find('report_notes', $id)['read_at'] !== null); assert_eq(null, DB::value('SELECT 1 FROM notifications WHERE user_id=? AND url=? AND read_at IS NULL', [$f['a'], $x['url']]));
    http('POST', '/reports/my-notes/'.$id.'/reply', ['reply' => 'RP my answer']); http('POST', '/reports/my-notes/'.$id.'/reply', ['reply' => 'RP second']);
    assert_eq('RP my answer', DB::find('report_notes', $id)['reply'], 'only one reply');
    assert_true(!str_contains(http('GET', '/')->body(), 'You have a new note'), 'card gone once read');
    act_as($GLOBALS['ADMIN_ID']);
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND title LIKE '%replied to your note about project Report late project'", [$GLOBALS['ADMIN_ID']])); assert_true(str_contains(http('GET', '/reports/members/'.$f['a'])->body(), 'RP my answer'));
    http('POST', '/reports/notes/'.$id.'/delete'); assert_true((bool) DB::find('report_notes', $id), 'a read note stays');
    $new = rp_note($f['b'], ['type' => 'idea']); http('POST', '/reports/notes/'.$new.'/delete'); assert_eq(null, DB::find('report_notes', $new)); assert_eq(null, DB::value('SELECT 1 FROM notifications WHERE url=?', ['/reports/my-notes?note='.$new]));
    $c = (int) DB::value('SELECT COUNT(*) FROM report_notes'); rp_note($GLOBALS['ADMIN_ID']); rp_note($f['b'], ['type' => 'salary']); rp_note($f['b'], ['body' => '']); rp_note($f['b'], ['about' => 'project:999999']);
    assert_eq($c, (int) DB::value('SELECT COUNT(*) FROM report_notes'), 'not to yourself, not without text, kind or a real subject'); $_SESSION['_flash'] = []; },

  'feature switches: parts and tabs disappear with their feature' => function () {
    $f = rp_fx(); act_as($GLOBALS['ADMIN_ID']);
    $off = static function (array $keys, callable $fn): void { foreach ($keys as $k) { Features::set('feature:'.$k, false); } Gate::flush(); try { $fn(); } finally { foreach ($keys as $k) { Features::set('feature:'.$k, true); } Gate::flush(); } };
    $pages = static function (array $tabs): void { foreach ($tabs as $t) { assert_eq(200, http('GET', '/reports/'.$t.rp_q())->status(), $t); assert_eq(200, http('GET', '/reports/'.$t.'/pdf'.rp_q())->status(), $t.' pdf'); assert_true(count(Download::table($t, Reports::rows($t, rp_range()))[0]) > 3); } };
    $off(['attendance'], function () use ($pages, $f) { $pages(['managers', 'members', 'projects', 'clients']); assert_true(!isset(Reports::members(rp_range())[$f['a']]['hours']) && !str_contains(http('GET', '/reports/members')->body(), 'Hours')); });
    $off(['projects'], function () use ($pages, $f) { assert_eq(['managers', 'members', 'clients'], array_keys(Reports::tabs())); $pages(['managers', 'members', 'clients']); assert_eq(404, http('GET', '/reports/projects')->status()); assert_eq(200, http('GET', '/reports/clients/'.$f['client'])->status()); });
    $off(['clients', 'meetings', 'leave', 'work_reports', 'todos'], function () use ($pages, $f) { $pages(['managers', 'members', 'projects']); assert_eq(false, isset(Reports::managers(rp_range())[$f['cm']]['clients'])); assert_eq(200, http('GET', '/reports/managers/'.$f['pm'])->status()); });
    $off(['company_reports'], function () use ($f) { assert_true(http('GET', '/reports')->status() >= 403); act_as($f['a']); assert_true(http('GET', '/reports/my-notes')->status() >= 403 && !str_contains(http('GET', '/')->body(), '/reports/my-notes')); });
    act_as($GLOBALS['ADMIN_ID']); assert_eq(200, http('GET', '/reports')->status()); }];
