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
    assert_true(str_contains((string) http('GET', '/time/daily?date='.$d)->body(), 'Awaiting approval'), 'the owner sees it waiting');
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
];
