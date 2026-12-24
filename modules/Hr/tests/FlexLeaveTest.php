<?php
use Core\DB;
use Modules\Hr\Services\{LeaveChanges, LeaveService};
use Modules\Payroll\Services\PayrollService;

/** Flexible hours: leave is for planning, expected hours never change, only missing hours cost leave at month end. */
$flex = static function (callable $fn): callable { return static function () use ($fn): void { LeaveService::$flexible = true; try { $fn(); } finally { LeaveService::$flexible = false; } }; };
$type = static fn (): int => (int) DB::value('SELECT id FROM leave_types WHERE active=1 AND paid=1 AND shortage_cover=1 ORDER BY id LIMIT 1');
return [
  'flexible leave: any day counts one day, no charge on approval, expected hours unchanged' => $flex(function () use ($type): void {
    $u = make_user('employee', 'flex1@unit.test', ['joined_on' => '2020-01-01']); $t = $type();
    DB::insert('employee_profiles', ['user_id' => $u, 'work_hours_per_day' => 7, 'weekly_off_days' => '7', 'saturday_rule' => 'half']); LeaveService::flush();
    assert_eq(1.0, LeaveService::requestDaysFor($u, '2031-03-08', '2031-03-08', false), 'Saturday'); assert_eq(1.0, LeaveService::requestDaysFor($u, '2031-03-09', '2031-03-09', false), 'Sunday');
    assert_eq(0.5, LeaveService::requestDaysFor($u, '2031-03-09', '2031-03-09', true), 'half Sunday'); assert_eq(3.0, LeaveService::requestDaysFor($u, '2031-03-07', '2031-03-10', false), 'Fri to Mon');
    assert_eq(0.5, LeaveService::requestDaysFor($u, '2031-03-08', '2031-03-08', false, false), 'fixed hours: Saturday is half a day');
    $before = PayrollService::expectedHours([$u], '2031-03-01', '2031-03-31')[$u];
    $admin = DB::first('SELECT * FROM users WHERE id=?', [$GLOBALS['ADMIN_ID']]); act_as((int) $admin['id']);
    $id = LeaveChanges::book($u, ['leave_type_id' => $t, 'start_date' => '2031-03-10', 'end_date' => '2031-03-10', 'half_day' => 0], $admin);
    $lr = LeaveChanges::find($id);
    assert_eq(1, (int) $lr['flex']); assert_eq(0.0, (float) DB::value('SELECT used FROM leave_balances WHERE user_id=? AND leave_type_id=? AND year=2031', [$u, $t]), 'not charged');
    assert_eq($before, PayrollService::expectedHours([$u], '2031-03-01', '2031-03-31')[$u], 'expected hours unchanged');
    LeaveChanges::revoke($id, 'test', $admin);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM leave_ledger WHERE user_id=? AND year=2031', [$u]), 'nothing to return'); }),
  'flexible hours: missing hours are taken from leave without a request, made-up hours cost nothing, a second run changes nothing' => $flex(function () use ($type): void {
    $ym = date('Y-m', strtotime('first day of last month')); $from = $ym.'-01'; $to = date('Y-m-t', strtotime($from)); $t = $type(); $y = (int) substr($ym, 0, 4);
    \Core\Settings::set('hr.leave.auto_shortage_from', $ym);
    $mk = static function (string $mail) use ($t, $y): int { $u = make_user('employee', $mail, ['joined_on' => '2020-01-01']); DB::query('INSERT INTO leave_balances (user_id, leave_type_id, year, allocated, used) VALUES (?,?,?,10,0) ON DUPLICATE KEY UPDATE allocated=10, used=0', [$u, $t, $y]); return $u; };
    [$short, $full, $never] = [$mk('flex3@unit.test'), $mk('flex4@unit.test'), $mk('flex5@unit.test')]; LeaveService::flush();
    $hpd = PayrollService::hoursPerDay([$short])[$short]; $exp = PayrollService::expectedHours([$short, $full], $from, $to);
    foreach ([$short => $exp[$short] - 2 * $hpd, $full => $exp[$full]] as $u => $h) { /* everything logged on the first days, whatever weekday */
      for ($d = strtotime($from); $h > 0; $d = strtotime('+1 day', $d)) { $x = min(14, $h); $h -= $x; DB::insert('time_entries', ['user_id' => $u, 'started_at' => date('Y-m-d', $d).' 08:00:00', 'ended_at' => date('Y-m-d', $d).' 22:00:00', 'duration_seconds' => (int) round($x * 3600), 'status' => 'approved', 'created_at' => date('Y-m-d H:i:s')]); } }
    $r = LeaveService::settleLeave($ym, [$short, $full, $never]);
    assert_eq([$short], array_keys($r)); assert_eq(2.0, (float) $r[$short]['days']);
    assert_eq(2.0, (float) DB::value('SELECT used FROM leave_balances WHERE user_id=? AND leave_type_id=? AND year=?', [$short, $t, $y]));
    assert_eq([], LeaveService::settleLeave($ym, [$short, $full, $never]), 'idempotent'); }),
  'extra hours: credited as leave, paid or discarded' => function (): void {
    foreach (['leave' => [true, false], 'pay' => [false, true], 'discard' => [false, false]] as $m => [$leave, $pay]) { \Core\Settings::set('payroll.extra_hours', $m); assert_eq($leave, LeaveService::extraOn(), $m); assert_eq($pay, PayrollService::overtimeMultiplier() !== null, $m); }
    \Core\Settings::set('payroll.extra_hours', 'leave'); },
  'fixed hours: approved leave still lowers the expected hours' => function () use ($type): void {
    $u = make_user('employee', 'flex2@unit.test', ['joined_on' => '2020-01-01']);
    $before = PayrollService::expectedHours([$u], '2031-03-01', '2031-03-31')[$u];
    DB::insert('leave_requests', ['user_id' => $u, 'leave_type_id' => $type(), 'start_date' => '2031-03-10', 'end_date' => '2031-03-10', 'half_day' => 0, 'days' => 1, 'status' => 'approved', 'created_at' => date('Y-m-d H:i:s')]);
    assert_true(PayrollService::expectedHours([$u], '2031-03-01', '2031-03-31')[$u] < $before); }];
