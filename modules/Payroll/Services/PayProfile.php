<?php
namespace Modules\Payroll\Services;
use Core\{Auth, DB, Gate, Modules};

/** What the Salary section of a person shows: everything for payroll roles, current pay and published payslips for the person. */
final class PayProfile {
  public static function manages(): bool { return Gate::allows('payroll.compensation.manage'); }

  /** Where someone's pay is managed: the Salary section of the employee page, or the payroll page for roles without access to HR records. */
  public static function path(int $id): string { return feature_on('employees') && Modules::enabled('hr') && (Gate::allows('hr.employees.view') || ($id === Auth::id() && Gate::allows('hr.directory.view'))) ? '/hr/employees/'.$id.'?tab=salary' : '/payroll/employees/'.$id; }

  /** Work schedules from HR (hours/day, weekly off days), empty when HR is unavailable. */
  public static function schedules(array $ids): array {
    $cls = 'Modules\\Hr\\Services\\LeaveService';
    if (!$ids || !Modules::enabled('hr') || !class_exists($cls) || !method_exists($cls, 'schedules')) { return []; }
    try { return $cls::schedules($ids); } catch (\Throwable $e) { error_log('Payroll: schedules unavailable: '.$e->getMessage()); return []; } }

  private static function slips(int $id, bool $drafts): array { return DB::all('SELECT s.id, s.net, s.gross, r.period_month, r.status FROM payslips s JOIN payroll_runs r ON r.id=s.run_id WHERE s.user_id=?'.($drafts ? '' : " AND r.status IN ('finalized','paid')").' ORDER BY r.period_month DESC LIMIT 6', [$id]); }

  /** For someone who cannot change pay: the current rate and recent payslips. */
  public static function own(int $id): array {
    return ['current' => DB::first('SELECT pay_type, amount, effective_from FROM compensations WHERE user_id=? AND effective_from<=CURDATE() ORDER BY effective_from DESC, id DESC LIMIT 1', [$id]), 'slips' => self::slips($id, Gate::allows('payroll.manage'))]; }

  public static function data(int $id): array {
    $history = DB::all('SELECT c.*, u.name AS creator FROM compensations c LEFT JOIN users u ON u.id=c.created_by WHERE c.user_id=? ORDER BY c.effective_from DESC, c.id DESC', [$id]);
    $current = null; $days = null; $est = null;
    foreach ($history as $h) { if ($h['effective_from'] <= date('Y-m-d')) { $current = $h; break; } }
    $sched = self::schedules([$id])[$id] ?? null;
    if ($sched) { $cls = 'Modules\\Hr\\Services\\LeaveService'; $days = ['own' => $cls::workingDaysFor($id, date('Y-m-01'), date('Y-m-t')), 'company' => $cls::workingDays(date('Y-m-01'), date('Y-m-t'))]; }
    if ($current) { try { $est = PayrollService::estimate($current, date('Y-m-01'), date('Y-m-t')); } catch (\Throwable $e) { error_log('Payroll: estimate failed: '.$e->getMessage()); } }
    return ['history' => $history, 'current' => $current, 'grace' => PayrollService::graceSetting($id), 'personal' => DB::all('SELECT * FROM pay_components WHERE user_id=? ORDER BY kind, name', [$id]),
      'global' => DB::all('SELECT * FROM pay_components WHERE user_id IS NULL AND active=1 ORDER BY kind, name'), 'slips' => self::slips($id, true), 'sched' => $sched, 'days' => $days, 'est' => $est]; } }
