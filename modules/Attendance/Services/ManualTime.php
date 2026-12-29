<?php
namespace Modules\Attendance\Services;
use Core\{Audit, DB, Gate, Notify};

/**
 * Monthly limit on manually added time (Settings › Attendance › Manual time: attendance.manual_limit_hours, 0 = no limit).
 * A manual entry a person adds or edits for themselves that takes their manual time of that calendar month over the limit is
 * saved as 'pending': it is not counted (timesheet totals, attendance, project time, payroll) until a project manager of
 * the entry's project, the person's reviewer (attendance.timesheets.approve in their team), HR or a super admin approves it.
 * Rejected time stays out, like any rejected entry. Time HR adds for someone else is approved at once.
 */
final class ManualTime {
  /** The limit in seconds; 0 = no limit. */
  public static function limit(): int { return (int) round(max(0.0, (float) setting('attendance.manual_limit_hours', 0)) * 3600); }

  /** [first day, first day of next month] of the month of $date. */
  private static function month(string $date): array { $m = substr($date, 0, 7).'-01'; return [$m.' 00:00:00', date('Y-m-01', strtotime($m.' +1 month')).' 00:00:00']; }

  /** Manual seconds of $uid in the month of $date that count against the limit (approved or pending), without entry $ignore. */
  public static function used(int $uid, string $date, int $ignore = 0): int {
    [$f, $t] = self::month($date);
    return (int) DB::value("SELECT COALESCE(SUM(duration_seconds),0) FROM time_entries WHERE user_id=? AND source='manual' AND status IN ('approved','pending') AND started_at>=? AND started_at<? AND id<>?", [$uid, $f, $t, $ignore]); }

  /** 'pending' when $secs more manual time on $date takes the month over the limit, else 'approved'. */
  public static function status(int $uid, string $date, int $secs, int $ignore = 0): string {
    $lim = self::limit();
    return $lim && self::used($uid, $date, $ignore) + $secs > $lim ? 'pending' : 'approved'; }

  /** Text for the person after saving: how the limit was applied. */
  public static function note(int $uid, string $date): string {
    $lim = self::limit();
    return 'It takes your manual time for '.date('F', strtotime($date)).' to '.hours(self::used($uid, $date)).', over the monthly limit of '.hours($lim).', so it counts once it is approved. Your project manager, reviewer or HR has been asked.'; }

  /** May $u approve or reject pending manual entries of others at all (shows the Approvals tab)? */
  public static function approver(array $u): bool {
    return Team::seesAll($u) || Gate::allows('attendance.timesheets.approve', $u) || (feature_on('projects') && (bool) DB::value('SELECT 1 FROM projects WHERE manager_id=? LIMIT 1', [$u['id']])); }

  /** [sql, params]: pending entries (alias te, with projects p joined on the entry's own or its task's project) $u may decide, never their own. */
  public static function scope(array $u): array {
    $sql = "te.status='pending' AND te.user_id<>?"; $p = [(int) $u['id']];
    if (Team::seesAll($u)) { return [$sql, $p]; }
    $or = []; $op = [];
    if (feature_on('projects')) { $or[] = 'p.manager_id=?'; $op[] = (int) $u['id']; }
    if (Gate::allows('attendance.timesheets.approve', $u)) { [$w, $wp] = Team::where($u, 'te.user_id'); $or[] = $w; array_push($op, ...$wp); }
    return $or ? [$sql.' AND ('.implode(' OR ', $or).')', [...$p, ...$op]] : [$sql.' AND 1=0', $p]; }

  /** FROM part shared by the list and the count. */
  public const FROM = ' FROM time_entries te JOIN users u ON u.id=te.user_id LEFT JOIN tasks t ON t.id=te.task_id LEFT JOIN projects p ON p.id=COALESCE(te.project_id, t.project_id)';

  /** Pending entries $u may decide (Approvals badge). */
  public static function count(array $u): int {
    if (!self::approver($u)) { return 0; }
    [$w, $p] = self::scope($u);
    return (int) DB::value('SELECT COUNT(*)'.self::FROM.' WHERE '.$w, $p); }

  /** May $u decide this entry? */
  public static function canDecide(array $u, array $e): bool {
    if ($e['status'] !== 'pending' || (int) $e['user_id'] === (int) $u['id']) { return false; }
    if (Team::seesAll($u) || Timesheets::canReview($u, (int) $e['user_id'])) { return true; }
    if (!feature_on('projects')) { return false; }
    $pid = $e['project_id'] ? (int) $e['project_id'] : ($e['task_id'] ? (int) DB::value('SELECT project_id FROM tasks WHERE id=?', [$e['task_id']]) : 0);
    return $pid && (int) DB::value('SELECT manager_id FROM projects WHERE id=?', [$pid]) === (int) $u['id']; }

  private static function waiting(array $e): void { if ($e['status'] !== 'pending') { throw \Core\AlreadyDone::by('time entry', $e['status'] === 'rejected' ? 'rejected' : 'approved', $e['reviewed_by'] ?? null, $e['reviewed_at'] ?? null); } }

  /** Approve ($to 'approved') or reject ($to 'rejected', reason required) a pending manual entry; the owner is told. */
  public static function decide(array $by, int $id, string $to, ?string $note = null): array {
    if (!in_array($to, ['approved', 'rejected'], true)) { throw new \DomainException('Choose approve or reject.'); }
    $e = DB::first('SELECT * FROM time_entries WHERE id=? LIMIT 1', [$id]) ?? throw new \DomainException('Time entry not found.');
    self::waiting($e);
    if (!self::canDecide($by, $e)) { Audit::log('access.denied', 'time_entry', $id, ['area' => 'time.manual_approval'], (int) $by['id']); throw new \DomainException('You cannot approve this time entry.'); }
    $d = substr($e['started_at'], 0, 10);
    if (Timesheets::payrollLocked($d)) { throw new \DomainException('Payroll for that month is finalized, so its time can no longer change.'); }
    $note = trim((string) $note);
    if ($to === 'rejected' && $note === '') { throw new \DomainException('Add a reason so the employee knows why.'); }
    $uid = (int) $e['user_id'];
    DB::transaction(static function () use ($id, $to, $note, $by, $uid, $d): void {
      AttendanceService::lock($uid);
      self::waiting(DB::first('SELECT * FROM time_entries WHERE id=? FOR UPDATE', [$id]) ?? throw new \DomainException('Time entry not found.')); /* two approvers at once: the first one decides */
      DB::update('time_entries', ['status' => $to, 'review_note' => $note !== '' ? mb_substr($note, 0, 500) : null, 'reviewed_by' => (int) $by['id'], 'reviewed_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      Timesheets::sync($uid, TimeService::weekStart($d));
      AttendanceService::resync($uid, $d); });
    Audit::log('time.manual_'.($to === 'approved' ? 'approve' : 'reject'), 'time_entry', $id, ['user_id' => $uid, 'date' => $d, 'seconds' => (int) $e['duration_seconds'], 'note' => $note ?: null], (int) $by['id']);
    $what = 'Your manual time on '.fdate($d).' ('.hours((int) $e['duration_seconds']).')';
    Notify::user($uid, $to === 'approved' ? 'Manual time approved' : 'Manual time rejected', $what.' was '.$to.' by '.$by['name'].($to === 'rejected' ? ': '.$note : '. It now counts in your timesheet.'), '/time/daily?date='.$d, $to === 'rejected', $to === 'approved' ? 'check-circle' : 'alert');
    return $e; }

  /** Ask the people who can decide: the project manager, the person's manager, and HR (attendance.manage). One notification each. */
  public static function ask(array $owner, int $id, array $row): void {
    $ids = [];
    $pid = $row['project_id'] ? (int) $row['project_id'] : ($row['task_id'] ? (int) DB::value('SELECT project_id FROM tasks WHERE id=?', [$row['task_id']]) : 0);
    if ($pid && feature_on('projects') && ($pm = (int) DB::value('SELECT manager_id FROM projects WHERE id=?', [$pid]))) { $ids[] = $pm; }
    if (!empty($owner['manager_id'])) { $ids[] = (int) $owner['manager_id']; }
    foreach (Gate::usersWith('attendance.manage') as $h) { $ids[] = (int) $h['id']; }
    $d = substr($row['started_at'], 0, 10);
    foreach (array_diff(array_unique($ids), [(int) $owner['id'], 0]) as $to) {
      Notify::user($to, 'Manual time to approve: '.$owner['name'], $owner['name'].' added '.hours((int) $row['duration_seconds']).' of manual time on '.fdate($d).', over the monthly limit of '.hours(self::limit()).'. Approve or reject it.', '/time/approvals', true, 'clock'); } } }
