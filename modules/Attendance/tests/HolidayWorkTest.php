<?php
/** Work on a fixed holiday: a working day for whoever worked, the hours count towards the month (pay, extra and missing hours) and the expected hours stay the same. */
use Core\{DB, Settings};
use Modules\Attendance\Services\{AttendanceService as A, Timesheets, TimeService};
use Modules\Hr\Services\LeaveService;
use Modules\Payroll\Services\PayrollService;

function hw_fx(): array {
  static $f = null; if ($f) { act_as($f['hr']); return $f; }
  $n = static fn (string $x) => ['name' => "$x Holunit", 'joined_on' => '2020-01-01'];
  $f = ['hr' => make_user('hr', 'hr@holunit.test', $n('Hira')), 'rec' => make_user('employee', 'rec@holunit.test', $n('Rex')), 'man' => make_user('employee', 'man@holunit.test', $n('Mona')), 'off' => make_user('employee', 'off@holunit.test', $n('Ola'))];
  $d = date('Y-m-d', strtotime('last wednesday', strtotime('-7 days'))); $f += ['d' => $d, 'other' => date('Y-m-d', strtotime($d.' +1 day')), 'from' => substr($d, 0, 8).'01', 'to' => date('Y-m-t', strtotime($d))];
  DB::insert('holidays', ['holiday_date' => $d, 'name' => 'Holunit Day', 'optional' => 0]); LeaveService::flush(); act_as($f['hr']);
  Settings::set('attendance.hr_time_from', '2099-01'); /* the months before HR time counts on every day */
  return $f; }

return [
  'a record HR adds on a fixed holiday counts as worked time and as a working day; on other days only approved time does' => function () {
    $f = hw_fx(); $exp = PayrollService::expectedHours([$f['rec']], $f['from'], $f['to'])[$f['rec']];
    foreach ([$f['d'], $f['other']] as $day) { http('POST', '/attendance/records', ['user_id' => $f['rec'], 'work_date' => $day, 'clock_in' => '10:00', 'clock_out' => '17:00', 'break_minutes' => 60, 'status' => $day === $f['d'] ? 'holiday' : 'present', 'note' => '']); }
    assert_eq('present', DB::value('SELECT status FROM attendance WHERE user_id=? AND work_date=?', [$f['rec'], $f['d']]), 'Holiday with working hours is a working day');
    $by = PayrollService::approvedHoursByDay([$f['rec'], $f['off']], $f['from'], $f['to']);
    assert_eq([$f['d'] => 6.0], $by[$f['rec']]); assert_eq([], $by[$f['off']]);
    assert_eq(6.0, TimeService::approvedHours($f['rec'], $f['from'], $f['to'])); assert_eq(6.0, TimeService::approvedHoursMany([$f['rec']], $f['from'], $f['to'])[$f['rec']]);
    assert_eq($exp, PayrollService::expectedHours([$f['rec']], $f['from'], $f['to'])[$f['rec']], 'expected hours stay the same');
    assert_eq(6.0, PayrollService::hoursBreakdown([$f['rec']], $f['from'], $f['to'])[$f['rec']]['payable'], 'paid in the month');
    /* tracked time inside the record is not counted twice; rejected time does not come back through the record */
    $e = DB::insert('time_entries', ['user_id' => $f['rec'], 'started_at' => $f['d'].' 10:00:00', 'ended_at' => $f['d'].' 12:00:00', 'duration_seconds' => 7200, 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'created_at' => date('Y-m-d H:i:s')]);
    assert_eq(6.0, PayrollService::approvedHoursByDay([$f['rec']], $f['d'], $f['d'])[$f['rec']][$f['d']]);
    DB::update('time_entries', ['status' => 'rejected'], 'id=?', [$e]); assert_eq(4.0, PayrollService::approvedHoursByDay([$f['rec']], $f['d'], $f['d'])[$f['rec']][$f['d']]); DB::delete('time_entries', 'id=?', [$e]); },

  'time logged by hand on a fixed holiday makes it a working day, removing the time makes it a holiday again' => function () {
    $f = hw_fx(); $u = DB::first('SELECT * FROM users WHERE id=?', [$f['man']]); $ym = substr($f['d'], 0, 7);
    assert_eq('holiday', A::month($u, $ym)['days'][$f['d']]['status']);
    http('POST', '/time/entries', ['user_id' => $f['man'], 'date' => $f['d'], 'start_time' => '09:00', 'duration' => '7:00', 'billable' => '0']);
    $m = A::month($u, $ym); assert_eq(['present', 25200], [$m['days'][$f['d']]['status'], $m['days'][$f['d']]['worked']]); assert_eq(1.0, (float) $m['totals']['present']); assert_eq(1.0, TimeService::presentDays($f['man'], $f['from'], $f['to']));
    assert_eq([$f['d'] => 7.0], PayrollService::approvedHoursByDay([$f['man']], $f['from'], $f['to'])[$f['man']], 'counted once');
    $ws = TimeService::weekStart($f['d']); $s = Timesheets::summary($f['man'], $ws); $o = Timesheets::summary($f['off'], $ws);
    assert_eq($o['expected'], $s['expected'], 'expected hours of the week stay the same'); assert_eq($o['workdays'] + 1, $s['workdays'], 'one more working day'); assert_eq([$f['d'] => 'Holunit Day'], $s['worked_hol']); assert_eq([], $o['worked_hol']);
    act_as($f['man']); assert_true(str_contains((string) http('GET', '/attendance?month='.$ym)->body(), 'Worked on a holiday: Holunit Day'), 'shown in the daily log'); assert_eq(200, http('GET', '/timesheets?week='.$ws)->status());
    act_as($f['hr']); $e = (int) DB::value('SELECT id FROM time_entries WHERE user_id=?', [$f['man']]); http('POST', "/time/entries/$e/delete");
    assert_eq('holiday', A::month($u, $ym)['days'][$f['d']]['status'], 'a holiday again'); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM attendance WHERE user_id=?', [$f['man']]));
    http('POST', '/time/entries', ['user_id' => $f['man'], 'date' => $f['other'], 'start_time' => '09:00', 'duration' => '7:00']); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM attendance WHERE user_id=?', [$f['man']]), 'other days are as before'); },

  'time logged by hand on a Sunday or an approved leave day is a worked day in attendance and counts in full; an ordinary day shows its hours too' => function () {
    $f = hw_fx(); $id = make_user('employee', 'sun@holunit.test', ['joined_on' => '2020-01-01', 'name' => 'Suna Holunit']); $u = DB::first('SELECT * FROM users WHERE id=?', [$id]);
    $sun = date('Y-m-d', strtotime($f['d'].' -3 days')); $lv = $f['other']; $day = date('Y-m-d', strtotime($f['d'].' +2 days')); $t = (int) DB::value('SELECT id FROM leave_types WHERE active=1 AND paid=1 ORDER BY id LIMIT 1');
    DB::insert('leave_requests', ['user_id' => $id, 'leave_type_id' => $t, 'start_date' => $lv, 'end_date' => $lv, 'days' => 1, 'half_day' => 0, 'flex' => 1, 'reason' => 'x', 'status' => 'approved', 'created_at' => date('Y-m-d H:i:s')]);
    $log = static fn (string $d) => http('POST', '/time/entries', ['user_id' => $id, 'date' => $d, 'start_time' => '09:00', 'duration' => '5:00', 'billable' => '0']);
    $at = static fn (string $d): array => array_intersect_key(A::month($u, substr($d, 0, 7))['days'][$d], ['status' => 1, 'worked' => 1]);
    assert_eq('weekend', $at($sun)['status']); assert_eq('leave', $at($lv)['status']); foreach ([$sun, $lv, $day] as $d) { $log($d); }
    foreach ([$sun, $lv, $day] as $d) { assert_eq(['status' => 'present', 'worked' => 18000], $at($d), $d); assert_eq([$d => 5.0], PayrollService::approvedHoursByDay([$id], $d, $d)[$id], 'counts'); }
    assert_eq(['Worked on a day off', 'Worked on a leave day'], DB::column('SELECT note FROM attendance WHERE user_id=? ORDER BY work_date', [$id]));
    foreach (DB::column('SELECT id FROM time_entries WHERE user_id=?', [$id]) as $e) { http('POST', "/time/entries/$e/delete"); }
    assert_eq(['weekend', 'leave', 'absent'], [$at($sun)['status'], $at($lv)['status'], $at($day)['status']], 'as before without the time'); },

  'flexible hours: holiday work above the expected hours becomes extra hours' => function () {
    $f = hw_fx(); $ym = date('Y-m', strtotime('first day of last month')); $h = $ym.'-02'; $was = Settings::get('payroll.extra_hours');
    $id = DB::insert('holidays', ['holiday_date' => $h, 'name' => 'Holunit Extra', 'optional' => 0]); LeaveService::flush(); Settings::set('payroll.extra_hours', 'leave');
    try {
      $u = make_user('employee', 'ext@holunit.test', ['joined_on' => '2020-01-01', 'name' => 'Exa Holunit']); $exp = PayrollService::expectedHours([$u], $ym.'-01', date('Y-m-t', strtotime($ym.'-01')))[$u];
      DB::insert('time_entries', ['user_id' => $u, 'started_at' => $ym.'-03 00:00:00', 'ended_at' => $ym.'-03 23:00:00', 'duration_seconds' => (int) round($exp * 3600), 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'created_at' => date('Y-m-d H:i:s')]);
      DB::insert('attendance', ['user_id' => $u, 'work_date' => $h, 'clock_in' => "$h 09:00:00", 'clock_out' => "$h 17:00:00", 'worked_seconds' => 28800, 'status' => 'present', 'edited_by' => $f['hr']]);
      assert_eq(8.0, (float) (LeaveService::creditExtraHours($ym, [$u])[$u]['hours'] ?? 0)); }
    finally { DB::delete('holidays', 'id=? OR name=?', [$id, 'Holunit Day']); LeaveService::flush(); Settings::set('payroll.extra_hours', $was); } },

  'from the start month on, hours HR enters count for pay and leave on every day: once with tracked time, never for an absent day' => function () {
    $f = hw_fx(); $u = make_user('employee', 'ord@holunit.test', ['joined_on' => '2020-01-01', 'name' => 'Oria Holunit']); $d = $f['other']; $m = substr($d, 0, 7);
    $add = static fn (string $day, string $st = 'present') => http('POST', '/attendance/records', ['user_id' => $u, 'work_date' => $day, 'clock_in' => '10:00', 'clock_out' => '18:00', 'break_minutes' => 0, 'status' => $st, 'note' => '']);
    $h = static fn (): array => PayrollService::approvedHoursByDay([$u], $d, $d)[$u];
    try {
      $add($d); assert_eq([], $h(), 'before the start month'); Settings::set('attendance.hr_time_from', $m); assert_eq([$d => 8.0], $h(), 'from the start month');
      assert_eq(8.0, TimeService::approvedHours($u, $d, $d)); assert_eq(8.0, TimeService::approvedHoursMany([$u, $f['off']], $d, $d)[$u]); assert_eq(8.0, PayrollService::hoursBreakdown([$u], $f['from'], $f['to'])[$u]['payable'], 'paid');
      $e = DB::insert('time_entries', ['user_id' => $u, 'started_at' => "$d 10:00:00", 'ended_at' => "$d 13:00:00", 'duration_seconds' => 10800, 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'created_at' => date('Y-m-d H:i:s')]);
      assert_eq([$d => 8.0], $h(), 'tracked and entered: counted once'); DB::update('time_entries', ['duration_seconds' => 36000], 'id=?', [$e]); assert_eq([$d => 10.0], $h(), 'more tracked than entered: the tracked time');
      DB::delete('time_entries', 'id=?', [$e]); DB::update('attendance', ['edited_by' => null], 'user_id=?', [$u]); assert_eq([], $h(), 'a record nobody edited adds nothing');
      $add($d, 'absent'); assert_eq([], $h(), 'absent'); }
    finally { Settings::set('attendance.hr_time_from', '2099-01'); } },

  'missing hours at month end: hours HR entered save leave' => function () {
    $f = hw_fx(); $ym = date('Y-m', strtotime('first day of last month')); $from = $ym.'-01'; $to = date('Y-m-t', strtotime($from)); $y = (int) substr($ym, 0, 4); $was = Settings::get('hr.leave.auto_shortage_from'); LeaveService::$flexible = true;
    $t = (int) DB::value('SELECT id FROM leave_types WHERE active=1 AND paid=1 AND shortage_cover=1 ORDER BY id LIMIT 1');
    try {
      Settings::set('hr.leave.auto_shortage_from', $ym); $u = make_user('employee', 'save@holunit.test', ['joined_on' => '2020-01-01', 'name' => 'Sava Holunit']); LeaveService::flush();
      DB::query('INSERT INTO leave_balances (user_id, leave_type_id, year, allocated, used) VALUES (?,?,?,10,0) ON DUPLICATE KEY UPDATE allocated=10, used=0', [$u, $t, $y]);
      $exp = PayrollService::expectedHours([$u], $from, $to)[$u]; $two = 2 * PayrollService::hoursPerDay([$u])[$u];
      DB::insert('time_entries', ['user_id' => $u, 'started_at' => "$from 00:00:00", 'ended_at' => "$from 23:00:00", 'duration_seconds' => (int) round(($exp - $two) * 3600), 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'created_at' => date('Y-m-d H:i:s')]);
      DB::insert('attendance', ['user_id' => $u, 'work_date' => "$ym-05", 'clock_in' => "$ym-05 06:00:00", 'clock_out' => "$ym-05 22:00:00", 'worked_seconds' => (int) round($two * 3600), 'status' => 'present', 'edited_by' => $f['hr']]);
      assert_eq(2.0, (float) LeaveService::settleLeave($ym, [$u], false)[$u]['days'], 'before: two days'); Settings::set('attendance.hr_time_from', $ym); assert_eq([], LeaveService::settleLeave($ym, [$u], false), 'now nothing is missing'); }
    finally { LeaveService::$flexible = false; Settings::set('attendance.hr_time_from', '2099-01'); Settings::set('hr.leave.auto_shortage_from', $was); LeaveService::flush(); } }];
