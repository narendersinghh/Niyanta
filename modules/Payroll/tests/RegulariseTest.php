<?php
use Core\{DB, Settings};
use Modules\Payroll\Services\PayrollService;

/** Grace time per day (10 minutes by default, own minutes or off per employee), short days, and the monthly grace time of months before December 2026. */
return [
  'short days: a day short by up to the gap is a full day, only the first two of a row; days off do not end the row, a full day does' => function () {
    $e = ['2036-09-01' => 7, '2036-09-02' => 7, '2036-09-03' => 7, '2036-09-04' => 7, '2036-09-05' => 7, '2036-09-06' => 0, '2036-09-07' => 0, '2036-09-08' => 7, '2036-09-09' => 7];
    $r = static fn (array $w, float $g = 0.5, int $n = 2) => array_map(static fn ($x) => round($x, 2), PayrollService::dayRounding($e, array_combine(array_slice(array_keys($e), 0, count($w)), $w), $g, $n));
    assert_eq(['2036-09-01' => 0.5], $r([6.5]), '6.5 of 7 is a full day'); assert_eq([], $r([6.4]), 'more than 30 minutes short'); assert_eq([], $r([6.5], 0.0), 'off');
    assert_eq(['2036-09-01' => 0.5, '2036-09-02' => 0.25], $r([6.5, 6.75, 6.5, 6.5]), 'the third and fourth in a row are not rounded');
    assert_eq(['2036-09-01' => 0.5, '2036-09-02' => 0.5, '2036-09-04' => 0.5], $r([6.5, 6.5, 7, 6.5]), 'a full day starts a new row');
    assert_eq(['2036-09-04' => 0.5, '2036-09-05' => 0.5], $r([7, 7, 7, 6.5, 6.5, 3, 0, 6.5, 6.5]), 'a weekend, also a worked one, does not end the row');
    assert_eq(4, count($r([6.5, 6.5, 6.5, 6.5], 0.5, 0)), '0 = no limit'); assert_eq(1, count($r([5, 6.5, 6.5])), 'a much shorter day is part of the row'); assert_eq(1, count($r([0, 0, 0, 6.5])), 'days without time are not'); },

  'grace time per day: a day within it is always full, also after two short days, and starts a new row' => function () {
    $e = array_fill_keys(['2036-09-01', '2036-09-02', '2036-09-03', '2036-09-04', '2036-09-05'], 7); $r = static fn (array $w, float $g = 0.5) => array_keys(PayrollService::dayRounding($e, array_combine(array_keys($e), $w), $g, 2, 1 / 6));
    assert_eq(5, count($r([6.9, 6.9, 6.9, 6.9, 6.9])), 'every day'); assert_eq(['2036-09-01', '2036-09-02', '2036-09-04', '2036-09-05'], $r([6.5, 6.5, 6.5, 6.85, 6.5]), 'the third short day counts its real hours');
    assert_eq(['2036-09-01'], $r([6.9, 6.5, 7, 7, 7], 0.0), 'only grace time'); assert_eq(4, count($r([6.9, 6.9, 0, 6.9, 6.9])), 'a day without time stays missing');
    assert_eq([0.5, 2, 10 / 60], PayrollService::dayRule('2026-12-01')); assert_eq([0.0, 0, 0.0], PayrollService::dayRule('2026-11-01')); assert_eq([0.5, 2, 0.25], PayrollService::dayRule('2026-12-01', 15));
    assert_eq([7 => 0.0], PayrollService::monthGrace([7], '2026-12-01')); Settings::set('payroll.grace_minutes', ''); assert_eq([7 => 1.5], PayrollService::monthGrace([7], '2026-11-01'), 'older months keep 90 minutes a month'); },

  'short days: they fill missing hours only, never extra hours; payslip, employee override and months before the rule' => function () {
    $e = ['2036-09-01' => 7, '2036-09-02' => 7, '2036-09-03' => 7];
    $x = PayrollService::payable($e, ['2036-09-01' => 6.5, '2036-09-02' => 7, '2036-09-03' => 7], 'monthly', [0.5, 2]); assert_eq([20.5, 0.5, 0.0], [$x['payable'], $x['rounded'], $x['overtime']]);
    $x = PayrollService::payable($e, ['2036-09-01' => 6.5, '2036-09-02' => 9, '2036-09-03' => 7], 'monthly', [0.5, 2]); assert_eq([21.0, 0.0, 1.5], [$x['payable'], $x['rounded'], $x['overtime']], 'the longer day makes it up, the rest is real extra time');
    $x = PayrollService::payable($e + ['2036-09-07' => 0], ['2036-09-01' => 6.5, '2036-09-02' => 7, '2036-09-03' => 4, '2036-09-07' => 3], 'daily', [0.5, 2]); assert_eq([20.5, 0.5, 0.0], [$x['payable'], $x['rounded'], $x['overtime']], 'daily: Sunday time counts, then the short day');
    $c = static fn (string $t) => ['comp' => ['pay_type' => $t, 'amount' => 2100], 'wd' => 3, 'unpaid' => 0, 'hours' => 19.0, 'components' => [], 'reimb' => 0, 'grace' => 0.5, 'hx' => ['expected' => 21.0, 'worked' => 19.0, 'payable' => 19.0, 'overtime' => 0.0, 'rounded' => 1.0, 'mode' => 'monthly']];
    $s = PayrollService::computeSlip($c('monthly')); assert_eq([20.5, 1.0, 0.5, 2050.0], [(float) $s['payable_hours'], (float) $s['rounded_hours'], (float) $s['regularised_hours'], (float) $s['base_pay']], 'short days, then grace time');
    assert_true(str_contains($s['earnings'][0]['name'], '19 h tracked + 1 h for short days + 0.5 h grace time of 21 h'), $s['earnings'][0]['name']);
    assert_eq(19.0, (float) PayrollService::computeSlip($c('hourly'))['payable_hours'], 'hourly pay: real hours'); assert_eq(18.0, (float) PayrollService::computeSlip($c('monthly'), ['hours' => ['payable' => 18.0]])['payable_hours'], 'HR override wins');
    assert_eq([0.0, 0], PayrollService::dayGap('2026-11-01'), 'not before December 2026'); assert_eq([0.5, 2], PayrollService::dayGap('2026-12-01'), 'default');
    Settings::set('payroll.day_gap_minutes', '20'); Settings::set('payroll.day_gap_days', '3'); assert_eq('Up to 20 min, 3 days in a row', PayrollService::dayGapLabel('2026-12-01'));
    Settings::set('payroll.day_gap_minutes', '0'); assert_eq('Off', PayrollService::dayGapLabel('2026-12-01')); Settings::set('payroll.day_gap_minutes', ''); Settings::set('payroll.day_gap_days', ''); },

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
