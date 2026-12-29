<?php
namespace Modules\Payroll\Services;
use Core\{Audit, Auth, DB, Modules, Notify, Settings};

/**
 * Payroll engine: integration with HR (working days, unpaid leave) and Attendance (approved hours) with SQL fallbacks,
 * payslip calculation, HR edits and the run lifecycle: draft (editable, hidden from employees) → finalized (published: locked,
 * visible, employees notified; reopen back to draft while unpaid) → paid.
 */
final class PayrollService {
  private const LEAVE = 'Modules\\Hr\\Services\\LeaveService';
  private const TIME = 'Modules\\Attendance\\Services\\TimeService';
  /** Set to false to force the built-in SQL fallbacks (diagnostics / tests). */
  public static bool $integrations = true;

  /** [first day, last day] of the month containing $period. */
  public static function monthRange(string $period): array { $from = date('Y-m-01', strtotime($period)); return [$from, date('Y-m-t', strtotime($from))]; }
  public static function monthLabel(string $period): string { return date('F Y', strtotime($period)); }

  private static function hr(string $method): bool { return self::$integrations && Modules::enabled('hr') && class_exists(self::LEAVE) && method_exists(self::LEAVE, $method); }
  private static function att(string $method = 'approvedHours'): bool { return self::$integrations && Modules::enabled('attendance') && class_exists(self::TIME) && method_exists(self::TIME, $method); }

  public static function workingDays(string $from, string $to): float {
    if (self::hr('workingDays')) {
      try { return round((float) call_user_func([self::LEAVE, 'workingDays'], $from, $to), 1); }
      catch (\Throwable $e) { error_log('Payroll: LeaveService::workingDays failed, using fallback: '.$e->getMessage()); } }
    return (float) count(self::workingDates($from, $to)); }

  /** Working days per employee for the period (their own weekly off days via HR), falling back to the company count. */
  public static function workingDaysFor(array $userIds, string $from, string $to): array {
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if (!$userIds) { return []; }
    if (self::hr('workingDaysMany')) {
      try { return array_map(static fn ($v) => round((float) $v, 1), call_user_func([self::LEAVE, 'workingDaysMany'], $userIds, $from, $to)) + array_fill_keys($userIds, self::workingDays($from, $to)); }
      catch (\Throwable $e) { error_log('Payroll: LeaveService::workingDaysMany failed, using company calendar: '.$e->getMessage()); } }
    return array_fill_keys($userIds, self::workingDays($from, $to)); }

  /** Fallback calendar: dates in range that are not weekend days (setting general.weekend_days, ISO-N) nor mandatory holidays. */
  public static function workingDates(string $from, string $to): array {
    static $cache = [];
    if (isset($cache["$from|$to"])) { return $cache["$from|$to"]; }
    $weekend = array_map('intval', array_filter(explode(',', (string) Settings::get('general.weekend_days', '6,7')), 'is_numeric'));
    $hol = array_fill_keys(DB::column('SELECT holiday_date FROM holidays WHERE optional=0 AND holiday_date BETWEEN ? AND ?', [$from, $to]), true);
    $out = [];
    for ($d = new \DateTimeImmutable($from), $end = new \DateTimeImmutable($to); $d <= $end; $d = $d->modify('+1 day')) {
      $k = $d->format('Y-m-d');
      if (\Core\WorkWeek::weight($k, $weekend, \Core\WorkWeek::companyRule()) > 0 && !isset($hol[$k])) { $out[$k] = true; } }
    return $cache["$from|$to"] = $out; }

  /** Approved unpaid leave days per user (prorated to the part of each request that overlaps the range). */
  public static function unpaidLeave(array $userIds, string $from, string $to): array { return self::leaveDays($userIds, $from, $to, false); }

  /** Approved paid (true) or unpaid (false) leave days per user, prorated to the range. */
  public static function leaveDays(array $userIds, string $from, string $to, bool $paid): array {
    if (!$userIds) { return []; }
    $out = array_fill_keys($userIds, 0.0);
    if (self::hr('approvedLeaveDays')) {
      try {
        if (method_exists(self::LEAVE, 'approvedLeaveDaysMany')) { foreach (call_user_func([self::LEAVE, 'approvedLeaveDaysMany'], $userIds, $from, $to, $paid) as $u => $v) { if (isset($out[$u])) { $out[$u] = round((float) $v, 1); } } }
        else { foreach ($userIds as $u) { $out[$u] = round((float) call_user_func([self::LEAVE, 'approvedLeaveDays'], (int) $u, $from, $to, $paid), 1); } }
        return $out; }
      catch (\Throwable $e) { error_log('Payroll: LeaveService::approvedLeaveDays failed, using fallback: '.$e->getMessage()); $out = array_fill_keys($userIds, 0.0); } }
    $rows = DB::all("SELECT lr.user_id, lr.start_date, lr.end_date, lr.half_day, lr.days FROM leave_requests lr JOIN leave_types lt ON lt.id=lr.leave_type_id WHERE lr.status='approved' AND lt.paid=? AND lr.start_date<=? AND lr.end_date>=? AND lr.user_id IN ".DB::in($userIds), [$paid ? 1 : 0, $to, $from, ...$userIds]);
    foreach ($rows as $r) {
      $s = max($r['start_date'], $from); $e = min($r['end_date'], $to);
      if ($r['half_day']) { $d = isset(self::workingDates($s, $e)[$s]) ? 0.5 : 0.0; }
      elseif ($r['start_date'] >= $from && $r['end_date'] <= $to) { $d = (float) $r['days']; }
      else { $all = count(self::workingDates($r['start_date'], $r['end_date'])); $d = $all ? (float) $r['days'] * count(self::workingDates($s, $e)) / $all : 0.0; }
      $out[(int) $r['user_id']] += $d; }
    return array_map(static fn ($v) => round($v, 1), $out); }

  /** Is monthly salary paid from tracked time? (setting payroll.salary_from_tracked_time, default on, needs time tracking) */
  public static function trackedSalary(): bool { return Settings::bool('payroll.salary_from_tracked_time', true) && self::hoursPay(); }

  /** Can pay follow tracked hours at all? Needs the Attendance feature (time tracking). Hourly pay is capped by schedule only then. */
  public static function hoursPay(): bool { return feature_on('attendance') && self::att(); }

  public const FLEX = ['monthly' => 'Flexible hours: over the month (default)', 'weekly' => 'Flexible hours: over the week', 'daily' => 'Off: fixed daily hours'];
  public const FLEX_SHORT = ['monthly' => 'Flexible over the month', 'weekly' => 'Flexible over the week', 'daily' => 'Fixed daily hours'];
  public const OT_RATES = ['1' => '1x hourly rate', '1.5' => '1.5x hourly rate', '2' => '2x hourly rate', 'manual' => 'Manual multiplier'];

  public const GRACE_PER = ['day' => 'Per day', 'week' => 'Per week', 'month' => 'Per month'];

  /** Does the grace period of the settings apply to a month? From December 2026 on; earlier months keep the 90 minutes a month they were paid with (monthGrace()). */
  public static function newGrace(string $from): bool { return substr($from, 0, 7) >= '2026-12'; }

  /** Is the grace time meant per day (default), week or month? (setting payroll.grace_per) */
  public static function gracePer(): string { $p = (string) Settings::get('payroll.grace_per', 'day'); return isset(self::GRACE_PER[$p]) ? $p : 'day'; }

  /** [hours, day|week|month] of an employee ($setting as stored) for a period starting $from: the last argument of payable(). */
  public static function graceRule(string $from, ?int $setting = null): array { return [self::newGrace($from) ? self::graceMinutes($setting) / 60 : 0.0, self::gracePer()]; }

  /**
   * Grace time (pure): a day, or an ISO week inside the period, that is short by at most $grace hours counts as full; when it is short by more, its real
   * hours count. Days without expected hours or without any time are never short days; time on days off fills the hours missing in their week.
   * With $daily (fixed daily hours) longer days do not make up for shorter ones. [Y-m-d => hours added]; a month is handled in payable().
   */
  public static function graceDays(array $expected, array $worked, float $grace, string $per, bool $daily = false): array {
    if ($grace <= 0 || $per === 'month') { return []; }
    $miss = []; $net = [];
    foreach ($expected as $d => $x) {
      if ($x === null) { continue; }
      $w = (float) ($worked[$d] ?? 0); $k = $per === 'week' ? date('o-W', strtotime($d)) : $d;
      if ($per === 'day' && ($x <= 0 || $w <= 0)) { continue; }
      $net[$k] = ($net[$k] ?? 0.0) + $x - ($daily && $x > 0 ? min($w, $x) : $w);
      if ($x > $w) { $miss[$k][$d] = $x - $w; } }
    $out = [];
    foreach ($net as $k => $n) {
      if ($n < 0.0005 || $n > $grace + 0.0005) { continue; }
      foreach ($miss[$k] ?? [] as $d => $m) { $t = min($m, $n); $out[$d] = $t; $n -= $t; if ($n < 0.0005) { break; } } }
    return $out; }

  /** Company grace time in minutes per gracePer() (setting payroll.day_grace_minutes, 0 = off). */
  public static function graceDefault(): int { $v = Settings::get('payroll.day_grace_minutes', 10); return $v === null || $v === '' ? 10 : max(0, min(1440, (int) $v)); }

  /** Employee grace time in minutes as stored (payroll_employee_settings): null = company setting, 0 = off, N minutes. */
  public static function graceSetting(int $uid): ?int { return self::graceSettings([$uid])[$uid] ?? null; }

  /** Stored settings of many employees: [uid => minutes], one query; people on the company setting are left out. */
  public static function graceSettings(array $uids): array { return $uids ? array_map('intval', DB::pairs('SELECT user_id, day_minutes FROM payroll_employee_settings WHERE day_minutes IS NOT NULL AND user_id IN '.DB::in($uids), $uids)) : []; }

  /** Minutes for a stored setting (null = company setting). */
  public static function graceMinutes(?int $setting): int { return $setting === null ? self::graceDefault() : max(0, min(1440, $setting)); }

  /** Months before December 2026: hours of grace time in the whole month, [uid => hours]; 0 from then on. */
  public static function monthGrace(array $uids, string $from): array {
    if (!$uids || self::newGrace($from)) { return array_fill_keys($uids, 0.0); }
    $v = Settings::get('payroll.grace_minutes', 90); $def = $v === null || $v === '' ? 90 : (int) $v;
    $own = DB::pairs('SELECT user_id, grace_minutes FROM payroll_employee_settings WHERE grace_minutes IS NOT NULL AND user_id IN '.DB::in($uids), $uids); $out = [];
    foreach ($uids as $u) { $out[$u] = round(max(0, min(1440, (int) ($own[$u] ?? $def))) / 60, 4); }
    return $out; }

  /** "10 min a day", "90 min a month", "Off". */
  public static function graceText(int $min): string { return $min ? $min.' min a '.self::gracePer() : 'Off'; }

  /** Short label: "Company setting (10 min a day)", "15 min a day", "Off". */
  public static function graceLabel(?int $setting): string { return $setting === null ? 'Company setting ('.lcfirst(self::graceText(self::graceDefault())).')' : self::graceText($setting); }

  /** Save an employee's override from the salary form; null = company setting. Audit-logged when it changes. */
  public static function setGrace(int $uid, ?int $minutes): void {
    $before = self::graceSetting($uid);
    if ($before === $minutes) { return; }
    DB::query('INSERT INTO payroll_employee_settings (user_id, day_minutes, updated_by, updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE day_minutes=VALUES(day_minutes), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$uid, $minutes, Auth::id(), date('Y-m-d H:i:s')]);
    Audit::log('payroll.grace.update', 'user', $uid, ['before' => $before, 'after' => $minutes, 'per' => self::gracePer()]); }

  /** Flexible hours mode (setting payroll.flex_mode): monthly (default), weekly or daily (no flexibility). */
  public static function flexMode(): string { $m = (string) Settings::get('payroll.flex_mode', 'monthly'); return isset(self::FLEX[$m]) ? $m : 'monthly'; }

  public const EXTRA = ['leave' => 'Credit them as leave', 'pay' => 'Pay them as extra salary', 'discard' => 'Discard them (no leave, no pay)'];
  public const EXTRA_SHORT = ['leave' => 'Credited as leave', 'pay' => 'Paid', 'discard' => 'Discarded'];

  /** What happens to hours worked above the expected hours (setting payroll.extra_hours): leave, pay or discard. Not chosen yet: the two older switches decide. */
  public static function extraMode(): string {
    $m = feature_on('payroll') ? (string) Settings::get('payroll.extra_hours', '') : '';
    if (isset(self::EXTRA[$m])) { return $m; }
    return feature_on('payroll') && Settings::bool('payroll.overtime_enabled', false) ? 'pay' : (Settings::bool('hr.leave.extra_hours_credit', true) ? 'leave' : 'discard'); }

  /** Multiplier of the hourly rate for extra hours, or null unless extra hours are paid. */
  public static function overtimeMultiplier(): ?float {
    if (self::extraMode() !== 'pay') { return null; }
    $r = (string) Settings::get('payroll.overtime_rate', '1.5');
    if ($r === 'manual') { $v = (float) Settings::get('payroll.overtime_manual', 1); return $v > 0 ? min(10.0, $v) : 1.0; }
    return isset(self::OT_RATES[$r]) ? (float) $r : 1.5; }

  /** "1.5x" style label of a multiplier. */
  public static function multLabel(float $m): string { return rtrim(rtrim(number_format($m, 2, '.', ''), '0'), '.').'x'; }

  /** Work schedules (hours per day, weekly off days, Saturday rule) from HR, else the company defaults. */
  private static function scheduleMap(array $userIds): array {
    $def = ['hours_per_day' => max(0.5, (float) Settings::get('hr.work_hours_per_day', 8) ?: 8.0), 'off_days' => array_map('intval', array_filter(explode(',', (string) Settings::get('general.weekend_days', '6,7')), 'is_numeric')), 'saturday' => \Core\WorkWeek::companyRule()];
    $out = array_fill_keys($userIds, $def);
    if ($userIds && self::hr('schedules')) {
      try { foreach (call_user_func([self::LEAVE, 'schedules'], $userIds) as $u => $s) { $out[(int) $u] = ['hours_per_day' => (float) $s['hours_per_day'], 'off_days' => $s['off_days'], 'saturday' => $s['saturday'] ?? 'full']; } }
      catch (\Throwable $e) { error_log('Payroll: LeaveService::schedules failed: '.$e->getMessage()); } }
    return $out; }

  /**
   * Expected hours per user and date of [from, to] (one query per kind for all users):
   * hours per day × day weight (weekly offs, Saturday half/alternate rule; fixed holidays 0) minus approved PAID leave
   * (leave fraction × hours per day × weight). Flexible leave (flex=1, planning only) and unpaid leave do not reduce expected hours. Dates outside employment
   * (before joining, after exit) are null. Returns [uid => ['days' => [Y-m-d => float|null], 'expected' => hours inside
   * employment, 'expected_full' => hours of the whole period, 'scheduled_full' / 'scheduled_in' => hours before leave]].
   */
  public static function hoursPlan(array $userIds, string $from, string $to): array {
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if (!$userIds) { return []; }
    $sched = self::scheduleMap($userIds);
    $hol = array_fill_keys(DB::column('SELECT holiday_date FROM holidays WHERE optional=0 AND holiday_date BETWEEN ? AND ?', [$from, $to]), true);
    $emp = [];
    foreach (DB::all('SELECT u.id, u.joined_on, ep.exit_date FROM users u LEFT JOIN employee_profiles ep ON ep.user_id=u.id WHERE u.id IN '.DB::in($userIds), $userIds) as $r) { $emp[(int) $r['id']] = [$r['joined_on'] ?: null, $r['exit_date'] ?: null]; }
    $leave = [];
    foreach (DB::all("SELECT lr.user_id, lr.start_date, lr.end_date, lr.half_day FROM leave_requests lr JOIN leave_types lt ON lt.id=lr.leave_type_id WHERE lr.status='approved' AND lr.flex=0 AND lt.paid=1 AND lr.start_date<=? AND lr.end_date>=? AND lr.user_id IN ".DB::in($userIds), [$to, $from, ...$userIds]) as $l) {
      $u = (int) $l['user_id'];
      for ($t = strtotime(max($l['start_date'], $from)), $e = strtotime(min($l['end_date'], $to)); $t <= $e; $t = strtotime('+1 day', $t)) { $d = date('Y-m-d', $t); $leave[$u][$d] = min(1.0, ($leave[$u][$d] ?? 0.0) + ($l['half_day'] ? 0.5 : 1.0)); } }
    $dates = [];
    for ($t = strtotime($from), $e = strtotime($to); $t <= $e; $t = strtotime('+1 day', $t)) { $dates[] = date('Y-m-d', $t); }
    $weights = []; $out = [];
    foreach ($userIds as $u) {
      $s = $sched[$u]; $hpd = (float) $s['hours_per_day'];
      $k = implode(',', $s['off_days']).'|'.$s['saturday'];
      if (!isset($weights[$k])) { foreach ($dates as $d) { $weights[$k][$d] = isset($hol[$d]) ? 0.0 : \Core\WorkWeek::weight($d, $s['off_days'], $s['saturday']); } }
      [$join, $exit] = $emp[$u] ?? [null, null];
      $p = ['days' => [], 'expected' => 0.0, 'expected_full' => 0.0, 'scheduled_full' => 0.0, 'scheduled_in' => 0.0];
      foreach ($dates as $d) {
        $sh = $hpd * $weights[$k][$d];
        $x = $sh * (1 - ($leave[$u][$d] ?? 0.0));
        $p['scheduled_full'] += $sh; $p['expected_full'] += $x;
        if (($join && $d < $join) || ($exit && $d > $exit)) { $p['days'][$d] = null; continue; }
        $p['days'][$d] = $x; $p['expected'] += $x; $p['scheduled_in'] += $sh; }
      foreach (['expected', 'expected_full', 'scheduled_full', 'scheduled_in'] as $f) { $p[$f] = round($p[$f], 2); }
      $out[$u] = $p; }
    return $out; }

  /** Expected hours of the period per user (see hoursPlan(): schedule × day weight, holidays off, minus paid leave, inside employment). */
  public static function expectedHours(array $userIds, string $from, string $to): array { return array_map(static fn ($p) => $p['expected'], self::hoursPlan($userIds, $from, $to)); }

  /** Approved worked hours per user and day: [uid => [Y-m-d => hours]] (same source as approvedHours(); time entered by HR included, see AttendanceService::recordedHours()). */
  public static function approvedHoursByDay(array $userIds, string $from, string $to): array {
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if (!$userIds) { return []; }
    if (self::att('approvedHoursByDay')) {
      try { return call_user_func([self::TIME, 'approvedHoursByDay'], $userIds, $from, $to) + array_fill_keys($userIds, []); }
      catch (\Throwable $e) { error_log('Payroll: TimeService::approvedHoursByDay failed, using fallback: '.$e->getMessage()); } }
    $out = array_fill_keys($userIds, []);
    foreach (DB::all("SELECT user_id, DATE(started_at) AS d, SUM(GREATEST(CAST(duration_seconds AS SIGNED) - CAST(idle_seconds AS SIGNED), 0)) AS s FROM time_entries WHERE status='approved' AND started_at BETWEEN ? AND ? AND user_id IN ".DB::in($userIds).' GROUP BY user_id, DATE(started_at)', [$from.' 00:00:00', $to.' 23:59:59', ...$userIds]) as $r) { $out[(int) $r['user_id']][$r['d']] = round((float) $r['s'] / 3600, 4); }
    return $out; }

  /**
   * Payable and overtime hours from expected and worked hours per date (pure). The cap depends on the flexible hours mode:
   * monthly: min(worked, expected) over the whole period; weekly: per ISO week (clipped to the period) min(worked, expected)
   * summed; daily: per day min(worked, expected) summed, and time on days without expected hours (day off, holiday, leave) fills hours missing on
   * other days. Overtime = the hours above the cap at the same granularity. 'rounded' = missing hours forgiven by the grace time ($grace from graceRule());
   * they are not part of 'payable' and never become overtime.
   * Dates with a null expectation (outside employment) and worked dates outside the plan are ignored.
   */
  public static function payable(array $expected, array $worked, string $mode, array $grace = [0.0, 'day']): array {
    $b = []; $off = 0.0; $up = self::graceDays($expected, $worked, $grace[0], $grace[1], $mode === 'daily');
    foreach ($expected as $d => $x) {
      if ($x === null) { continue; }
      $k = match ($mode) { 'daily' => $d, 'weekly' => date('o-W', strtotime($d)), default => 'm' };
      $b[$k]['e'] = ($b[$k]['e'] ?? 0.0) + (float) $x;
      $b[$k]['w'] = ($b[$k]['w'] ?? 0.0) + (float) ($worked[$d] ?? 0.0); $b[$k]['u'] = ($b[$k]['u'] ?? 0.0) + ($up[$d] ?? 0.0);
      if ((float) $x <= 0) { $off += (float) ($worked[$d] ?? 0.0); } }
    $r = ['expected' => 0.0, 'worked' => 0.0, 'payable' => 0.0, 'overtime' => 0.0, 'rounded' => 0.0];
    foreach ($b as $v) { $r['expected'] += $v['e']; $r['worked'] += $v['w']; $r['payable'] += min($v['w'], $v['e']); $r['overtime'] += max(0.0, $v['w'] - $v['e']); $r['rounded'] += min($v['u'], max(0.0, $v['e'] - $v['w'])); }
    if ($mode === 'daily' && $off > 0) { $fill = min($off, max(0.0, $r['expected'] - $r['payable'])); $r['payable'] += $fill; $r['overtime'] -= $fill; $r['rounded'] = min($r['rounded'], max(0.0, $r['expected'] - $r['payable'])); }
    if ($grace[1] === 'month' && $r['worked'] > 0 && ($n = $r['expected'] - $r['payable']) > 0.0005 && $n <= $grace[0] + 0.0005) { $r['rounded'] = $n; }
    return array_map(static fn ($v) => round($v, 2), $r) + ['mode' => isset(self::FLEX[$mode]) ? $mode : 'monthly']; }

  /** Hours breakdown of each user for compute(): plan + worked hours + flex mode + overtime setting. */
  public static function hoursBreakdown(array $userIds, string $from, string $to): array {
    $plan = self::hoursPlan($userIds, $from, $to);
    $byDay = self::approvedHoursByDay(array_keys($plan), $from, $to);
    $mode = self::flexMode(); $ot = self::overtimeMultiplier(); $grace = self::graceSettings(array_keys($plan));
    $out = [];
    foreach ($plan as $u => $p) { $out[$u] = self::payable($p['days'], $byDay[$u] ?? [], $mode, self::graceRule($from, $grace[$u] ?? null)) + ['expected_full' => $p['expected_full'], 'scheduled_full' => $p['scheduled_full'], 'scheduled_in' => $p['scheduled_in'], 'ot_multiplier' => $ot]; }
    return $out; }

  /** Hours per working day of each user (their HR schedule, else the company setting). */
  public static function hoursPerDay(array $userIds): array {
    $def = max(0.5, (float) Settings::get('hr.work_hours_per_day', 8) ?: 8.0);
    $out = array_fill_keys($userIds, $def);
    if ($userIds && self::hr('schedules')) {
      try { foreach (call_user_func([self::LEAVE, 'schedules'], $userIds) as $u => $sch) { $out[(int) $u] = (float) $sch['hours_per_day']; } }
      catch (\Throwable $e) { error_log('Payroll: LeaveService::schedules failed: '.$e->getMessage()); } }
    return $out; }

  /** Approved worked hours per user (time entries minus idle time). */
  public static function approvedHours(array $userIds, string $from, string $to): array {
    if (!$userIds) { return []; }
    $out = array_fill_keys($userIds, 0.0);
    if (self::att()) {
      try {
        if (self::att('approvedHoursMany')) { foreach (call_user_func([self::TIME, 'approvedHoursMany'], $userIds, $from, $to) as $u => $v) { if (isset($out[$u])) { $out[$u] = round((float) $v, 2); } } }
        else { foreach ($userIds as $u) { $out[$u] = round((float) call_user_func([self::TIME, 'approvedHours'], (int) $u, $from, $to), 2); } }
        return $out; }
      catch (\Throwable $e) { error_log('Payroll: TimeService::approvedHours failed, using fallback: '.$e->getMessage()); $out = array_fill_keys($userIds, 0.0); } }
    $sec = DB::pairs("SELECT user_id, SUM(GREATEST(CAST(duration_seconds AS SIGNED) - CAST(idle_seconds AS SIGNED), 0)) FROM time_entries WHERE status='approved' AND started_at BETWEEN ? AND ? AND user_id IN ".DB::in($userIds).' GROUP BY user_id', [$from.' 00:00:00', $to.' 23:59:59', ...$userIds]);
    foreach ($sec as $u => $s) { $out[(int) $u] = round((float) $s / 3600, 2); }
    return $out; }

  /**
   * Effective compensation (latest effective_from <= period end) of every employee on the payroll for the period: active people, and
   * people who left in the period or later (their account is closed on the last working day, before the run is made).
   */
  public static function effectiveCompensations(string $from, string $to): array {
    return DB::all("SELECT c.* FROM compensations c JOIN users u ON u.id=c.user_id LEFT JOIN employee_profiles ep ON ep.user_id=u.id
      WHERE (u.status='active' OR ep.exit_date IS NOT NULL) AND (u.joined_on IS NULL OR u.joined_on<=?) AND (ep.exit_date IS NULL OR ep.exit_date>=?)
      AND c.id=(SELECT c2.id FROM compensations c2 WHERE c2.user_id=c.user_id AND c2.effective_from<=? ORDER BY c2.effective_from DESC, c2.id DESC LIMIT 1) ORDER BY u.name", [$to, $from, $to]); }

  public static function componentAmount(array $c, float $base): float { return $c['calc'] === 'percent' ? round($base * (float) $c['value'] / 100, 2) : round((float) $c['value'], 2); }
  public static function componentLabel(array $c): string { return $c['calc'] === 'percent' ? $c['name'].' ('.rtrim(rtrim(number_format((float) $c['value'], 2, '.', ''), '0'), '.').'%)' : $c['name']; }

  /** Earnings lines for display: while reimbursements are switched off, an older reimbursement line is shown as "Other earnings". */
  public static function earningsFor(array $slip): array {
    $earn = json_decode((string) $slip['earnings'], true) ?: [];
    if (feature_on('reimbursements')) { return $earn; }
    return array_map(static fn ($r) => ($r['name'] ?? '') === 'Reimbursements' ? ['name' => 'Other earnings'] + $r : $r, $earn); }

  /**
   * Pure payslip calculation.
   * monthly, days: base = amount × paid_days / working_days (the employee's own working days, unpaid leave unpaid).
   * monthly, hours ($expected or $hx given, salary from tracked time): hourly rate of the month = amount ÷ expected hours
   *   of the whole month (schedule, holidays and paid leave applied); base = rate × payable hours (capped by the flexible
   *   hours mode, see payable()), never above the amount. A joiner or leaver is capped by the expected hours inside employment.
   * hourly: base = rate × payable hours ($hx) or × all hours (no $hx: time tracking unavailable).
   * overtime ($hx with ot_multiplier): overtime hours × hourly rate × multiplier, an extra earnings line.
   * gross = base + overtime + allowances + reimbursements; net = max(0, gross − deductions).
   * $hx: ['expected', 'worked', 'payable', 'overtime', 'mode', 'expected_full'?, 'scheduled_full'?, 'scheduled_in'?, 'ot_multiplier'?, 'covered'? (hours of a shortage paid from leave, included in payable)]. Lines carry a stable 'code' (base, overtime, c<component id>, reimb) for HR edits.
   */
  public static function compute(array $comp, float $workingDays, float $unpaid, float $hours, array $components, float $reimb, ?float $expected = null, ?array $hx = null): array {
    $rate = round((float) $comp['amount'], 2);
    $h = static fn (float $x): string => rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');
    $hourly = $comp['pay_type'] === 'hourly';
    if (!$hourly && $hx === null && $expected !== null) { $hx = ['expected' => $expected, 'worked' => $hours, 'payable' => min($hours, $expected), 'overtime' => 0.0, 'mode' => 'monthly']; }
    $tracked = $hx !== null;
    $mult = $tracked && ($hx['ot_multiplier'] ?? null) ? (float) $hx['ot_multiplier'] : null;
    $hr = null; $ot = 0.0; $otPay = 0.0;
    if ($tracked) { $hours = (float) $hx['worked']; $ot = $mult ? (float) $hx['overtime'] : 0.0; }
    if ($hourly) {
      $paid = 0.0; $hr = $rate;
      $base = round($rate * ($tracked ? (float) $hx['payable'] : $hours), 2); }
    elseif ($tracked) {
      $full = (float) ($hx['expected_full'] ?? $hx['expected']);
      if ($full > 0) { $hr = $rate / $full; $base = min($rate, round($hr * (float) $hx['payable'], 2)); }
      elseif (($hx['scheduled_full'] ?? 0) > 0) { $hr = $rate / (float) $hx['scheduled_full']; $base = round($rate * (float) $hx['scheduled_in'] / (float) $hx['scheduled_full'], 2); } /* the whole month on paid leave */
      else { $hr = 0.0; $base = 0.0; }
      $paid = $rate > 0 ? round($workingDays * $base / $rate, 1) : 0.0; }
    else { $paid = max(0.0, round($workingDays - $unpaid, 1)); $base = $workingDays > 0 ? round($rate * $paid / $workingDays, 2) : 0.0; }
    if ($mult && $ot > 0 && $hr) { $otPay = round($ot * $hr * $mult, 2); }
    $cov = $tracked ? round((float) ($hx['covered'] ?? 0), 2) : 0.0; $reg = $tracked ? round((float) ($hx['regularised'] ?? 0), 2) : 0.0; $up = $tracked ? round((float) ($hx['topped'] ?? 0), 2) : 0.0;
    $extra = ($up + $reg > 0 ? ' + '.$h($up + $reg).' h grace time' : '').($cov > 0 ? ' + '.$h($cov).' h paid leave' : '');
    $earn = [['name' => $hourly ? 'Base pay ('.$h($tracked ? (float) $hx['payable'] : $hours).' h)' : ($tracked ? ($extra !== '' ? 'Basic pay ('.$h((float) $hx['payable'] - $cov - $reg - $up).' h tracked'.$extra.' of '.$h((float) $hx['expected']).' h)' : 'Basic pay ('.$h((float) $hx['payable']).' of '.$h((float) $hx['expected']).' h tracked)') : 'Basic pay'), 'amount' => $base, 'code' => 'base']];
    if ($otPay > 0) { $earn[] = ['name' => 'Overtime ('.$h($ot).' h × '.self::multLabel($mult).')', 'amount' => $otPay, 'code' => 'overtime']; }
    $ded = [];
    $allow = 0.0; $totalDed = 0.0;
    foreach ($components as $c) {
      $amt = self::componentAmount($c, $base);
      if ($amt <= 0) { continue; }
      $code = 'c'.(isset($c['id']) ? (int) $c['id'] : substr(md5($c['kind'].$c['name']), 0, 8));
      if ($c['kind'] === 'allowance') { $earn[] = ['name' => self::componentLabel($c), 'amount' => $amt, 'code' => $code]; $allow += $amt; }
      else { $ded[] = ['name' => self::componentLabel($c), 'amount' => $amt, 'code' => $code]; $totalDed += $amt; } }
    $reimb = round($reimb, 2);
    if ($reimb > 0) { $earn[] = ['name' => 'Reimbursements', 'amount' => $reimb, 'code' => 'reimb']; }
    $gross = round($base + $otPay + $allow + $reimb, 2);
    $totalDed = round($totalDed, 2);
    return ['pay_type' => $comp['pay_type'], 'rate' => $rate, 'working_days' => $workingDays, 'paid_days' => $hourly ? 0.0 : $paid, 'unpaid_leave_days' => $hourly ? 0.0 : $unpaid,
      'worked_hours' => $hourly || $tracked ? round($hours, 2) : 0.0, 'expected_hours' => $tracked ? round((float) $hx['expected'], 2) : null, 'payable_hours' => $tracked ? round((float) $hx['payable'], 2) : null,
      'covered_hours' => $cov, 'regularised_hours' => $reg, 'rounded_hours' => $up, 'overtime_hours' => round($ot, 2), 'overtime_pay' => $otPay, 'hour_rate' => $hr === null ? null : round($hr, 4), 'flex_mode' => $tracked ? ($hx['mode'] ?? 'monthly') : null,
      'missing_pay' => $tracked && !$hourly ? max(0.0, round($rate - $base, 2)) : 0.0, 'base_pay' => $base, 'earnings' => $earn, 'deductions' => $ded, 'reimbursement_total' => $reimb, 'gross' => $gross, 'total_deductions' => $totalDed,
      'net' => max(0.0, round($gross - $totalDed, 2)), 'flagged' => $totalDed > $gross]; }

  /** Test / diagnostics hook replacing LeaveService::shortageCover: fn(int $userId, string $ym, float $shortHours, float $hoursPerDay, bool $commit): array. */
  public static $shortageCover = null;

  /**
   * Is a shortage of hours covered from paid leave? Needs the Leave feature, setting hr.leave.shortage_cover (default on)
   * and LeaveService::shortageCover() (method_exists guard: without it payroll simply deducts the missing hours).
   */
  public static function shortageOn(): bool { return feature_on('leave') && Settings::bool('hr.leave.shortage_cover', true) && (self::$shortageCover !== null || self::hr('shortageCover')); }

  /** Cover $short missing hours of a month from paid leave: preview ($commit false) or record (true, idempotent per user + month). Null when unavailable. */
  public static function coverShortage(int $userId, string $period, float $short, float $hoursPerDay, bool $commit): ?array {
    $fn = self::$shortageCover ?? [self::LEAVE, 'shortageCover'];
    $short = round(max(0.0, $short), 2);
    try { $r = call_user_func($fn, $userId, date('Y-m', strtotime($period)), $short, max(0.5, $hoursPerDay), $commit); }
    catch (\Throwable $e) { error_log('Payroll: LeaveService::shortageCover failed, shortage not covered: '.$e->getMessage()); return null; }
    if (!is_array($r)) { return null; }
    return ['days' => round(max(0.0, (float) ($r['days'] ?? 0)), 2), 'hours' => round(max(0.0, min($short, (float) ($r['hours'] ?? 0))), 2), 'type_id' => isset($r['type_id']) ? (int) $r['type_id'] : null, 'balance_after' => round((float) ($r['balance_after'] ?? 0), 2)]; }

  /**
   * Payslip from its calculation inputs plus HR edits (pure apart from $cover).
   * $calc: ['comp' => ['pay_type', 'amount'], 'wd', 'unpaid', 'hours', 'components', 'reimb', 'hx' => hours breakdown or null].
   * $edits: ['hours' => ['payable' => h, 'overtime' => h, 'hours' => h (hourly pay without tracking)], 'lines' => [code => ['amount' => x, 'removed' => bool, 'note']],
   *   'manual' => [['id', 'kind' => earning|deduction, 'type' => bonus|earning|one_time|deduction, 'name', 'amount', 'note']]].
   * $cover: fn(float $shortHours): ?array, called for monthly salaries paid from tracked hours with the hours still missing after overrides;
   * covered hours count as payable (paid leave).
   */
  public static function computeSlip(array $calc, array $edits = [], ?callable $cover = null): array {
    $hx = $calc['hx'] ?? null; $hours = (float) ($calc['hours'] ?? 0); $ov = $edits['hours'] ?? []; $sc = null;
    $hourly = ($calc['comp']['pay_type'] ?? 'monthly') === 'hourly';
    if ($hx !== null) {
      if (isset($ov['payable'])) { $hx['payable'] = round(max(0.0, (float) $ov['payable']), 2); }
      if (isset($ov['overtime'])) { $hx['overtime'] = round(max(0.0, (float) $ov['overtime']), 2); }
      $hx['covered'] = 0.0; $hx['regularised'] = 0.0; $hx['topped'] = 0.0;
      /* grace time per day, week or month (see payable()), before paid leave */
      if (!$hourly && !isset($ov['payable']) && ($r = round((float) ($hx['rounded'] ?? 0), 2)) > 0) { $hx['topped'] = $r; $hx['payable'] = round((float) $hx['payable'] + $r, 2); }
      /* months before December 2026: up to calc['grace'] hours of a monthly shortage count as worked, before paid leave covers the rest; not when HR set the payable hours */
      if (!$hourly && !isset($ov['payable']) && ($g = (float) ($calc['grace'] ?? 0)) > 0) {
        $r = round(min($g, max(0.0, (float) $hx['expected'] - (float) $hx['payable'])), 2);
        if ($r > 0) { $hx['regularised'] = $r; $hx['payable'] = round((float) $hx['payable'] + $r, 2); } }
      if ($cover && !$hourly) {
        $sc = $cover(max(0.0, round((float) $hx['expected'] - (float) $hx['payable'], 2)));
        if ($sc && $sc['hours'] > 0) { $hx['covered'] = $sc['hours']; $hx['payable'] = round((float) $hx['payable'] + $sc['hours'], 2); } } }
    elseif ($hourly && isset($ov['hours'])) { $hours = round(max(0.0, (float) $ov['hours']), 2); }
    $s = self::compute($calc['comp'], (float) ($calc['wd'] ?? 0), (float) ($calc['unpaid'] ?? 0), $hours, $calc['components'] ?? [], (float) ($calc['reimb'] ?? 0), null, $hx);
    $s['shortage_cover'] = $sc && $sc['hours'] > 0 ? $sc : null;
    return self::applyEdits($s, $edits); }

  /** Apply line overrides (amount or removal, never the reimbursement line) and manual lines, then recompute totals. */
  public static function applyEdits(array $s, array $edits): array {
    $lines = $edits['lines'] ?? []; $manual = $edits['manual'] ?? [];
    foreach (['earnings', 'deductions'] as $side) {
      $out = [];
      foreach ($s[$side] as $l) {
        $code = (string) ($l['code'] ?? ''); $o = $code !== '' && $code !== 'reimb' ? ($lines[$code] ?? null) : null;
        if ($o && !empty($o['removed'])) { continue; }
        if ($o && isset($o['amount'])) { $l = ['name' => $l['name'], 'amount' => round(max(0.0, (float) $o['amount']), 2), 'code' => $code, 'orig' => $l['amount'], 'edited' => true, 'note' => (string) ($o['note'] ?? '')]; }
        $out[] = $l; }
      $s[$side] = $out; }
    foreach ($manual as $m) { $s[($m['kind'] ?? '') === 'deduction' ? 'deductions' : 'earnings'][] = ['name' => (string) $m['name'], 'amount' => round(max(0.0, (float) $m['amount']), 2), 'code' => 'm:'.$m['id'], 'manual' => true, 'type' => (string) ($m['type'] ?? ''), 'note' => (string) ($m['note'] ?? '')]; }
    $sum = static fn (array $rows): float => round(array_sum(array_map(static fn ($l) => (float) $l['amount'], $rows)), 2);
    $by = array_column($s['earnings'], 'amount', 'code');
    $s['base_pay'] = round((float) ($by['base'] ?? 0), 2); $s['overtime_pay'] = round((float) ($by['overtime'] ?? 0), 2);
    $s['gross'] = $sum($s['earnings']); $s['total_deductions'] = $sum($s['deductions']);
    $s['net'] = max(0.0, round($s['gross'] - $s['total_deductions'], 2)); $s['flagged'] = $s['total_deductions'] > $s['gross'];
    $s['edited'] = (bool) ($lines || $manual || array_filter($edits['hours'] ?? [], static fn ($v) => $v !== null));
    return $s; }

  /** Payslip columns of a computed slip (insert / update). */
  public static function slipRow(array $s): array {
    return ['pay_type' => $s['pay_type'], 'rate' => $s['rate'], 'working_days' => $s['working_days'], 'paid_days' => $s['paid_days'], 'unpaid_leave_days' => $s['unpaid_leave_days'], 'worked_hours' => $s['worked_hours'], 'expected_hours' => $s['expected_hours'],
      'payable_hours' => $s['payable_hours'], 'overtime_hours' => $s['overtime_hours'], 'overtime_pay' => $s['overtime_pay'], 'hour_rate' => $s['hour_rate'], 'flex_mode' => $s['flex_mode'],
      'base_pay' => $s['base_pay'], 'earnings' => json_encode($s['earnings'], JSON_UNESCAPED_UNICODE), 'deductions' => json_encode($s['deductions'], JSON_UNESCAPED_UNICODE), 'reimbursement_total' => $s['reimbursement_total'], 'gross' => $s['gross'], 'total_deductions' => $s['total_deductions'], 'net' => $s['net'],
      'shortage_cover' => $s['shortage_cover'] ? json_encode($s['shortage_cover']) : null]; }

  /** Shortage cover callback of one payslip for computeSlip(): recorded ($commit) for drafts; also called with 0 h to release an earlier cover. */
  public static function coverFor(array $calc, int $userId, string $period, bool $commit, bool $hadCover = false): ?callable {
    if (($calc['hx'] ?? null) === null || ($calc['comp']['pay_type'] ?? '') !== 'monthly' || !self::shortageOn()) { return null; }
    $hpd = (float) ($calc['hpd'] ?? 0) ?: (self::hoursPerDay([$userId])[$userId] ?? 8.0);
    return static fn (float $short): ?array => $short > 0.004 || $hadCover ? self::coverShortage($userId, $period, $short, $hpd, $commit) : null; }

  /**
   * (Re)generate all payslips of a draft run from current data. HR edits (manual lines, line and hours overrides) are kept and
   * re-applied unless $discardEdits. Shortages covered by paid leave are recorded again for the run's month (idempotent).
   */
  public static function generate(int $runId, bool $discardEdits = false): array {
    return DB::transaction(static function () use ($runId, $discardEdits): array {
      $run = DB::first('SELECT * FROM payroll_runs WHERE id=? FOR UPDATE', [$runId]);
      if (!$run || $run['status'] !== 'draft') { throw new \DomainException('Payslips can only be generated while the run is a draft.'); }
      [$from, $to] = self::monthRange($run['period_month']);
      $prev = [];
      foreach (DB::all('SELECT id, user_id, edits, shortage_cover, edited_by, edited_at FROM payslips WHERE run_id=?', [$runId]) as $r) { $prev[(int) $r['user_id']] = ['id' => (int) $r['id'], 'edits' => json_decode((string) $r['edits'], true) ?: [], 'cover' => json_decode((string) $r['shortage_cover'], true) ?: null, 'by' => $r['edited_by'], 'at' => $r['edited_at']]; }
      DB::query("UPDATE reimbursements SET payslip_id=NULL WHERE status='approved' AND payslip_id IN (SELECT id FROM payslips WHERE run_id=?)", [$runId]);
      DB::delete('payslips', 'run_id=?', [$runId]);
      $comps = self::effectiveCompensations($from, $to);
      $wd = self::workingDays($from, $to);
      $ids = array_map(static fn ($c) => (int) $c['user_id'], $comps);
      $monthly = array_values(array_map(static fn ($c) => (int) $c['user_id'], array_filter($comps, static fn ($c) => $c['pay_type'] === 'monthly')));
      $hourly = array_values(array_map(static fn ($c) => (int) $c['user_id'], array_filter($comps, static fn ($c) => $c['pay_type'] === 'hourly')));
      $unpaid = self::unpaidLeave($monthly, $from, $to);
      $ownDays = self::workingDaysFor($monthly, $from, $to);
      /* Hours-based pay needs time tracking: hourly pay is capped by the schedule, monthly salary only while "from tracked time" is on. */
      $byHours = array_merge(self::hoursPay() ? $hourly : [], self::trackedSalary() ? $monthly : []);
      $hx = self::hoursBreakdown($byHours, $from, $to);
      $grace = self::monthGrace($monthly, $from);
      $hpd = $byHours ? self::hoursPerDay($byHours) : [];
      $plain = array_values(array_diff($hourly, $byHours));
      $hours = self::approvedHours($plain, $from, $to);
      $global = []; $personal = [];
      if ($ids) {
        foreach (DB::all('SELECT * FROM pay_components WHERE active=1 AND (user_id IS NULL OR user_id IN '.DB::in($ids).") ORDER BY kind, user_id IS NOT NULL, name", $ids) as $c) {
          $c = ['id' => (int) $c['id'], 'user_id' => $c['user_id'], 'name' => $c['name'], 'kind' => $c['kind'], 'calc' => $c['calc'], 'value' => (float) $c['value']];
          if ($c['user_id'] === null) { $global[] = $c; } else { $personal[(int) $c['user_id']][] = $c; } } }
      $claims = [];
      if ($ids && feature_on('reimbursements')) { foreach (DB::all("SELECT id, user_id, amount FROM reimbursements WHERE status='approved' AND payslip_id IS NULL AND expense_date<=? AND user_id IN ".DB::in($ids).' FOR UPDATE', [$to, ...$ids]) as $r) { $claims[(int) $r['user_id']][] = $r; } }
      $total = 0.0; $flagged = 0; $kept = 0; $covered = 0; $now = date('Y-m-d H:i:s'); $done = [];
      foreach ($comps as $c) {
        $u = (int) $c['user_id']; $done[$u] = true;
        $mine = $claims[$u] ?? [];
        $x = $hx[$u] ?? null;
        $calc = ['comp' => ['pay_type' => $c['pay_type'], 'amount' => (float) $c['amount']], 'wd' => $ownDays[$u] ?? $wd, 'unpaid' => $unpaid[$u] ?? 0.0, 'hours' => $x ? (float) $x['worked'] : ($hours[$u] ?? 0.0),
          'components' => array_map(static fn ($k) => array_diff_key($k, ['user_id' => 1]), [...$global, ...($personal[$u] ?? [])]), 'reimb' => array_sum(array_map(static fn ($r) => (float) $r['amount'], $mine)), 'hx' => $x, 'hpd' => $hpd[$u] ?? null,
          'grace' => $x && $c['pay_type'] === 'monthly' ? ($grace[$u] ?? 0.0) : 0.0];
        $edits = $discardEdits ? [] : ($prev[$u]['edits'] ?? []);
        $s = self::computeSlip($calc, $edits, self::coverFor($calc, $u, $run['period_month'], true, !empty($prev[$u]['cover']['hours'])));
        $flagged += (int) $s['flagged']; $kept += (int) $s['edited']; $covered += (int) ($s['shortage_cover'] !== null);
        /* the payslip of a person keeps its id: links in notifications and its history stay valid */
        $keep = $prev[$u]['id'] ?? null;
        $sid = DB::insert('payslips', ($keep ? ['id' => $keep] : []) + ['run_id' => $runId, 'user_id' => $u] + self::slipRow($s) + ['calc' => json_encode($calc, JSON_UNESCAPED_UNICODE), 'edits' => $s['edited'] ? json_encode($edits, JSON_UNESCAPED_UNICODE) : null,
          'edited_by' => $s['edited'] ? ($prev[$u]['by'] ?? null) : null, 'edited_at' => $s['edited'] ? ($prev[$u]['at'] ?? null) : null, 'created_at' => $now]); $sid = $keep ?? $sid;
        if ($mine) { $cid = array_map(static fn ($r) => (int) $r['id'], $mine); DB::query('UPDATE reimbursements SET payslip_id=? WHERE id IN '.DB::in($cid), [$sid, ...$cid]); }
        $total += $s['net']; }
      /* Employees who left the run release the leave that covered their shortage. */
      $released = self::releaseCovers(array_diff_key($prev, $done), $run['period_month']);
      DB::update('payroll_runs', ['working_days' => $wd, 'total_net' => round($total, 2)], 'id=?', [$runId]);
      $discarded = $discardEdits ? count(array_filter($prev, static fn ($p) => $p['edits'])) : 0;
      Audit::log('payroll.run.generate', 'payroll_run', $runId, ['slips' => count($comps), 'total_net' => round($total, 2), 'flagged' => $flagged, 'flex_mode' => $byHours ? self::flexMode() : null, 'overtime' => $byHours ? self::overtimeMultiplier() : null,
        'edits_kept' => $kept, 'edits_discarded' => $discarded, 'shortage_covered' => $covered, 'covers_released' => $released]);
      return ['count' => count($comps), 'total' => round($total, 2), 'flagged' => $flagged, 'kept' => $kept, 'discarded' => $discarded, 'covered' => $covered]; }); }

  /** Release recorded shortage covers ([uid => ['cover' => [...]]]) by recording 0 h for the month. Returns how many were released. */
  private static function releaseCovers(array $rows, string $period): int {
    $rows = array_filter($rows, static fn ($p) => !empty($p['cover']['hours']));
    if (!$rows || !self::shortageOn()) { return 0; }
    $hpd = self::hoursPerDay(array_keys($rows));
    foreach (array_keys($rows) as $u) { self::coverShortage((int) $u, $period, 0.0, $hpd[$u] ?? 8.0, true); }
    return count($rows); }

  /**
   * Hours breakdown of a payslip for display (web and PDF): [[label, value]], empty when pay was not based on hours.
   * Payslips from before the breakdown columns existed fall back to worked/expected hours.
   */
  public static function hoursLines(array $s): array {
    if (($s['expected_hours'] ?? null) === null) { return []; }
    $h = static fn ($x): string => rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.').' h';
    $monthly = $s['pay_type'] !== 'hourly';
    $exp = (float) $s['expected_hours']; $worked = (float) $s['worked_hours'];
    $payable = ($s['payable_hours'] ?? null) !== null ? (float) $s['payable_hours'] : min($worked, $exp);
    $rate = ($s['hour_rate'] ?? null) !== null ? (float) $s['hour_rate'] : ($monthly ? ($exp > 0 ? (float) $s['rate'] / $exp : 0.0) : (float) $s['rate']);
    $ot = (float) ($s['overtime_hours'] ?? 0); $otPay = (float) ($s['overtime_pay'] ?? 0);
    $out = [['Flexible hours', self::FLEX_SHORT[$s['flex_mode'] ?? 'monthly'] ?? self::FLEX_SHORT['monthly']], ['Expected hours', $h($exp)], ['Worked hours (approved)', $h($worked)], ['Payable hours', $h($payable)]];
    if ($sc = self::coverOf($s)) { $out[] = ['Shortage covered by Paid Leave', self::coverLabel($sc)]; }
    if ($ot > 0) { $out[] = ['Overtime hours', $h($ot)]; }
    $out[] = [$monthly ? 'Hourly rate this month' : 'Hourly rate', money(round($rate, 2))];
    $out[] = ['Base pay', money($s['base_pay'])];
    if ($otPay > 0) { $out[] = ['Overtime pay', money($otPay)]; }
    if ($monthly) { $out[] = ['Deduction for missing hours', money(max(0.0, round((float) $s['rate'] - (float) $s['base_pay'], 2)))]; }
    if ($otPay <= 0 && $worked - $payable > 0.004) { $out[] = ['Extra hours (overtime off, not paid)', $h($worked - $payable)]; }
    return $out; }

  /** Shortage cover stored on a payslip row (array or JSON), or null. */
  public static function coverOf(array $s): ?array { $c = $s['shortage_cover'] ?? null; $c = is_array($c) ? $c : json_decode((string) $c, true); return is_array($c) && (float) ($c['hours'] ?? 0) > 0 ? $c : null; }

  /** "1.5 days (12 h)". */
  public static function coverLabel(array $c): string { $n = static fn ($x): string => rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.'); return $n($c['days']).' day'.((float) $c['days'] == 1.0 ? '' : 's').' ('.$n($c['hours']).' h)'; }

  /** Estimate of one employee's base pay for a period with the current settings (compensation page preview). Null without compensation. */
  public static function estimate(array $comp, string $from, string $to): ?array {
    $u = (int) $comp['user_id'];
    $byHours = $comp['pay_type'] === 'hourly' ? self::hoursPay() : self::trackedSalary();
    $x = $byHours ? (self::hoursBreakdown([$u], $from, $to)[$u] ?? null) : null;
    $wd = self::workingDaysFor([$u], $from, $to)[$u] ?? self::workingDays($from, $to);
    $hours = $x ? (float) $x['worked'] : ($comp['pay_type'] === 'hourly' ? (self::approvedHours([$u], $from, $to)[$u] ?? 0.0) : 0.0);
    return self::computeSlip(['comp' => $comp, 'wd' => $wd, 'unpaid' => $comp['pay_type'] === 'hourly' ? 0.0 : (self::unpaidLeave([$u], $from, $to)[$u] ?? 0.0), 'hours' => $hours, 'components' => [], 'reimb' => 0.0, 'hx' => $x]); }

  /** New draft run for "Y-m" with its payslips generated. $auto: created by the monthly scheduler (no user). */
  public static function createRun(string $month, bool $auto = false): int {
    $period = $month.'-01';
    return DB::transaction(static function () use ($period, $auto): int {
      if (DB::value('SELECT id FROM payroll_runs WHERE period_month=?', [$period])) { throw new \DomainException('A payroll run for '.self::monthLabel($period).' already exists.'); }
      $id = DB::insert('payroll_runs', ['period_month' => $period, 'status' => 'draft', 'created_by' => $auto ? null : Auth::id(), 'auto_created' => (int) $auto, 'created_at' => date('Y-m-d H:i:s')]);
      Audit::log('payroll.run.create', 'payroll_run', $id, ['month' => $period] + ($auto ? ['auto' => true] : []));
      self::generate($id);
      return $id; }); }

  /** Draft → Published: locks the run, makes payslips visible and notifies each employee (again after a reopen: "updated"). */
  public static function finalize(int $runId): int {
    [$run, $list] = DB::transaction(static function () use ($runId): array {
      $run = DB::first('SELECT * FROM payroll_runs WHERE id=? FOR UPDATE', [$runId]);
      if (!$run || $run['status'] !== 'draft') { throw new \DomainException('Only draft runs can be finalized.'); }
      $slips = DB::all('SELECT id, user_id FROM payslips WHERE run_id=?', [$runId]);
      if (!$slips) { throw new \DomainException('This run has no payslips. Add compensation records and regenerate first.'); }
      $now = date('Y-m-d H:i:s');
      DB::update('payroll_runs', ['status' => 'finalized', 'finalized_by' => Auth::id(), 'finalized_at' => $now, 'notified_at' => $now], 'id=?', [$runId]);
      Audit::log('payroll.run.finalize', 'payroll_run', $runId, ['slips' => count($slips), 'total_net' => (float) $run['total_net'], 'edited' => (int) DB::value('SELECT COUNT(*) FROM payslips WHERE run_id=? AND edits IS NOT NULL', [$runId]), 'republished' => $run['reopened_at'] !== null]);
      return [$run, $slips]; });
    $label = self::monthLabel($run['period_month']);
    $again = $run['notified_at'] !== null;
    foreach ($list as $s) { Notify::user((int) $s['user_id'], $again ? "Your payslip for $label was updated" : "Your payslip for $label is ready", $again ? 'HR corrected and republished your payslip. Open it to see the current figures.' : 'Your payslip has been published. You can view and download it any time.', '/payslips/'.$s['id'], true, 'wallet'); }
    return count($list); }

  /** Published → Draft so HR can edit again; refused once the run is marked paid. Employees stop seeing the payslips until it is republished. */
  public static function reopen(int $runId, string $reason): void {
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) { throw new \DomainException('Give a reason for reopening this run (at least 3 characters).'); }
    DB::transaction(static function () use ($runId, $reason): void {
      $run = DB::first('SELECT * FROM payroll_runs WHERE id=? FOR UPDATE', [$runId]);
      if (!$run) { throw new \DomainException('Payroll run not found.'); }
      if ($run['status'] === 'paid') { throw new \DomainException('This run is marked as paid, so it can no longer be reopened. Record corrections in the next run.'); }
      if ($run['status'] !== 'finalized') { throw new \DomainException('Only a published run can be reopened.'); }
      DB::update('payroll_runs', ['status' => 'draft', 'reopened_by' => Auth::id(), 'reopened_at' => date('Y-m-d H:i:s'), 'finalized_by' => null, 'finalized_at' => null], 'id=?', [$runId]);
      Audit::log('payroll.run.reopen', 'payroll_run', $runId, ['reason' => mb_substr($reason, 0, 500), 'month' => $run['period_month'], 'finalized_at' => $run['finalized_at'], 'notified_at' => $run['notified_at'], 'total_net' => (float) $run['total_net']]); }); }

  public static function markPaid(int $runId): int {
    return DB::transaction(static function () use ($runId): int {
      $run = DB::first('SELECT * FROM payroll_runs WHERE id=? FOR UPDATE', [$runId]);
      if (!$run || $run['status'] !== 'finalized') { throw new \DomainException('Only finalized runs can be marked as paid.'); }
      DB::update('payroll_runs', ['status' => 'paid'], 'id=?', [$runId]);
      $n = DB::query("UPDATE reimbursements SET status='paid' WHERE status='approved' AND payslip_id IN (SELECT id FROM payslips WHERE run_id=?)", [$runId])->rowCount();
      Audit::log('payroll.run.paid', 'payroll_run', $runId, ['reimbursements_paid' => $n]);
      return $n; }); }

  /** Delete a draft run; leave that covered shortages in it is released (recorded again as 0 h for the month). */
  public static function deleteRun(int $runId): void {
    DB::transaction(static function () use ($runId): void {
      $run = DB::first('SELECT * FROM payroll_runs WHERE id=? FOR UPDATE', [$runId]);
      if (!$run || $run['status'] !== 'draft') { throw new \DomainException('Only draft runs can be deleted.'); }
      $covers = [];
      foreach (DB::all('SELECT user_id, shortage_cover FROM payslips WHERE run_id=? AND shortage_cover IS NOT NULL', [$runId]) as $r) { $covers[(int) $r['user_id']] = ['cover' => json_decode((string) $r['shortage_cover'], true)]; }
      $released = self::releaseCovers($covers, $run['period_month']);
      DB::query("UPDATE reimbursements SET payslip_id=NULL WHERE status='approved' AND payslip_id IN (SELECT id FROM payslips WHERE run_id=?)", [$runId]);
      DB::delete('payroll_runs', 'id=?', [$runId]);
      Audit::log('payroll.run.delete', 'payroll_run', $runId, ['month' => $run['period_month'], 'covers_released' => $released]); }); }

  /** Month the next run should cover: the month after the latest run, or the current month. */
  public static function nextRunMonth(): string {
    $last = DB::value('SELECT MAX(period_month) FROM payroll_runs');
    return $last ? date('Y-m-01', strtotime($last.' +1 month')) : date('Y-m-01'); }

  /** Cron: on the 25th remind payroll managers to prepare the current month's run when none exists yet. */
  public static function reminder(): string {
    $month = date('Y-m-01');
    if (DB::value('SELECT id FROM payroll_runs WHERE period_month=?', [$month])) { return 'run exists'; }
    $label = self::monthLabel($month);
    $users = \Core\Gate::usersWith('payroll.manage');
    $body = self::autoDraftOn() ? "No payroll run exists for $label yet. A draft is created automatically on ".date('j F', strtotime($month.' +1 month')).', or create it now to review payslips earlier.' : "No payroll run exists for $label yet. Create the draft run so payslips are ready before month end.";
    foreach ($users as $u) { Notify::user((int) $u['id'], "Prepare payroll for $label", $body, '/payroll', true, 'wallet'); }
    return 'notified '.count($users); }

  public static function autoDraftOn(): bool { return Settings::bool('payroll.auto_draft', true); }

  /**
   * Cron (1st of each month): create the draft run for the previous month when none exists, generate its payslips and tell the people who may
   * edit them (payroll.manage, plus managers with payroll.payslips.edit for the payslips of their team). Employees are not notified and cannot
   * see the payslips until HR finalizes the run. Never touches an existing run, so HR edits are never regenerated. $today is for tests.
   */
  public static function autoDraft(?string $today = null): string {
    if (!self::autoDraftOn()) { return 'off'; }
    $period = date('Y-m-01', strtotime(date('Y-m-01', $today ? strtotime($today) : time()).' -1 month'));
    if (DB::value('SELECT id FROM payroll_runs WHERE period_month=?', [$period])) { return 'run exists'; }
    [$from, $to] = self::monthRange($period);
    if (!self::effectiveCompensations($from, $to)) { return 'no compensation set up'; }
    try { $id = self::createRun(substr($period, 0, 7), true); }
    catch (\DomainException $e) { return $e->getMessage(); }
    $label = self::monthLabel($period);
    $slips = DB::pairs('SELECT id, user_id FROM payslips WHERE run_id=?', [$id]);
    $n = count($slips); $url = '/payroll/runs/'.$id; $told = [];
    foreach (\Core\Gate::usersWith('payroll.manage') as $u) {
      $told[(int) $u['id']] = true;
      Notify::user((int) $u['id'], "Draft payroll for $label is ready to review", "Payslips for $n employee".($n === 1 ? ' were' : 's were').' generated automatically. Review and edit them, then Finalize and notify employees. Employees cannot see them until then.', $url, true, 'wallet'); }
    $mine = [];
    foreach (DB::all('SELECT id, manager_id FROM users WHERE manager_id IS NOT NULL AND id IN '.DB::in(array_values($slips) ?: [0]), array_values($slips) ?: [0]) as $r) { if ((int) $r['manager_id'] !== (int) $r['id']) { $mine[(int) $r['manager_id']] = ($mine[(int) $r['manager_id']] ?? 0) + 1; } }
    foreach (\Core\Gate::usersWith('payroll.payslips.edit') as $u) {
      $k = (int) $u['id'];
      if (isset($told[$k]) || empty($mine[$k])) { continue; }
      $told[$k] = true;
      Notify::user($k, "Review draft payslips of your team for $label", 'Draft payslips of '.$mine[$k].' '.($mine[$k] === 1 ? 'person' : 'people').' in your team are ready. Review and edit them before HR finalizes the run and notifies employees.', $url, true, 'wallet'); }
    return "created $label draft with $n payslips, notified ".count($told); }

  /** Amount in words, e.g. "Rupees Forty-Five Thousand Two Hundred and Fifty Paise Only". Indian grouping for INR. */
  public static function inWords(float $amount): string {
    $code = strtoupper((string) Settings::get('general.currency_code', 'INR'));
    $indian = $code === 'INR';
    [$major, $minor] = $indian ? ['Rupees', 'Paise'] : [$code, 'Cents'];
    $n = (int) floor(round($amount, 2)); $f = (int) round((round($amount, 2) - $n) * 100);
    $w = $major.' '.self::words($n, $indian);
    if ($f > 0) { $w .= ' and '.self::words($f, $indian).' '.$minor; }
    return $w.' Only'; }

  private static function words(int $n, bool $indian): string {
    static $ones = ['Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    static $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    if ($n < 20) { return $ones[$n]; }
    if ($n < 100) { return $tens[intdiv($n, 10)].($n % 10 ? '-'.$ones[$n % 10] : ''); }
    if ($n < 1000) { return $ones[intdiv($n, 100)].' Hundred'.($n % 100 ? ' '.self::words($n % 100, $indian) : ''); }
    $scale = $indian ? [10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand'] : [1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'];
    foreach ($scale as $v => $l) { if ($n >= $v) { return self::words(intdiv($n, $v), $indian).' '.$l.($n % $v ? ' '.self::words($n % $v, $indian) : ''); } }
    return (string) $n; } }
