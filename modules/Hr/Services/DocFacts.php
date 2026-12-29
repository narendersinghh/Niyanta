<?php
namespace Modules\Hr\Services;
use Core\{DB, Settings, WorkWeek};
use Modules\Attendance\Services\{ManualTime, Monitoring};
use Modules\Payroll\Services\PayrollService;

/**
 * How this company is set up in Niyanta, in plain sentences, for the documents Goraiya drafts. The only place that collects these facts: they come
 * from the same settings and services the app works with, so a document says what Niyanta really does. Never salaries, amounts of money, people,
 * contact details, tax numbers or keys. Parts of switched-off features are left out, and so is what is not set: a document must not talk about gaps.
 */
final class DocFacts {
  /** Facts of the named parts: [heading => [sentence, ...]]. Parts: company, hours, leave, holidays, monitoring, claims, reports, exit, data. */
  public static function get(array $parts): array {
    $out = [];
    foreach (array_unique(['company', ...$parts]) as $p) { [$h, $l] = self::$p(); if ($l = array_values(array_filter($l))) { $out[$h] = $l; } }
    return $out; }

  /** The same as text for the prompt. */
  public static function text(array $facts): string { return implode("\n\n", array_map(static fn ($h, $l) => $h.":\n- ".implode("\n- ", $l), array_keys($facts), $facts)); }

  private static function on(string $k, bool $d = false): bool { return Settings::bool($k, $d); }
  private static function n(mixed $v): string { return LeaveService::num($v); }
  private static function days(mixed $v): string { return self::n($v).((float) $v === 1.0 ? ' day' : ' days'); }

  private static function company(): array {
    $use = array_keys(array_filter(['time tracking' => 'attendance', 'leave requests' => 'leave', 'payslips' => 'payroll', 'reimbursement claims' => 'reimbursements', 'projects and tasks' => 'projects', 'work reports' => 'work_reports', 'meetings' => 'meetings', 'company documents' => 'company_docs'], 'feature_on'));
    return ['Company', ['Company name: '.company_name().'.', 'Time zone: '.Settings::get('general.timezone', 'UTC').'.', $use ? 'The company works in an app called Niyanta. The team uses it for: '.implode(', ', $use).'.' : null]]; }

  private static function hours(): array {
    $off = LeaveService::weekendDays(); $rule = WorkWeek::companyRule(); $h = LeaveService::companyHours();
    $l = ['Standard working day: '.self::n($h).' hours.', $off ? 'Weekly days off: '.LeaveService::daysLabel($off).'.' : null, $rule !== 'full' && !in_array(6, $off, true) ? 'Saturdays: '.lcfirst(WorkWeek::RULES[$rule]).'.' : null, 'Single people can have their own working hours or days off; HR sets them on the employee page.'];
    if (feature_on('payroll') && class_exists(PayrollService::class)) {
      $m = PayrollService::flexMode(); $tracked = PayrollService::trackedSalary();
      $l[] = match ($m) { 'monthly' => 'Working hours are flexible: what counts is the total over the month, not a fixed start or end time.', 'weekly' => 'Working hours are flexible: what counts is the total over the week, not a fixed start or end time.', default => 'Working hours are fixed per day: missing hours of one day are not made up by another day.' };
      if ($tracked) { $l[] = 'Pay follows the hours tracked in Niyanta: hours missing against the expected hours count as a shortage.'; if ($g = PayrollService::graceDefault()) { $l[] = 'Grace time: a day worked up to '.$g.' minutes less than expected always counts as a full day.'; } if (($dg = PayrollService::dayGap(date('Y-m-01')))[0] > 0) { $l[] = 'Short days: a day worked up to '.(int) round($dg[0] * 60).' minutes less than expected counts as a full day'.($dg[1] ? ', for at most '.$dg[1].' short days in a row' : '').'.'; } }
      $l[] = match (PayrollService::extraMode()) { 'leave' => feature_on('leave') ? 'Extra approved hours above the expected hours are credited as leave when they reach '.self::n(LeaveService::extraMin()).' hours in a month; they are not paid.' : null, 'pay' => 'Extra approved hours above the expected hours are paid with the monthly salary.', default => 'Extra hours above the expected hours are neither paid nor credited as leave.' }; }
    if (feature_on('attendance')) {
      $l[] = 'People start, pause and end their working day with the timer in Niyanta (web or desktop app).';
      $idle = max(1, (int) Settings::get('attendance.idle_minutes', 5)); $l[] = 'After '.$idle.' minutes without mouse or keyboard input a person counts as idle; after '.max($idle + 1, (int) Settings::get('attendance.idle_auto_pause_minutes', 15)).' minutes tracking pauses by itself.';
      $l[] = self::on('attendance.auto_pause_lock', true) ? 'Tracking pauses when the computer is locked or goes to sleep.' : null;
      $lim = class_exists(ManualTime::class) ? ManualTime::limit() : 0; $l[] = $lim ? 'Time added by hand is counted up to '.self::n($lim / 3600).' hours per month; more than that needs approval by the project manager, HR or an admin.' : 'Time can be added by hand when the timer was forgotten.';
      $l[] = 'When time was not tracked, HR can enter the hours in attendance; they count like tracked time.';
      $l[] = 'Approved work on a weekly day off or a company holiday counts as working time.';
      $l[] = 'If the internet fails, the desktop app keeps counting for up to '.max(10, (int) Settings::get('attendance.offline_minutes', 15)).' minutes.'; }
    return ['Working days, hours and attendance', $l]; }

  private static function leave(): array {
    if (!feature_on('leave')) { return ['Leave', []]; }
    $l = [];
    foreach (DB::all('SELECT * FROM leave_types WHERE active=1 ORDER BY paid DESC, id') as $t) { $l[] = 'Leave type "'.$t['name'].'" ('.$t['code'].', '.((int) $t['paid'] ? 'paid' : 'unpaid').'): '.implode('; ', LeaveService::policySummary($t)).'.'; }
    $l[] = 'Leave is requested in Niyanta under Leave and is approved or rejected there by HR or a super admin. The person is notified of the decision.';
    $l[] = 'A request stays within one calendar year, covers at most 3 months and can start up to 60 days in the past. Weekly days off and company holidays inside it are not counted.';
    $l[] = 'A waiting request can be cancelled by the person at any time. For approved leave that has not started, the person asks for the cancellation in Niyanta and HR or a super admin decides.';
    $l[] = 'People who join up to day '.LeaveService::accrualCutoff().' of a month receive the monthly leave of that month; later joiners start with the next month.';
    $l[] = LeaveService::flexible() ? 'Because hours are flexible, a leave day is for planning: hours made up on other days of the same month cost no leave; hours still missing at month end are taken from paid leave, whether or not leave was requested.' : (($s = LeaveService::shortageType()) && self::on('hr.leave.shortage_cover', true) ? 'Missing working hours of a month are covered from "'.$s['name'].'" as far as balance is available.' : null);
    $l[] = LeaveService::extraOn() ? 'Extra working hours can earn additional leave (from '.self::n(LeaveService::extraMin()).' extra hours in a month): every half working day of extra time gives half a day of leave.' : null;
    $l[] = ($r = (int) Settings::get('hr.leave.reminder_days', 2)) > 0 ? 'Approvers are reminded about requests that wait '.self::days($r).' or longer.' : null;
    $l[] = LeaveService::optionalType() ? 'Optional holidays: everyone can choose from the list of optional holidays, normally up to '.self::days(Settings::get('hr.optional_holidays_default', 15)).' a year.' : null;
    return ['Leave', $l]; }

  /** The holiday list of this year, and of the next when it already exists. */
  private static function holidays(): array {
    if (!feature_on('leave')) { return ['Holidays', []]; }
    $y = (int) date('Y'); $l = [];
    foreach (DB::all('SELECT holiday_date, name, optional FROM holidays WHERE holiday_date BETWEEN ? AND ? ORDER BY holiday_date, name', [$y.'-01-01', ($y + 1).'-12-31']) as $h) {
      $t = strtotime($h['holiday_date']); $l[] = date('Y', $t).': '.date('j F Y (l)', $t).' '.$h['name'].((int) $h['optional'] ? ', optional holiday' : ', company holiday'); }
    if ($l) { $l[] = 'If a holiday date changes, the holiday list in Niyanta shows the current date.'; }
    return ['Holidays', $l]; }

  private static function monitoring(): array {
    if (!feature_on('attendance') || !class_exists(Monitoring::class)) { return ['Monitoring', []]; }
    if (!Monitoring::enabled()) { return ['Monitoring', ['Screenshot monitoring is switched off: no screenshots are taken.', 'The time tracker records working, paused and idle time.']]; }
    return ['Monitoring', [...Monitoring::policy()['points'], 'Each person accepts the monitoring notice before the first screenshot.', Monitoring::notifyDefault() && Monitoring::notifyOptional() ? 'People may turn the small screenshot notice off in their own app.' : null]]; }

  private static function claims(): array {
    if (!feature_on('reimbursements')) { return ['Reimbursements', []]; }
    return ['Reimbursements', ['Expenses are claimed in Niyanta under Reimbursements with a title, the date, the amount, a description and a photo or PDF of the receipt.', 'A claim is approved or rejected in Niyanta; the person is notified and can see the status at any time.', feature_on('payroll') ? 'Approved claims are paid with the next payroll run.' : 'Approved claims are paid by the company outside Niyanta.']]; }

  private static function reports(): array { return ['Work reports and tasks', [feature_on('work_reports') ? 'People send work reports in Niyanta; managers review them there.' : null, feature_on('projects') ? 'Work is planned in projects and tasks in Niyanta, with due dates and comments.' : null]]; }

  private static function exit(): array {
    if (!feature_on('employees')) { return ['Joining and leaving', []]; }
    return ['Joining and leaving', ['New people get an onboarding checklist in Niyanta (documents to hand in, policies to read, agreements to sign).', 'People who leave get an exit checklist in Niyanta (handover, return of equipment, documents).', self::on('hr.exit_auto_deactivate', true) ? 'The Niyanta account is switched off automatically at the end of the last working day.' : 'The Niyanta account is switched off by HR after the last working day.']]; }

  private static function data(): array {
    $m = max(5, (int) Settings::get('security.session_idle_minutes', 10080)); $idle = $m % 1440 === 0 ? plural(intdiv($m, 1440), 'day') : ($m % 60 === 0 ? plural(intdiv($m, 60), 'hour') : $m.' minutes');
    return ['Accounts and data', ['Passwords need at least '.max(8, (int) Settings::get('security.password_min_length', 8)).' characters with letters and numbers.', 'A person is signed out of the web app after '.$idle.' without activity.', 'Files, documents and screenshots in Niyanta are private and can be opened only by people with the right access.', 'Important changes in Niyanta are kept in an audit log.']]; } }
