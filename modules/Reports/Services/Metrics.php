<?php
namespace Modules\Reports\Services;
use Core\DB;

/**
 * The numbers behind the reports. Every method is one grouped query for the whole list (never one per person); a detail page passes a
 * single id to the same methods. Time and task rules follow the rest of the app: rejected and pending time never counts, running timers
 * count up to now, projects under an inactive client are not open work.
 */
final class Metrics {
  /** Open project: active or on hold, its client not inactive (aliases p projects, c clients). */
  public const OPEN = "(p.status IN ('active','on_hold') AND (c.id IS NULL OR c.status<>'inactive'))";
  /** Client log types that are contact with the client (not automatic entries or internal notes). */
  public const CONTACT = "('meeting','call','discussion','email','report','requirement','follow_up')";

  /** The attendance module's own expression for seconds of an entry (a running one counts up to now). */
  private static function secs(): string { return \Modules\Attendance\Services\TimeService::secondsSql('te.'); }

  /**
   * Who manages which project: its project manager, or, when a project has none, the managers of its client. [sql, params], columns uid, pid.
   */
  public static function own(?int $uid = null): array {
    $sql = 'SELECT p.manager_id AS uid, p.id AS pid FROM projects p WHERE '.($uid ? 'p.manager_id=?' : 'p.manager_id IS NOT NULL'); $a = $uid ? [$uid] : [];
    if (feature_on('clients')) { $sql .= ' UNION ALL SELECT cm.user_id AS uid, p.id AS pid FROM projects p JOIN client_managers cm ON cm.client_id=p.client_id WHERE p.manager_id IS NULL'.($uid ? ' AND cm.user_id=?' : ''); if ($uid) { $a[] = $uid; } }
    return [$sql, $a]; }

  /** Seven counters over a due date / completion pair; $open is the SQL condition for "still counts as open work". Same order of params as taskParams(). */
  private static function taskCols(string $t, string $open): string {
    $late = "$t.status='done' AND $t.completed_at IS NOT NULL AND DATE($t.completed_at)>$t.due_date"; $not = "$t.status<>'done' AND $open";
    return "SUM($not) AS open_n, SUM($not AND $t.due_date<?) AS overdue, SUM($t.status='done' AND $t.completed_at>=? AND $t.completed_at<?) AS done, SUM($t.status='done' AND $t.completed_at>=? AND $t.completed_at<?) AS done_prev,
      SUM($t.status='done' AND $t.due_date BETWEEN ? AND ?) AS due_done, SUM($late AND $t.due_date BETWEEN ? AND ?) AS late, SUM($not AND $t.due_date<? AND $t.due_date BETWEEN ? AND ?) AS missed,
      SUM($t.status='done' AND $t.due_date BETWEEN ? AND ?) AS due_done_prev, SUM($late AND $t.due_date BETWEEN ? AND ?) AS late_prev, SUM($not AND $t.due_date<? AND $t.due_date BETWEEN ? AND ?) AS missed_prev"; }
  private static function taskParams(Period $p): array {
    [$a, $b, $c, $d] = $p->bounds(); $cur = [$p->from, $p->end]; $prev = [$p->prevFrom, $p->prevEnd]; $t = $p->today;
    return [$t, $a, $b, $c, $d, ...$cur, ...$cur, $t, ...$cur, ...$prev, ...$prev, $t, ...$prev]; }
  /** Only rows that can count: open ones, finished since the previous range began, or due in either range. */
  private static function taskLimit(string $t): string { return "($t.status<>'done' OR $t.completed_at>=? OR $t.due_date BETWEEN ? AND ?)"; }

  /** Clean integers plus the derived numbers: ontime, judged (tasks due that are finished or already late) and the on-time rate, now and before. */
  public static function tally(?array $r): array {
    $r = array_map('intval', $r ?? []) + array_fill_keys(['open_n', 'overdue', 'done', 'done_prev', 'due_done', 'late', 'missed', 'due_done_prev', 'late_prev', 'missed_prev'], 0);
    $rate = static fn (string $x): array => [$r['due_done'.$x] - $r['late'.$x], $j = $r['due_done'.$x] + $r['missed'.$x], $j ? (int) round(100 * ($r['due_done'.$x] - $r['late'.$x]) / $j) : null];
    [$on, $j, $pc] = $rate(''); [$op, $jp, $pp] = $rate('_prev');
    return ['open' => $r['open_n'], 'overdue' => $r['overdue'], 'done' => $r['done'], 'done_prev' => $r['done_prev'], 'ontime' => $on, 'late' => $r['late'], 'missed' => $r['missed'], 'judged' => $j, 'rate' => $pc, 'ontime_prev' => $op, 'judged_prev' => $jp, 'rate_prev' => $pp]; }

  /** Rows of a grouped query as [k => row]. */
  private static function keyed(string $sql, array $a): array { $out = []; foreach (DB::all($sql, $a) as $r) { $k = (int) $r['k']; unset($r['k']); $out[$k] = $r; } return $out; }

  /** Project task counters grouped by $key: [key => tally]. $join may add tables after tasks t, projects p, clients c. */
  public static function tasks(Period $p, string $key, string $join = '', array $joinArgs = [], string $where = '1=1', array $args = []): array {
    $cols = self::taskCols('t', self::OPEN);
    return array_map([self::class, 'tally'], self::keyed("SELECT $key AS k, $cols FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN clients c ON c.id=p.client_id $join WHERE ".self::taskLimit('t')." AND $where GROUP BY k",
      [...self::taskParams($p), ...$joinArgs, $p->bounds()[2], $p->prevFrom, $p->end, ...$args])); }

  /** Tasks and to-dos per person (either feature may be off): [user id => tally]. Only counts leave this method, never to-do titles. */
  public static function people(Period $p, ?int $uid = null): array {
    $parts = [];
    if (feature_on('projects')) { $parts[] = ['SELECT t.assignee_id AS k, '.self::taskCols('t', self::OPEN).' FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN clients c ON c.id=p.client_id WHERE t.assignee_id'.($uid ? '=?' : ' IS NOT NULL').' AND '.self::taskLimit('t').' GROUP BY t.assignee_id']; }
    if (feature_on('todos')) { $parts[] = ['SELECT t.assignee_id AS k, '.self::taskCols('t', '1=1').' FROM todos t WHERE t.assignee_id'.($uid ? '=?' : ' IS NOT NULL').' AND '.self::taskLimit('t').' GROUP BY t.assignee_id']; }
    if (!$parts) { return []; }
    $sum = []; $args = [];
    foreach ($parts as [$sql]) { array_push($args, ...self::taskParams($p), ...($uid ? [$uid] : []), ...[$p->bounds()[2], $p->prevFrom, $p->end]); }
    foreach (DB::all(implode(' UNION ALL ', array_column($parts, 0)), $args) as $r) { $k = (int) $r['k']; unset($r['k']); foreach ($r as $c => $v) { $sum[$k][$c] = ($sum[$k][$c] ?? 0) + (int) $v; } }
    return array_map([self::class, 'tally'], $sum); }

  /** Tracked seconds in the range and the one before, grouped by $key: [key => ['cur','prev']]. $join comes after time_entries te and its task t. */
  public static function hours(Period $p, string $key, string $join = '', array $joinArgs = [], string $where = '1=1', array $args = []): array {
    [$a, $b, $c, $d] = $p->bounds(); $s = self::secs();
    return array_map(static fn ($r) => ['cur' => (int) $r['cur'], 'prev' => (int) $r['prev']], self::keyed("SELECT $key AS k, SUM(CASE WHEN te.started_at>=? AND te.started_at<? THEN $s ELSE 0 END) AS cur, SUM(CASE WHEN te.started_at>=? AND te.started_at<? THEN $s ELSE 0 END) AS prev
      FROM time_entries te LEFT JOIN tasks t ON t.id=te.task_id $join WHERE te.status NOT IN ('rejected','pending') AND te.started_at>=? AND te.started_at<? AND $where GROUP BY k", [$a, $b, $c, $d, ...$joinArgs, $c, $b, ...$args])); }

  /** Open project counts and average progress grouped by $key ($from: a projects p query part with clients c joined). */
  public static function projects(Period $p, string $key, string $join = '', array $joinArgs = [], string $where = '1=1', array $args = []): array {
    return array_map(static fn ($r) => array_map('intval', $r), self::keyed("SELECT $key AS k, SUM(p.status='active') AS active, SUM(p.status='on_hold') AS on_hold, SUM(p.status='active' AND p.deadline IS NOT NULL AND p.deadline<?) AS overdue, COUNT(*) AS open_n, ROUND(AVG(p.progress)) AS progress
      FROM projects p LEFT JOIN clients c ON c.id=p.client_id $join WHERE ".self::OPEN." AND $where GROUP BY k", [$p->today, ...$joinArgs, ...$args])); }

  /** Meetings per person (who planned it or was invited and did not decline, each meeting once): held in the range, before it, and still to come. */
  public static function meetings(Period $p, string $now, ?int $uid = null): array {
    [$a, $b, $c, $d] = $p->bounds(); $ok = "a.type='meeting' AND COALESCE(a.meeting_status,'')<>'cancelled' AND a.occurred_at>=?";
    return array_map(static fn ($r) => array_map('intval', $r), self::keyed("SELECT x.uid AS k, SUM(x.dt>=? AND x.dt<? AND x.dt<=?) AS held, SUM(x.dt>=? AND x.dt<?) AS prev, SUM(x.dt>?) AS planned FROM (
      SELECT a.id, a.user_id AS uid, a.occurred_at AS dt FROM client_activities a WHERE $ok AND a.user_id".($uid ? '=?' : ' IS NOT NULL')."
      UNION SELECT a.id, ma.user_id AS uid, a.occurred_at AS dt FROM client_activities a JOIN meeting_attendees ma ON ma.activity_id=a.id WHERE $ok AND COALESCE(ma.response,'')<>'no' AND ma.user_id".($uid ? '=?' : ' IS NOT NULL').') x GROUP BY x.uid',
      [$a, $b, $now, $c, $d, $now, $c, ...($uid ? [$uid] : []), $c, ...($uid ? [$uid] : [])])); }

  /** Client log entries people wrote (meetings are counted apart; automatic payment and assignment entries never count). */
  public static function logs(Period $p, ?int $uid = null): array {
    [$a, $b, $c, $d] = $p->bounds();
    return array_map(static fn ($r) => array_map('intval', $r), self::keyed("SELECT a.user_id AS k, SUM(a.occurred_at>=? AND a.occurred_at<?) AS cur, SUM(a.occurred_at>=? AND a.occurred_at<?) AS prev FROM client_activities a
      WHERE a.user_id".($uid ? '=?' : ' IS NOT NULL')." AND a.type NOT IN ('payment','assignment'".(feature_on('meetings') ? ",'meeting'" : '').') AND a.occurred_at>=? AND a.occurred_at<? GROUP BY a.user_id', [$a, $b, $c, $d, ...($uid ? [$uid] : []), $c, $b])); }

  /** Work reports reviewed in the range and waiting now, per reviewer (their direct reports, their projects and the members of those). */
  public static function reviews(Period $p): array {
    [$a, $b] = $p->bounds(); $out = [];
    foreach (DB::all('SELECT w.reviewed_by AS k, COUNT(*) AS n FROM work_reports w WHERE w.reviewed_by IS NOT NULL AND w.reviewed_at>=? AND w.reviewed_at<? GROUP BY w.reviewed_by', [$a, $b]) as $r) { $out[(int) $r['k']]['reviewed'] = (int) $r['n']; }
    foreach (DB::all("SELECT x.uid AS k, COUNT(*) AS n, MIN(x.created_at) AS since FROM (
      SELECT a.manager_id AS uid, w.id, w.created_at FROM work_reports w JOIN users a ON a.id=w.user_id WHERE w.status='submitted' AND a.manager_id IS NOT NULL
      UNION SELECT p.manager_id AS uid, w.id, w.created_at FROM work_reports w JOIN projects p ON p.id=w.project_id WHERE w.status='submitted' AND p.manager_id IS NOT NULL AND p.manager_id<>w.user_id
      UNION SELECT p.manager_id AS uid, w.id, w.created_at FROM work_reports w JOIN project_members pm ON pm.user_id=w.user_id JOIN projects p ON p.id=pm.project_id WHERE w.status='submitted' AND p.manager_id IS NOT NULL AND p.manager_id<>w.user_id) x GROUP BY x.uid") as $r) {
      $out[(int) $r['k']]['waiting'] = (int) $r['n']; $out[(int) $r['k']]['since'] = $r['since']; }
    return $out; }

  /** Last sign of work per person: an action in the activity log, a sign-in or tracked time. [user id => datetime]. */
  public static function lastActive(array $ids): array {
    if (!$ids) { return []; }
    $in = DB::in($ids); $parts = ["SELECT user_id AS uid, MAX(created_at) AS dt FROM audit_logs WHERE user_id IN $in GROUP BY user_id", "SELECT id AS uid, last_login_at AS dt FROM users WHERE id IN $in"];
    if (feature_on('attendance')) { array_push($parts, "SELECT user_id AS uid, MAX(ended_at) AS dt FROM time_entries WHERE user_id IN $in GROUP BY user_id", "SELECT user_id AS uid, MAX(COALESCE(last_heartbeat_at, started_at)) AS dt FROM time_entries WHERE is_running=1 AND user_id IN $in GROUP BY user_id"); }
    return DB::pairs('SELECT x.uid, MAX(x.dt) FROM ('.implode(' UNION ALL ', $parts).') x WHERE x.dt IS NOT NULL GROUP BY x.uid', array_merge(...array_fill(0, count($parts), array_values($ids)))); }

  /** Finished tasks and tracked hours per chart bucket: ['unit', 'labels' => [day => label], 'tasks' => [day => n], 'hours' => [day => h]]. $scope: what to count, see Reports::scope(). */
  public static function trend(Period $p, array $scope): array {
    [$unit, $labels] = $p->buckets(); $a = $p->chartFrom().' 00:00:00'; $b = $p->bounds()[1]; $zero = array_fill_keys(array_keys($labels), 0);
    $out = ['unit' => $unit, 'labels' => $labels, 'tasks' => null, 'hours' => null]; $q = []; $args = [];
    if (isset($scope['tasks'])) { [$w, $x] = $scope['tasks']; $q[] = "SELECT DATE(t.completed_at) AS d, COUNT(*) AS n FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN clients c ON c.id=p.client_id WHERE t.status='done' AND t.completed_at>=? AND t.completed_at<? AND $w GROUP BY DATE(t.completed_at)"; array_push($args, $a, $b, ...$x); }
    if (isset($scope['todos'])) { [$w, $x] = $scope['todos']; $q[] = "SELECT DATE(t.completed_at) AS d, COUNT(*) AS n FROM todos t WHERE t.status='done' AND t.completed_at>=? AND t.completed_at<? AND $w GROUP BY DATE(t.completed_at)"; array_push($args, $a, $b, ...$x); }
    if ($q) { $out['tasks'] = $zero; foreach (DB::all(implode(' UNION ALL ', $q), $args) as $r) { $k = Period::bucket($unit, $r['d']); if (isset($zero[$k])) { $out['tasks'][$k] += (int) $r['n']; } } }
    if (isset($scope['hours'])) {
      [$w, $x] = $scope['hours']; $out['hours'] = $zero;
      foreach (DB::all('SELECT DATE(te.started_at) AS d, SUM('.self::secs().") AS s FROM time_entries te LEFT JOIN tasks t ON t.id=te.task_id WHERE te.status NOT IN ('rejected','pending') AND te.started_at>=? AND te.started_at<? AND $w GROUP BY DATE(te.started_at)", [$a, $b, ...$x]) as $r) { $k = Period::bucket($unit, $r['d']); if (isset($zero[$k])) { $out['hours'][$k] += $r['s'] / 3600; } }
      $out['hours'] = array_map(static fn ($h) => round($h, 1), $out['hours']); }
    return $out; } }
