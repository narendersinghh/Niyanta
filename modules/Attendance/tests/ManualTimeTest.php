<?php
use Core\{DB, Settings};
use Modules\Attendance\Services\{ManualTime, Timesheets, TimeService};

/** Monthly limit on manual time: over it, entries wait for a project manager, reviewer, HR or super admin. */
function mt_fixture(): array {
  static $f = null;
  if ($f) { return $f; }
  $hr = make_user('hr', 'hr@mtunit.test', ['name' => 'Zz Manual HR']); $mgr = make_user('manager', 'mgr@mtunit.test', ['name' => 'Zz Manual Mgr']);
  $emp = make_user('employee', 'emp@mtunit.test', ['manager_id' => $mgr, 'name' => 'Zz Manual Emp']);
  $pm = make_user('employee', 'pm@mtunit.test', ['name' => 'Zz Manual PM']); $other = make_user('employee', 'oth@mtunit.test', ['name' => 'Zz Manual Other']);
  $pid = DB::insert('projects', ['name' => 'Zz Manual Project', 'status' => 'active', 'manager_id' => $pm, 'created_at' => date('Y-m-d H:i:s')]);
  DB::insert('project_members', ['project_id' => $pid, 'user_id' => $emp]);
  return $f = compact('hr', 'mgr', 'emp', 'pm', 'other', 'pid'); }
function mt_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }
function mt_add(string $d, string $from, string $to, ?int $pid = null): array {
  http('POST', '/time/entries', ['date' => $d, 'start_time' => $from, 'end_time' => $to, 'project_id' => $pid, 'billable' => 1]);
  return DB::first('SELECT * FROM time_entries WHERE user_id=? AND started_at=?', [\Core\Auth::id(), "$d $from:00"]) ?? []; }

return [
  'manual time: within the monthly limit it is approved, over it the entry waits and is not counted' => function () {
    ['emp' => $emp, 'mgr' => $mgr, 'hr' => $hr, 'pm' => $pm, 'other' => $other, 'pid' => $pid] = mt_fixture();
    Settings::set('attendance.manual_limit_hours', '2');
    $d = date('Y-m-d', strtotime('-1 day'));
    act_as($emp);
    $a = mt_add($d, '09:00', '10:30');
    assert_eq('approved', $a['status'] ?? null, '1.5 h of 2 h: approved');
    $b = mt_add($d, '11:00', '12:00', $pid);
    assert_eq('pending', $b['status'] ?? null, '2.5 h of 2 h: waits for approval');
    assert_eq(1.5, TimeService::approvedHours($emp, $d, $d), 'pending time is not paid');
    $s = Timesheets::summary($emp, TimeService::weekStart($d));
    assert_eq(3600, $s['pending'], 'week shows the waiting time');
    assert_eq(5400, $s['days'][$d], 'and leaves it out of the day total');
    foreach ([$mgr, $hr, $pm] as $u) { assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND title LIKE 'Manual time to approve%'", [$u]), "approver $u asked"); }
    assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id IN (?,?) AND title LIKE 'Manual time to approve%'", [$emp, $other]), 'not the owner or outsiders');
    $day = (string) http('GET', '/time/daily?date='.$d)->body();
    assert_true(str_contains($day, 'Awaiting approval'), 'the owner sees it waiting');
    assert_true(str_contains($day, 'class="ds-total"><b>'.hours(5400).'<'), 'the day leaves it out of its total too');
    assert_eq(5400, TimeService::secondsForUser($emp, $d, $d), 'and the dashboard');
    $mo = (string) http('GET', '/time/monthly?month='.substr($d, 0, 7))->body();
    assert_true(str_contains($mo, hours(5400)) && !str_contains($mo, hours(9000)), 'and the month');
    assert_true(ManualTime::canDecide(mt_user($pm), $b) && ManualTime::canDecide(mt_user($mgr), $b) && ManualTime::canDecide(mt_user($hr), $b), 'PM, reviewer and HR may decide');
    assert_true(!ManualTime::canDecide(mt_user($emp), $b) && !ManualTime::canDecide(mt_user($other), $b), 'never the owner or an outsider');
    assert_eq(1, ManualTime::count(mt_user($pm)), 'PM badge');
    assert_eq(0, ManualTime::count(mt_user($other)));
    act_as($other);
    http('POST', '/time/entries/'.$b['id'].'/decide', ['decision' => 'approved']);
    assert_eq('pending', DB::value('SELECT status FROM time_entries WHERE id=?', [$b['id']]), 'an outsider cannot approve');
    act_as($pm);
    assert_true(str_contains((string) http('GET', '/time/approvals')->body(), 'Zz Manual Emp'), 'the PM sees it on Approvals');
    http('POST', '/time/entries/'.$b['id'].'/decide', ['decision' => 'rejected', 'note' => '']);
    assert_eq('pending', DB::value('SELECT status FROM time_entries WHERE id=?', [$b['id']]), 'rejecting needs a reason');
    http('POST', '/time/entries/'.$b['id'].'/decide', ['decision' => 'approved']);
    assert_eq('approved', DB::value('SELECT status FROM time_entries WHERE id=?', [$b['id']]), 'approved by the PM');
    assert_eq(2.5, TimeService::approvedHours($emp, $d, $d), 'now counted');
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND title='Manual time approved'", [$emp]), 'owner told');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='time.manual_approve' AND entity_id=?", [$b['id']]), 'audited');
    act_as($emp);
    $c = mt_add($d, '13:00', '13:30');
    assert_eq('pending', $c['status'] ?? null, 'still over the limit');
    act_as($hr);
    http('POST', '/time/entries/'.$c['id'].'/decide', ['decision' => 'rejected', 'note' => 'Not agreed']);
    assert_eq('rejected', DB::value('SELECT status FROM time_entries WHERE id=?', [$c['id']]), 'HR rejects with a reason');
    act_as($hr);
    http('POST', '/time/entries', ['date' => $d, 'start_time' => '15:00', 'end_time' => '16:00', 'billable' => 1, 'user_id' => $emp]);
    assert_eq('approved', DB::value('SELECT status FROM time_entries WHERE user_id=? AND started_at=?', [$emp, "$d 15:00:00"]), 'time HR adds for someone is approved at once');
    Settings::set('attendance.manual_limit_hours', '0');
    act_as($emp);
    assert_eq('approved', mt_add($d, '17:00', '18:00')['status'] ?? null, 'no limit: approved'); },

  'manual time waiting for approval: rejecting the whole day or the entry keeps the week total in step; the second approver is told it is done' => function () {
    $mgr = make_user('manager', 'mgr2@mtunit.test'); $emp = make_user('employee', 'wait@mtunit.test', ['manager_id' => $mgr]);
    Settings::set('attendance.manual_limit_hours', '1');
    try {
      $d = date('Y-m-d', strtotime('-1 day')); $ws = TimeService::weekStart($d);
      $cache = static fn (): int => (int) DB::value('SELECT total_seconds FROM timesheets WHERE user_id=? AND week_start=?', [$emp, $ws]);
      act_as($emp);
      mt_add($d, '09:00', '10:00'); $b = mt_add($d, '10:00', '11:00'); $c = mt_add($d, '11:00', '12:00');
      assert_eq(['pending', 'pending', 3600], [$b['status'], $c['status'], $cache()], 'waiting time is not in the week');
      \Modules\Attendance\Services\EntryReview::reject(mt_user($mgr), (int) $b['id'], 'Not agreed');
      assert_eq([Timesheets::summary($emp, $ws)['total'], 7200], [$cache(), $cache()], 'rejected entry shows in the week like any rejected time');
      assert_throws(\Core\AlreadyDone::class, fn () => ManualTime::decide(mt_user($mgr), (int) $b['id'], 'approved'), 'second approver');
      \Modules\Attendance\Services\EntryReview::day(mt_user($mgr), $emp, $d, 'rejected', 'Wrong day');
      assert_eq([Timesheets::summary($emp, $ws)['total'], 10800], [$cache(), $cache()], 'whole day rejected'); }
    finally { Settings::set('attendance.manual_limit_hours', '0'); } },

  'editing only the text of a tracked entry keeps its seconds, source, project and finished task; a changed end keeps the start' => function () {
    ['pid' => $pid] = mt_fixture();
    $emp = make_user('employee', 'keep@mtunit.test', ['name' => 'Zz Manual Keep']); $now = date('Y-m-d H:i:s'); $d = date('Y-m-d', strtotime('-1 day'));
    $task = DB::insert('tasks', ['project_id' => $pid, 'title' => 'Zz finished task', 'status' => 'done', 'created_at' => $now]);
    $add = static fn (string $a, string $b, int $secs, int $idle) => DB::insert('time_entries', ['user_id' => $emp, 'project_id' => $pid, 'task_id' => $task, 'started_at' => "$d $a", 'ended_at' => "$d $b", 'duration_seconds' => $secs, 'idle_seconds' => $idle, 'discarded_seconds' => $idle, 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'billable' => 1, 'created_at' => $now]);
    $add('09:00:05', '10:15:41', 4536, 0); $id = $add('10:15:41', '11:30:20', 3879, 600);
    act_as($emp);
    http('POST', '/time/entries/'.$id, ['date' => $d, 'start_time' => '10:15', 'end_time' => '11:30', 'project_id' => $pid, 'task_id' => $task, 'description' => 'Wrote the report', 'billable' => 1]);
    $e = DB::find('time_entries', $id);
    assert_eq(['Wrote the report', 'agent', "$d 10:15:41", "$d 11:30:20", 3879, $pid, $task], [$e['description'], $e['source'], $e['started_at'], $e['ended_at'], (int) $e['duration_seconds'], (int) $e['project_id'], (int) $e['task_id']], 'only the text changed (the person is no longer on the project, the previous entry ends in the same minute)');
    http('POST', '/time/entries/'.$id, ['date' => $d, 'start_time' => '10:15', 'end_time' => '11:00', 'project_id' => $pid, 'task_id' => $task, 'billable' => 1]);
    $e = DB::find('time_entries', $id);
    assert_eq(['manual', "$d 10:15:41", "$d 11:00:00", 2659], [$e['source'], $e['started_at'], $e['ended_at'], (int) $e['duration_seconds']], 'a changed end');
    http('POST', '/time/entries/'.$id, ['date' => $d, 'start_time' => '10:00', 'end_time' => '11:00', 'project_id' => $pid, 'billable' => 1]);
    assert_eq("$d 10:15:41", DB::value('SELECT started_at FROM time_entries WHERE id=?', [$id]), 'overlaps are still refused'); },
  'HR can still correct the time of someone who has left, but not add new time' => function () {
    ['hr' => $hr] = mt_fixture();
    $emp = make_user('employee', 'left@mtunit.test', ['name' => 'Zz Manual Left']); $d = date('Y-m-d', strtotime('-1 day'));
    act_as($emp);
    $e = mt_add($d, '09:00', '10:00');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$emp]);
    act_as($hr);
    http('POST', '/time/entries/'.$e['id'], ['date' => $d, 'start_time' => '09:00', 'end_time' => '09:30', 'billable' => 1]);
    assert_eq(1800, (int) DB::value('SELECT duration_seconds FROM time_entries WHERE id=?', [$e['id']]), 'corrected');
    assert_eq(404, http('POST', '/time/entries', ['date' => $d, 'start_time' => '11:00', 'end_time' => '12:00', 'billable' => 1, 'user_id' => $emp])->status()); },
];
