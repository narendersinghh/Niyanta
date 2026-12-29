<?php
use Core\{DB, Settings};
use Modules\Attendance\Services\AttendanceService;

/** The team board counts and labels: people on leave who work, people who left, own days off, Saturday rule, hours of an open day. */
return [
  'team board: leave and "not in" counts, own days off and the tracked time of an open day' => function () {
    $mgr = make_user('manager', 'mgr@boardunit.test'); $mk = static fn (string $n) => make_user('employee', "$n@boardunit.test", ['manager_id' => $mgr, 'name' => "Zz $n"]);
    [$half, $away, $open, $free] = [$mk('Half'), $mk('Away'), $mk('Open'), $mk('Free')];
    $d = date('Y-m-d', strtotime('last tuesday')); $t = (int) DB::value('SELECT MIN(id) FROM leave_types');
    DB::delete('holidays', 'holiday_date=?', [$d]);
    foreach ([[$half, 1], [$away, 0]] as [$u, $h]) { DB::insert('leave_requests', ['user_id' => $u, 'leave_type_id' => $t, 'start_date' => $d, 'end_date' => $d, 'half_day' => $h, 'days' => $h ? 0.5 : 1, 'reason' => 'x', 'status' => 'approved', 'created_at' => date('Y-m-d H:i:s')]); }
    foreach ([$half, $open] as $u) { DB::insert('attendance', ['user_id' => $u, 'work_date' => $d, 'clock_in' => "$d 09:00:00", 'status' => 'present']); }
    DB::insert('time_entries', ['user_id' => $open, 'started_at' => "$d 09:00:00", 'ended_at' => "$d 10:15:00", 'duration_seconds' => 4500, 'status' => 'approved', 'is_running' => 0, 'source' => 'agent', 'billable' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    DB::insert('employee_profiles', ['user_id' => $free, 'weekly_off_days' => '2,7']);
    \Modules\Hr\Services\LeaveService::flush();
    act_as($mgr);
    $html = (string) http('GET', '/attendance/team?date='.$d)->body();
    $stat = static fn (string $l): int => preg_match('~</i>'.$l.'</span><span class="v">(\d+)~', $html, $m) ? (int) $m[1] : -1;
    assert_eq([2, 1, 1], [$stat('Not clocked out'), $stat('On leave'), $stat('No record')], 'half-day leave at work is not counted twice');
    $row = static function (string $n) use ($html): string { foreach (explode('<tr', $html) as $x) { if (str_contains($x, "<b>Zz $n</b>")) { return $x; } } return ''; };
    assert_true(str_contains($row('Open'), '<b>'.hours(4500).'</b>'), 'the tracked time, as on the own page');
    assert_true(str_contains($row('Free'), 'Weekend') && str_contains($row('Away'), 'On leave'), 'own day off is not an absence'); },

  'team board: a Saturday that is off by the Saturday rule is a weekend' => function () {
    $was = [Settings::get('general.weekend_days'), Settings::get('general.saturday_rule')];
    Settings::set('general.weekend_days', '7'); Settings::set('general.saturday_rule', 'alt24'); \Modules\Hr\Services\LeaveService::flush();
    act_as($GLOBALS['ADMIN_ID']);
    $second = date('Y-m-d', strtotime('second saturday of last month')); $third = date('Y-m-d', strtotime('third saturday of last month'));
    $off = str_contains((string) http('GET', '/attendance/team?date='.$second)->body(), 'Off today'); $on = str_contains((string) http('GET', '/attendance/team?date='.$third)->body(), 'Off today');
    Settings::set('general.weekend_days', $was[0]); Settings::set('general.saturday_rule', $was[1]); \Modules\Hr\Services\LeaveService::flush();
    assert_eq([true, false], [$off, $on]); },
];
