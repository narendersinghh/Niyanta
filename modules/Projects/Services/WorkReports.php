<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, Gate, Notify, ValidationException, Validator};

/** Work reports shared by the full form (WorkReportController) and the day update (DayUpdate): who may review, the rules, saving and telling the reviewer. */
final class WorkReports {
  /** SQL restricting work_reports w (joined to users a) to reports $u may review: [sql, params]. */
  public static function scope(array $u): array {
    $uid = (int) $u['id'];
    if (!Gate::allows('projects.reports.approve', $u)) { return ['0=1', []]; }
    if (ProjectAccess::unrestricted($u)) { return ['w.user_id<>?', [$uid]]; }
    return ['w.user_id<>? AND (a.manager_id=? OR w.project_id IN (SELECT id FROM projects WHERE manager_id=?) OR w.user_id IN (SELECT pm.user_id FROM project_members pm JOIN projects mp ON mp.id=pm.project_id WHERE mp.manager_id=?))', [$uid, $uid, $uid, $uid]]; }

  /** [start, end] for a report type and chosen start date. */
  public static function period(string $type, string $start): array {
    if ($type === 'weekly') { $s = date('Y-m-d', strtotime('monday this week', strtotime($start))); return [$s, date('Y-m-d', strtotime($s.' +6 days'))]; }
    return [$start, $start]; }

  /**
   * Check and save a report of $u from form input ($old: the report being changed, null = a new one) and tell the reviewer about a new or corrected one.
   * $reviewer: told when $u has no reporting manager and the report names no project. Returns the report id.
   */
  public static function save(array $u, array $in, ?array $old = null, int $reviewer = 0): int {
    $uid = (int) $u['id']; $id = $old ? (int) $old['id'] : null;
    $d = Validator::make($in, ['type' => 'required|in:daily,weekly', 'period_start' => 'required|date', 'project_id' => 'nullable|integer', 'summary' => 'required|max:5000', 'accomplishments' => 'nullable|max:10000', 'blockers' => 'nullable|max:5000', 'next_steps' => 'nullable|max:5000', 'hours' => 'nullable|numeric|min:0|max:'.(($in['type'] ?? '') === 'weekly' ? 168 : 24)], ['period_start' => 'Date', 'project_id' => 'Project']);
    [$d['period_start'], $d['period_end']] = self::period($d['type'], $d['period_start']);
    if ($d['period_start'] > date('Y-m-d', strtotime('+1 day'))) { throw new ValidationException(['period_start' => 'You cannot report on a future period.']); }
    if (!feature_on('projects')) { $d['project_id'] = null; }
    if ($d['project_id'] && !ProjectAccess::canSee($u, (int) $d['project_id'])) { throw new ValidationException(['project_id' => 'Project is invalid.']); }
    $new = DB::transaction(static function () use ($uid, $id, $d, $old): int {
      DB::value('SELECT id FROM users WHERE id=? FOR UPDATE', [$uid]); /* one at a time per person: a second click must not send a second report */
      $dup = DB::value('SELECT id FROM work_reports WHERE user_id=? AND type=? AND period_start=? AND (project_id <=> ?)'.($id ? ' AND id<>?' : '').' LIMIT 1', [$uid, $d['type'], $d['period_start'], $d['project_id'], ...($id ? [$id] : [])]);
      if ($dup) { throw new ValidationException(['period_start' => 'You already submitted a '.$d['type'].' report for this period'.($d['project_id'] ? ' and project' : '').'.']); }
      if (!$id) { return DB::insert('work_reports', $d + ['user_id' => $uid, 'status' => 'submitted', 'created_at' => date('Y-m-d H:i:s')]); }
      DB::update('work_reports', $d + ['status' => 'submitted', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => $old['status'] === 'rejected' ? $old['review_note'] : null], 'id=?', [$id]);
      return $id; });
    if ($id) { Audit::log('projects.report.update', 'work_report', $id, ['resubmitted' => $old['status'] === 'rejected']); }
    else { Audit::log('projects.report.submit', 'work_report', $new, ['type' => $d['type'], 'period' => $d['period_start']]); }
    if (!$id || $old['status'] === 'rejected') { self::notifyReviewer($u, $new, $d, $reviewer); }
    return $new; }

  /** Tell the reviewer (reporting manager, else the project manager) a report is waiting. */
  private static function notifyReviewer(array $u, int $id, array $d, int $else): void {
    $to = (int) ($u['manager_id'] ?? 0) ?: (int) ($d['project_id'] ? DB::value('SELECT manager_id FROM projects WHERE id=?', [$d['project_id']]) : $else);
    if ($to && $to !== (int) $u['id']) { Notify::user($to, $u['name'].' submitted a '.$d['type'].' work report', fdate($d['period_start']).($d['type'] === 'weekly' ? ' – '.fdate($d['period_end']) : '').': '.str_limit(self::line($d['summary']), 120), '/work-reports/'.$id, false, 'clipboard'); } }

  /** Lines of a text without their bullets. */
  public static function lines(?string $s): array { return array_values(array_filter(array_map(static fn ($l) => ltrim(trim($l), "-*• \t"), preg_split('/\r?\n/', (string) $s)), static fn ($l) => $l !== '')); }

  /** A text of several lines or bullets as one line (lists, notifications). */
  public static function line(?string $s): string { return trim((string) preg_replace(['/^\s*[-*•]\s+/u', '/\s*\R\s*(?:[-*•]\s+)?/u'], ['', ' · '], trim((string) $s)), ' ·'); } }
