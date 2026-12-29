<?php
use Core\{DB, Settings};
use Modules\Payroll\Services\PayrollService;

/** Grace time (10 minutes a day by default, also per week or month; own minutes or off per employee) and the monthly grace time of months before December 2026. */
return [
  'grace time: a day, week or month short by up to it counts as full, however often; short by more counts its real hours' => function () {
    $e = array_fill_keys(['2036-09-01', '2036-09-02', '2036-09-03', '2036-09-04', '2036-09-05'], 7) + ['2036-09-06' => 0, '2036-09-07' => 0, '2036-09-08' => 7]; $g = 1 / 6; /* 1 September 2036 is a Monday */
    $r = static fn (array $w, float $h, string $per, string $mode = 'monthly') => (static fn ($x) => [$x['payable'], $x['rounded'], $x['overtime']])(PayrollService::payable($e, array_combine(array_slice(array_keys($e), 0, count($w)), $w), $mode, [$h, $per]));
    assert_eq([34.5, 0.5, 0.0], $r([6.9, 6.9, 6.9, 6.9, 6.9], $g, 'day'), 'every day'); assert_eq([34.5, 0.0, 0.0], $r([6.5, 7, 7, 7, 7], $g, 'day'), '6.5 of 7 is more than 10 minutes short'); assert_eq([34.5, 0.5, 0.0], $r([6.5, 7, 7, 7, 7], 0.5, 'day'), 'with 30 minutes it is full');
    assert_eq([28.0, 0.0, 0.0], $r([0, 7, 7, 7, 7], 8, 'day'), 'a day without time stays missing'); assert_eq([35.0, 0.0, 0.0], $r([6.9, 7.1, 7, 7, 7], $g, 'day', 'weekly'), 'made up by a longer day: nothing to forgive');
    assert_eq([34.0, 1.0, 0.0], $r([6.5, 6.5, 7, 7, 7], 1, 'week')); assert_eq([33.9, 0.0, 0.0], $r([6.5, 6.4, 7, 7, 7], 1, 'week')); assert_eq([34.5, 0.5, 0.0], $r([6, 7, 7, 7, 7, 0.5], 0.5, 'week', 'daily'), 'time on Saturday fills the week first');
    assert_eq([34.5, 0.5, 1.0], $r([6.5, 7, 7, 7, 8], 0.5, 'day', 'daily'), 'fixed daily hours'); assert_eq([40.5, 1.5, 0.0], $r([6.5, 6.5, 7, 7, 6.5, 0, 0, 7], 1.5, 'month')); assert_eq([40.4, 0.0, 0.0], $r([6.5, 6.5, 7, 7, 6.4, 0, 0, 7], 1.5, 'month')); assert_eq([0.0, 0.0, 0.0], $r([0], 99, 'month'), 'nobody is paid for no work'); },

  'grace time: settings, months before December 2026, payslip, hourly pay and HR override' => function () {
    foreach (['payroll.day_grace_minutes', 'payroll.grace_per', 'payroll.grace_minutes'] as $k) { Settings::set($k, ''); }
    assert_eq([10 / 60, 'day'], PayrollService::graceRule('2026-12-01')); assert_eq([0.0, 'day'], PayrollService::graceRule('2026-11-01')); assert_eq([0.25, 'day'], PayrollService::graceRule('2026-12-01', 15));
    assert_eq([7 => 0.0], PayrollService::monthGrace([7], '2026-12-01')); assert_eq([7 => 1.5], PayrollService::monthGrace([7], '2026-11-01'), 'older months keep 90 minutes a month');
    Settings::set('payroll.grace_per', 'week'); Settings::set('payroll.day_grace_minutes', '45'); assert_eq('Company setting (45 min a week)', PayrollService::graceLabel(null)); Settings::set('payroll.grace_per', ''); Settings::set('payroll.day_grace_minutes', '');
    $c = static fn (string $t) => ['comp' => ['pay_type' => $t, 'amount' => 2100], 'wd' => 3, 'unpaid' => 0, 'hours' => 20.0, 'components' => [], 'reimb' => 0, 'hx' => ['expected' => 21.0, 'worked' => 20.0, 'payable' => 20.0, 'overtime' => 0.0, 'rounded' => 0.5, 'mode' => 'monthly']];
    $s = PayrollService::computeSlip($c('monthly')); assert_eq([20.5, 0.5, 2050.0], [(float) $s['payable_hours'], (float) $s['rounded_hours'], (float) $s['base_pay']]); assert_true(str_contains($s['earnings'][0]['name'], '20 h tracked + 0.5 h grace time of 21 h'), $s['earnings'][0]['name']);
    assert_eq(20.0, (float) PayrollService::computeSlip($c('hourly'))['payable_hours'], 'hourly pay: real hours'); assert_eq(18.0, (float) PayrollService::computeSlip($c('monthly'), ['hours' => ['payable' => 18.0]])['payable_hours'], 'HR override wins'); },

  'regularise: a shortage within the limit is paid in full, a bigger one is reduced by the limit, paid leave covers the rest' => function () {
    $hx = static fn (float $p) => ['expected' => 160.0, 'worked' => $p, 'payable' => $p, 'overtime' => 0.0, 'mode' => 'monthly'];
    $calc = static fn (float $p, float $g) => ['comp' => ['pay_type' => 'monthly', 'amount' => 16000], 'wd' => 20, 'unpaid' => 0, 'hours' => $p, 'components' => [], 'reimb' => 0, 'hx' => $hx($p), 'grace' => $g];
    $s = PayrollService::computeSlip($calc(158.75, 1.5));
    assert_eq([160.0, 1.25, 16000.0], [(float) $s['payable_hours'], (float) $s['regularised_hours'], (float) $s['base_pay']], 'within 90 min: full pay');
    assert_true(str_contains($s['earnings'][0]['name'], '1.25 h grace time'), 'shown on the payslip line');
    $s = PayrollService::computeSlip($calc(150.0, 1.5));
    assert_eq([151.5, 1.5, 15150.0], [(float) $s['payable_hours'], (float) $s['regularised_hours'], (float) $s['base_pay']], 'bigger shortage reduced by 90 min');
    $seen = null; $cover = static function (float $short) use (&$seen) { $seen = $short; return ['days' => 1, 'hours' => $short, 'type_id' => 1, 'balance_after' => 3]; };
    $s = PayrollService::computeSlip($calc(150.0, 1.5), [], $cover);
    assert_eq([8.5, 160.0], [$seen, (float) $s['payable_hours']], 'paid leave covers what is left after regularising');
    assert_eq(0.0, (float) PayrollService::computeSlip($calc(150.0, 0.0))['regularised_hours'], 'off');
    assert_eq(0.0, (float) PayrollService::computeSlip($calc(150.0, 1.5), ['hours' => ['payable' => 152.0]])['regularised_hours'], 'HR payable override wins');
    $h = PayrollService::computeSlip(['comp' => ['pay_type' => 'hourly', 'amount' => 100], 'wd' => 0, 'unpaid' => 0, 'hours' => 150, 'components' => [], 'reimb' => 0, 'hx' => $hx(150.0), 'grace' => 1.5]);
    assert_eq(0.0, (float) $h['regularised_hours'], 'never for hourly pay'); },

  'regularise: company default 10 min a day; stored once per employee from the salary form (custom or off), audit-logged, used when generating' => function () {
    Settings::set('payroll.day_grace_minutes', '');
    assert_eq(10, PayrollService::graceMinutes(null), 'default');
    Settings::set('payroll.day_grace_minutes', '20');
    assert_eq([20, 30, 0], [PayrollService::graceMinutes(null), PayrollService::graceMinutes(30), PayrollService::graceMinutes(0)], 'company, custom, off');
    Settings::set('payroll.day_grace_minutes', '10');
    $hr = make_user('hr', 'hr@regunit.test', ['name' => 'Zz Reg HR']); $emp = make_user('employee', 'emp@regunit.test', ['name' => 'Zz Reg Emp']);
    act_as($hr);
    http('POST', '/payroll/employees/'.$emp.'/compensation', ['pay_type' => 'monthly', 'amount' => '20000', 'effective_from' => date('Y-m-01', strtotime('-1 month')), 'grace_mode' => 'custom', 'grace_minutes' => '45']);
    assert_eq(45, PayrollService::graceSetting($emp), 'saved for the employee');
    assert_true(str_contains(http('GET', '/hr/employees/'.$emp.'?tab=salary')->body(), 'Grace time'), 'shown on the employee page');
    http('POST', '/payroll/employees/'.$emp.'/compensation', ['pay_type' => 'monthly', 'amount' => '21000', 'effective_from' => date('Y-m-01'), 'grace_mode' => 'off']);
    assert_eq(0, PayrollService::graceSetting($emp), 'turned off with the next salary edit');
    assert_eq(2, (int) DB::value('SELECT COUNT(*) FROM compensations WHERE user_id=?', [$emp]), 'one setting, two revisions');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='payroll.grace.update' AND entity_id=? LIMIT 1", [$emp]), 'audit');
    http('POST', '/payroll/employees/'.$emp.'/compensation', ['pay_type' => 'monthly', 'amount' => '22000', 'effective_from' => date('Y-m-02'), 'grace_mode' => 'custom']);
    assert_eq(2, (int) DB::value('SELECT COUNT(*) FROM compensations WHERE user_id=?', [$emp]), 'nothing saved on a validation error');
    PayrollService::setGrace($emp, null);
    assert_true(PayrollService::graceSetting($emp) === null, 'back to the company setting');
    act_as($emp);
    assert_eq(403, http('POST', '/payroll/employees/'.$emp.'/compensation', ['pay_type' => 'monthly', 'amount' => '1', 'effective_from' => date('Y-m-01'), 'grace_mode' => 'off'])->status(), 'employees cannot change it'); },
];
