<?php
use Core\DB;
use Modules\Hr\Services\LeaveService;
use Modules\Payroll\Services\PayrollService;

return [
  'monthly salary is prorated on the employee\'s own working days' => function () {
    \Core\Settings::set('general.weekend_days', '6,7');
    $std = make_user('employee', 'std@payunit.test', ['joined_on' => '2030-01-01']);
    $six = make_user('employee', 'six@payunit.test', ['joined_on' => '2030-01-01']);
    DB::insert('employee_profiles', ['user_id' => $six, 'weekly_off_days' => '7']);
    LeaveService::flush();
    foreach ([$std, $six] as $u) { DB::insert('compensations', ['user_id' => $u, 'pay_type' => 'monthly', 'amount' => 30000, 'effective_from' => '2030-01-01', 'created_at' => date('Y-m-d H:i:s')]); }
    // June 2033: 30 days, 4 Sundays + 4 Saturdays → company 22 days, Sunday-only off → 26 days
    $wd = PayrollService::workingDaysFor([$std, $six], '2033-06-01', '2033-06-30');
    assert_eq(22.0, $wd[$std]); assert_eq(26.0, $wd[$six]);
    $id = DB::insert('payroll_runs', ['period_month' => '2033-06-01', 'status' => 'draft', 'created_at' => date('Y-m-d H:i:s')]);
    PayrollService::generate($id);
    $s = DB::pairs('SELECT user_id, working_days FROM payslips WHERE run_id=? AND user_id IN (?,?)', [$id, $std, $six]);
    assert_eq(22.0, (float) $s[$std]); assert_eq(26.0, (float) $s[$six]);
    PayrollService::$integrations = false;
    assert_eq(22.0, PayrollService::workingDaysFor([$six], '2033-06-01', '2033-06-30')[$six], 'fallback uses company calendar');
    PayrollService::$integrations = true; },
  'hourly payroll uses bulk approved hours' => function () {
    $u = make_user('employee', 'hourly@payunit.test');
    DB::insert('time_entries', ['user_id' => $u, 'started_at' => '2033-07-03 09:00:00', 'ended_at' => '2033-07-03 12:00:00', 'duration_seconds' => 10800, 'status' => 'approved', 'is_running' => 0, 'source' => 'manual']);
    assert_eq(3.0, PayrollService::approvedHours([$u], '2033-07-01', '2033-07-31')[$u]); },
  'someone who left in the month and was deactivated still gets the last salary; earlier leavers do not' => function () {
    \Core\Settings::set('payroll.salary_from_tracked_time', '0');
    $ids = [];
    foreach (['now' => '2035-05-18', 'before' => '2035-04-30', 'none' => null] as $k => $exit) {
      $ids[$k] = $u = make_user('employee', 'left-'.$k.'@payunit.test', ['joined_on' => '2030-01-01']);
      DB::insert('employee_profiles', ['user_id' => $u, 'exit_date' => $exit]);
      DB::insert('compensations', ['user_id' => $u, 'pay_type' => 'monthly', 'amount' => 30000, 'effective_from' => '2030-01-01', 'created_at' => date('Y-m-d H:i:s')]);
      DB::update('users', ['status' => 'inactive'], 'id=?', [$u]); }
    $run = PayrollService::createRun('2035-05');
    assert_eq([$ids['now']], array_map('intval', DB::column('SELECT user_id FROM payslips WHERE run_id=? AND user_id IN (?,?,?)', [$run, ...array_values($ids)])));
    \Core\Settings::set('payroll.salary_from_tracked_time', '1'); },
  'regenerating a run keeps the payslip ids, claims stay attached' => function () {
    $u = make_user('employee', 'same@payunit.test', ['joined_on' => '2030-01-01']); $v = make_user('employee', 'same2@payunit.test', ['joined_on' => '2030-01-01']); $now = date('Y-m-d H:i:s');
    foreach ([$u, $v] as $x) { DB::insert('compensations', ['user_id' => $x, 'pay_type' => 'monthly', 'amount' => 30000, 'effective_from' => '2030-01-01', 'created_at' => $now]); }
    $claim = DB::insert('reimbursements', ['user_id' => $u, 'title' => 'Taxi', 'amount' => 120, 'expense_date' => '2035-06-10', 'status' => 'approved', 'created_at' => $now]);
    $run = PayrollService::createRun('2035-06');
    $ids = fn () => DB::pairs('SELECT user_id, id FROM payslips WHERE run_id=? ORDER BY user_id', [$run]); $was = $ids();
    assert_eq((int) $was[$u], (int) DB::value('SELECT payslip_id FROM reimbursements WHERE id=?', [$claim]));
    DB::delete('payslips', 'run_id=? AND user_id=?', [$run, $v]);
    PayrollService::generate($run);
    unset($was[$v]);
    assert_eq($was, array_diff_key($ids(), [$v => 1]), 'same ids');
    assert_true(isset($ids()[$v]), 'a missing payslip is added');
    assert_eq((int) $was[$u], (int) DB::value('SELECT payslip_id FROM reimbursements WHERE id=?', [$claim])); },
];
