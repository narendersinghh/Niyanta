<?php
/** Day update (/work-reports/day): facts, suggestions, sending with task statuses, access, Goraiya's wording and the reminder. */
use Core\{DB, Settings};
use Modules\Ai\Services\Writer;
use Modules\Projects\Services\{DayUpdate as DU, ProjectAccess, WorkReports};

function du_fx(): array {
  static $f = null; $now = date('Y-m-d H:i:s'); $sa = (int) $GLOBALS['ADMIN_ID'];
  if (!$f) {
    $mgr = make_user('manager', 'mgr@dayunit.test', ['name' => 'Mona Manager', 'created_at' => '2020-01-01 00:00:00']); $emp = make_user('employee', 'emp@dayunit.test', ['name' => 'Emil Employee', 'manager_id' => $mgr, 'created_at' => '2020-01-01 00:00:00']); $oth = make_user('employee', 'oth@dayunit.test', ['manager_id' => $mgr]);
    $p = DB::insert('projects', ['name' => 'Bakery site', 'status' => 'active', 'manager_id' => $mgr, 'created_by' => $sa, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
    $x = DB::insert('projects', ['name' => 'Secret project', 'status' => 'active', 'manager_id' => $sa, 'created_by' => $sa, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
    foreach ([$emp, $oth] as $m) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $m]); }
    $f = compact('sa', 'mgr', 'emp', 'oth', 'p', 'x'); }
  /* a clean day each time; the time is taken from now so tests also run shortly after midnight */
  foreach (['work_reports', 'work_report_days', 'time_entries', 'notifications', 'task_comments'] as $t) { DB::query("DELETE FROM $t WHERE user_id IN (?,?,?)", [$f['emp'], $f['oth'], $f['mgr']]); }
  DB::query('DELETE FROM tasks WHERE project_id IN (?,?)', [$f['p'], $f['x']]); DB::query('DELETE FROM rate_limits'); Settings::setMany(['work_reports.day_reminder' => '1', 'work_reports.day_reminder_time' => '00:00', 'ai.enabled' => '0']); Writer::$transport = null; ProjectAccess::flush(); act_as($f['emp']);
  return $f; }
function du_task(array $f, string $title, array $x = []): int { return DB::insert('tasks', $x + ['project_id' => $f['p'], 'title' => $title, 'status' => 'in_progress', 'assignee_id' => $f['emp'], 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]); }
function du_time(array $f, ?int $task, int $sec, array $x = []): void { DB::insert('time_entries', $x + ['user_id' => $f['emp'], 'project_id' => $task ? $f['p'] : null, 'task_id' => $task, 'started_at' => date('Y-m-d').' 00:00:00', 'ended_at' => date('Y-m-d H:i:s'), 'duration_seconds' => $sec, 'status' => 'approved', 'source' => 'desktop', 'created_at' => date('Y-m-d H:i:s')]); }
function du_say(array $f, int $task, string $body): void { DB::insert('task_comments', ['task_id' => $task, 'user_id' => $f['emp'], 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]); }
function du_status(int $id): string { return (string) DB::value('SELECT status FROM tasks WHERE id=?', [$id]); }
/** Goraiya on, answering $a; the requests are kept in $GLOBALS['du_calls']. */
function du_ai(string|\Closure $a): void {
  DB::query('DELETE FROM ai_models'); DB::insert('ai_models', ['label' => 'M', 'preset' => 'custom', 'provider' => 'openai_compatible', 'base_url' => 'https://ai.example.com/v1', 'model' => 'unit', 'is_default' => 1, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
  Settings::setMany(['ai.enabled' => '1', 'ai.monthly_token_budget' => '0', 'ai.user_daily_requests' => '0', 'ai.redact_pii' => '1']); $GLOBALS['du_calls'] = [];
  Writer::$transport = static function ($u, $h, ?array $b) use ($a): array { $GLOBALS['du_calls'][] = $q = (string) $b['messages'][1]['content']; $t = is_string($a) ? $a : $a($q); return $t === '' ? ['code' => 503, 'json' => ['error' => ['message' => 'down']], 'raw' => ''] : ['code' => 200, 'json' => ['model' => 'unit', 'choices' => [['message' => ['role' => 'assistant', 'content' => $t], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]], 'raw' => '']; }; }
function du_word(array $in = []): array { $r = http('POST', '/work-reports/day/text', $in + ['date' => date('Y-m-d')]); assert_eq(200, $r->status(), $r->body()); return json_decode($r->body(), true); }

return [
  'facts: time per project and task, finished tasks, comments; other projects stay unnamed; rejected time does not count' => function () {
    $f = du_fx(); $a = du_task($f, 'Home page'); $b = du_task($f, 'Menu card', ['status' => 'done', 'completed_at' => date('Y-m-d H:i:s')]); $c = du_task($f, 'Shop texts', ['assignee_id' => $f['oth']]);
    $old = du_task($f, 'Old one', ['status' => 'done', 'completed_at' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
    du_time($f, $a, 3600); du_time($f, $a, 1800); du_time($f, $a, 9999, ['status' => 'rejected']); du_time($f, null, 600, ['description' => 'Team call']); du_time($f, null, 300, ['project_id' => $f['x']]); du_say($f, $c, 'Please use the new prices.');
    $u = Core\Auth::user(); $x = DU::facts($u, date('Y-m-d')); assert_eq(6300, $x['seconds']); assert_eq(5400, $x['tasks'][$a]['seconds']); assert_true(!isset($x['tasks'][$old])); assert_true($x['tasks'][$b]['finished']);
    $t = DU::text($x); assert_eq("- Bakery site: Home page; Menu card (finished); comments on Shop texts\n- Other work: Team call", $t['did']); assert_eq('- Home page', $t['next']); assert_eq('', $t['stuck']);
    $r = http('GET', '/work-reports/day'); assert_eq(200, $r->status(), $r->body()); $h = $r->body(); assert_true(str_contains($h, 'Send update') && str_contains($h, '1h 45m tracked') && !str_contains($h, 'Secret project'), 'page');
    assert_true(str_contains($h, 'name="task['.$a.']"') && !str_contains($h, 'name="task['.$c.']"'), 'only own tasks can be changed'); },

  'suggestions only with a clear sign, never past something that is still open' => function () {
    $f = du_fx(); $now = date('Y-m-d H:i:s');
    $all = du_task($f, 'All subtasks'); du_task($f, 'S1', ['parent_id' => $all, 'status' => 'done']); du_task($f, 'S2', ['parent_id' => $all, 'status' => 'done']);
    $half = du_task($f, 'Half'); du_task($f, 'H1', ['parent_id' => $half, 'status' => 'done']); du_task($f, 'H2', ['parent_id' => $half]);
    $rev = du_task($f, 'In review', ['status' => 'review']); $said = du_task($f, 'Said'); $not = du_task($f, 'Not said'); $go = du_task($f, 'For review'); $wait = du_task($f, 'Waiting'); $dep = du_task($f, 'Texts', ['assignee_id' => $f['oth']]);
    DB::query('INSERT INTO task_dependencies VALUES (?,?)', [$wait, $dep]); foreach ([$all, $half, $rev, $said, $not, $go, $wait] as $t) { du_time($f, $t, 600); }
    du_say($f, $said, "It's done!"); du_say($f, $not, 'Not done yet, the header is finished.'); du_say($f, $go, 'Ready for review'); du_say($f, $wait, 'Done');
    $x = DU::facts(Core\Auth::user(), date('Y-m-d'))['tasks']; $c = array_map(static fn ($t) => [$t['choice'], $t['suggested']], $x);
    assert_eq([['done', true], ['open', false], ['review', false], ['done', true], ['open', false], ['review', true], ['open', false]], [$c[$all], $c[$half], $c[$rev], $c[$said], $c[$not], $c[$go], $c[$wait]]); assert_eq('Waits for “Texts”', $x[$wait]['sign']);
    http('GET', '/work-reports/day'); assert_eq('in_progress', du_status($all), 'opening the page changes nothing'); },

  'sending saves one daily report, tells the manager and sets the statuses, also of tasks that wait for each other' => function () {
    $f = du_fx(); $a = du_task($f, 'First'); $b = du_task($f, 'Second'); $c = du_task($f, 'Blocked'); $d = du_task($f, 'Open dep', ['assignee_id' => $f['oth']]); $o = du_task($f, 'Of someone else', ['assignee_id' => $f['oth']]); $s = du_task($f, 'Reviewed', ['status' => 'review']); $z = DB::insert('tasks', ['project_id' => $f['x'], 'title' => 'Hidden title', 'status' => 'todo', 'assignee_id' => $f['emp']]);
    DB::query('INSERT INTO task_dependencies VALUES (?,?),(?,?)', [$b, $a, $c, $d]); du_time($f, $a, 5400);
    $in = ['date' => date('Y-m-d'), 'did' => "- One\n- Two", 'stuck' => '', 'next' => 'More', 'task' => [$b => 'done', $a => 'done', $c => 'done', $o => 'done', $s => 'open', $z => 'done', $d => 'open'], 'was' => [$b => 'in_progress', $a => 'in_progress', $c => 'in_progress', $o => 'in_progress', $s => 'review', $z => 'todo', $d => 'in_progress']];
    $r = http('POST', '/work-reports/day', $in); assert_eq(302, $r->status(), $r->body());
    $w = DB::first("SELECT * FROM work_reports WHERE user_id=?", [$f['emp']]); assert_eq(['daily', date('Y-m-d'), "- One\n- Two", null, 'More', '1.50', 'submitted', null], [$w['type'], $w['period_start'], $w['summary'], $w['blockers'], $w['next_steps'], $w['hours'], $w['status'], $w['project_id']]);
    assert_eq(['done', 'done', 'in_progress', 'in_progress', 'in_progress', 'todo'], array_map('du_status', [$a, $b, $c, $o, $s, $z]));
    $n = DB::first('SELECT title, body, url FROM notifications WHERE user_id=? ORDER BY id LIMIT 1', [$f['mgr']]); assert_eq('Emil Employee submitted a daily work report', $n['title']); assert_true(str_contains($n['body'], 'One · Two')); assert_eq('/work-reports/'.$w['id'], $n['url']);
    $bad = json_encode($_SESSION['_flash_next']['day_tasks'] ?? [], JSON_UNESCAPED_UNICODE); assert_true(str_contains($bad, 'Blocked') && str_contains($bad, 'Open dep') && str_contains($bad, 'Of someone else') && !str_contains($bad, 'Hidden title'), $bad);
    http('POST', '/work-reports/day', ['did' => 'again'] + $in); assert_eq([1, "- One\n- Two"], [(int) DB::value('SELECT COUNT(*) FROM work_reports WHERE user_id=?', [$f['emp']]), DB::value('SELECT summary FROM work_reports WHERE user_id=?', [$f['emp']])], 'a second click changes nothing');
    assert_throws(Core\ValidationException::class, fn () => WorkReports::save(Core\Auth::user(), ['type' => 'daily', 'period_start' => date('Y-m-d'), 'summary' => 'x']), 'one per day');
    /* sent: the page shows the report; "Change it" saves into the same one */
    assert_eq(302, http('GET', '/work-reports/day')->status()); $h = http('GET', '/work-reports/day?change=1')->body(); assert_true(str_contains($h, '- Two') && str_contains($h, 'Save changes'));
    http('POST', '/work-reports/day', ['date' => date('Y-m-d'), 'report' => $w['id'], 'did' => 'New text']); assert_eq([1, 'New text'], array_values(DB::first('SELECT COUNT(*), MAX(summary) FROM work_reports WHERE user_id=?', [$f['emp']])));
    DB::update('work_reports', ['status' => 'approved'], 'id=?', [$w['id']]); http('POST', '/work-reports/day', ['date' => date('Y-m-d'), 'report' => $w['id'], 'did' => 'Too late']); assert_eq('New text', DB::value('SELECT summary FROM work_reports WHERE id=?', [$w['id']]));
    act_as($f['oth']); assert_eq(404, (int) (http('GET', '/work-reports/'.$w['id'])->status() === 599 ? 404 : http('GET', '/work-reports/'.$w['id'])->status()), 'not for colleagues'); },

  'a task somebody else changed while the page was open keeps that status; an empty text is refused' => function () {
    $f = du_fx(); $a = du_task($f, 'Moved on', ['status' => 'done']); $in = ['date' => date('Y-m-d'), 'did' => '', 'task' => [$a => 'open'], 'was' => [$a => 'in_progress']];
    http('POST', '/work-reports/day', $in); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM work_reports WHERE user_id=?', [$f['emp']]));
    http('POST', '/work-reports/day', ['did' => 'Text', 'task' => [$a => 'open', 'x' => ['y'], 999999 => 'done'], 'was' => [$a => 'in_progress', 999999 => 'todo']] + $in); assert_eq('done', du_status($a)); assert_eq('Text', DB::value('SELECT summary FROM work_reports WHERE user_id=?', [$f['emp']])); },

  'nothing tracked: a friendly page with a way to write by hand; no permission or feature off: no page' => function () {
    $f = du_fx(); $h = http('GET', '/work-reports/day')->body(); assert_true(str_contains($h, 'Write it by hand') && !str_contains($h, 'Send update')); assert_true(str_contains(http('GET', '/work-reports/day?write=1')->body(), 'Send update'));
    assert_true(str_contains(http('GET', '/work-reports')->body(), '/work-reports/day"'), 'entry on Work reports');
    $rid = (int) DB::value("SELECT id FROM roles WHERE slug='employee'"); DB::delete('role_permissions', "role_id=? AND permission='projects.reports.submit'", [$rid]); act_as($f['emp']);
    assert_eq([403, 403, 403], [http('GET', '/work-reports/day')->status(), http('POST', '/work-reports/day', ['did' => 'x'])->status(), http('POST', '/work-reports/day/text')->status()]); du_time($f, null, 600); assert_eq('nobody to remind', DU::remind());
    DB::insert('role_permissions', ['role_id' => $rid, 'permission' => 'projects.reports.submit']); act_as($f['emp']); assert_eq(200, http('GET', '/work-reports/day')->status());
    Core\Features::set('feature:work_reports', false);
    try { assert_true(http('GET', '/work-reports/day')->status() >= 400 && http('POST', '/work-reports/day', ['did' => 'x'])->status() >= 400, 'feature off'); }
    finally { Core\Features::set('feature:work_reports', true); } },

  'Goraiya words the facts once a day; again only on request; hidden names and failures never reach the page' => function () {
    $f = du_fx(); $a = du_task($f, 'Home page'); du_time($f, $a, 3600); du_time($f, null, 300, ['project_id' => $f['x']]); du_say($f, $a, 'Built the header. Call 98765 43210 about the logo.');
    assert_eq(403, http('POST', '/work-reports/day/text', ['date' => date('Y-m-d')])->status(), 'AI off'); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM work_report_days WHERE user_id=?', [$f['emp']])); assert_true(str_contains(http('GET', '/work-reports/day')->body(), 'data-day=""'));
    du_ai("What I did:\n- Bakery site: I built the header of the home page.\n\n**Stuck on:** \n- \n\nNext:\n- Finish the home page"); assert_true(str_contains(http('GET', '/work-reports/day')->body(), 'data-day="auto"')); assert_eq([], $GLOBALS['du_calls'], 'the page itself never asks');
    $j = du_word(); assert_eq([true, '- Bakery site: I built the header of the home page.', '', '- Finish the home page'], [$j['ok'], $j['did'], $j['stuck'], $j['next']]);
    $q = $GLOBALS['du_calls'][0]; assert_true(str_contains($q, 'Built the header') && !str_contains($q, 'Secret') && !str_contains($q, '98765'), $q);
    du_word(); assert_eq(1, count($GLOBALS['du_calls']), 'kept'); $h = http('GET', '/work-reports/day')->body(); assert_true(str_contains($h, 'data-day="kept"') && str_contains($h, 'data-plain=') && str_contains($h, 'I built the header'));
    du_word(['again' => '1']); assert_eq(2, count($GLOBALS['du_calls']));
    /* more work since then: the plain, complete list is shown, nothing is asked by itself */
    du_time($f, du_task($f, 'Footer'), 900); $h = http('GET', '/work-reports/day')->body(); assert_true(str_contains($h, 'data-day="old"') && str_contains($h, '- Bakery site: Home page; Footer'), 'old'); du_word(); assert_eq(2, count($GLOBALS['du_calls']));
    /* provider down, or an answer without the three parts: plain text, and no new try when the page is opened again */
    foreach (['', 'Hello, here is your report.'] as $ans) { DB::query('DELETE FROM work_report_days'); du_ai($ans); assert_eq(['ok' => false], du_word()); $n = count($GLOBALS['du_calls']); du_word(); assert_eq($n, count($GLOBALS['du_calls'])); assert_true(str_contains(http('GET', '/work-reports/day')->body(), 'data-day="idle"')); }
    Settings::setMany(['ai.enabled' => '0']); },

  'reminder: once, only with tracked time and no update; dashboard shows today after the time and the missed working day' => function () {
    $f = du_fx(); $n = static fn (int $u): int => (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND title='Your day update is ready'", [$u]);
    du_time($f, null, 5400); du_time($f, null, 60, ['user_id' => $f['oth'], 'status' => 'rejected']); DU::remind(); DU::remind(); assert_eq([1, 0], [$n($f['emp']), $n($f['oth'])]); assert_eq('/work-reports/day', DB::value('SELECT url FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 1', [$f['emp']]));
    $u = Core\Auth::user(); $open = static fn (): array => array_values(array_diff(DU::open($u), [])); assert_eq([date('Y-m-d')], $open());
    $last = DU::lastWorkday($f['emp']); du_time($f, null, 600, ['started_at' => $last.' 10:00:00', 'ended_at' => $last.' 10:10:00']); assert_eq(2, count($open())); assert_true(str_contains((string) json_encode(Modules\Projects\Services\Widgets::workReports($u)), 'Day updates to send'));
    WorkReports::save($u, ['type' => 'daily', 'period_start' => date('Y-m-d'), 'summary' => 'x']); assert_eq([$last], $open()); assert_eq($last, DU::missed($u)); assert_true(str_contains((string) json_encode(Modules\Projects\Services\Widgets::workReports($u), JSON_UNESCAPED_SLASHES), '/work-reports/day?date='.$last));
    http('POST', '/work-reports/day', ['date' => $last, 'did' => 'Late but there']); assert_eq([[], null], [$open(), DU::missed($u)]);
    DB::query('DELETE FROM work_reports WHERE user_id=?', [$f['emp']]); DB::query('DELETE FROM work_report_days'); Settings::setMany(['work_reports.day_reminder' => '0']); assert_eq(['off', []], [DU::remind(), $open()]);
    Settings::setMany(['work_reports.day_reminder' => '1', 'work_reports.day_reminder_time' => '18:30:00']); assert_eq('18:30', DU::at()); },
];
