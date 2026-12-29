<?php
namespace Modules\Todos\Services;
use Core\{Audit, DB, Gate, Notify, Settings, ValidationException, Validator, View};
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS};

/**
 * Tasks & routines: record-level access, recurrence maths and occurrence generation.
 * A routine (todo_series) produces one `todos` row per occurrence day (due_date = occurrence), created by the daily
 * cron job and right away when a routine is created, edited or resumed. UNIQUE(series_id, occurrence) keeps it idempotent.
 */
final class Todos {
  public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'];
  public const PRIO_PILL = ['urgent' => 'red', 'high' => 'peach', 'medium' => 'sky', 'low' => 'gray'];
  /** Status in the task form: open to-dos keep the chosen stage (todos.stage), Done completes it. Same keys as project task statuses. */
  public const STAGES = ['todo' => 'To do', 'in_progress' => 'In progress', 'review' => 'In review'];
  /** ORDER BY fragment for priority (alias t). */
  public const PRIO_ORDER = "FIELD(t.priority,'urgent','high','medium','low')";
  public const FREQ = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'];
  public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
  /** The generator never goes further back than this many days (missed cron runs). */
  public const CATCH_UP_DAYS = 7;
  /** Columns of a todo row joined with its creator, assignee and routine (alias t, c, a, s). */
  public const ROW_SQL = 'SELECT t.id, t.title, t.description, t.priority, t.assignee_id, t.created_by, t.due_date, t.start_date, t.estimate_hours, t.status, t.stage, t.completed_at, t.series_id, t.occurrence, c.name AS creator, a.name AS assignee, a.avatar AS assignee_avatar, s.frequency, s.workdays_only, s.weekdays, s.month_day FROM todos t JOIN users c ON c.id=t.created_by JOIN users a ON a.id=t.assignee_id LEFT JOIN todo_series s ON s.id=t.series_id';

  private static ?array $weekend = null;
  private static bool $css = false;

  /** Company weekly off days (ISO-N), setting general.weekend_days. */
  public static function weekend(): array { return self::$weekend ??= self::days((string) Settings::get('general.weekend_days', '6,7')); }
  public static function flush(): void { self::$weekend = null; }

  /** "3,1,5" or [3,1,5] => [1,3,5] (valid ISO weekdays only). */
  public static function days(string|array|null $v): array {
    $d = array_unique(array_filter(array_map('intval', is_array($v) ? $v : explode(',', (string) $v)), static fn ($x) => $x >= 1 && $x <= 7));
    sort($d);
    return array_values($d); }

  private static function next(string $d, int $n = 1): string { return date('Y-m-d', strtotime($d.' '.($n >= 0 ? '+' : '').$n.' day')); }

  /** Whether a routine has an occurrence on $date (Y-m-d). Pure: needs only the series row (and the weekly off days for "weekdays only"). */
  public static function occursOn(array $s, string $date, ?array $weekend = null): bool {
    if ($date < $s['start_date'] || (!empty($s['end_date']) && $date > $s['end_date'])) { return false; }
    $ts = strtotime($date);
    $dow = (int) date('N', $ts);
    return match ($s['frequency']) {
      'daily' => empty($s['workdays_only']) || \Core\WorkWeek::weight($date, $weekend ?? self::weekend(), $weekend === null ? \Core\WorkWeek::companyRule() : 'full') > 0,
      'weekly' => in_array($dow, self::days($s['weekdays'] ?? ''), true),
      'monthly' => (int) date('j', $ts) === min(max(1, (int) $s['month_day']), (int) date('t', $ts)),
      default => false }; }

  /** First occurrence on or after $from (null when none within ~2 months or the routine has ended). */
  public static function nextOccurrence(array $s, ?string $from = null, ?array $weekend = null): ?string {
    $d = max($from ?? date('Y-m-d'), $s['start_date']);
    for ($i = 0; $i < 62; $i++, $d = self::next($d)) {
      if (!empty($s['end_date']) && $d > $s['end_date']) { return null; }
      if (self::occursOn($s, $d, $weekend)) { return $d; } }
    return null; }

  /** active | paused | ended */
  public static function state(array $s, ?string $today = null): string {
    $today ??= date('Y-m-d');
    if (!empty($s['end_date']) && $s['end_date'] < $today) { return 'ended'; }
    return (int) $s['active'] ? 'active' : 'paused'; }

  /** Human label: "Every weekday", "Mon, Wed", "Monthly on 15". */
  public static function repeatLabel(array $s): string {
    if ($s['frequency'] === 'daily') {
      if (empty($s['workdays_only'])) { return 'Every day'; }
      return self::weekend() === [6, 7] ? 'Every weekday' : 'Every working day'; }
    if ($s['frequency'] === 'weekly') {
      $d = self::days($s['weekdays'] ?? '');
      if (count($d) === 7) { return 'Every day'; }
      if ($d === [1, 2, 3, 4, 5]) { return 'Every weekday'; }
      if (count($d) === 1) { return 'Weekly on '.self::DAYS[$d[0]]; }
      return implode(', ', array_map(static fn ($x) => self::DAYS[$x], $d)); }
    $m = (int) $s['month_day'];
    return 'Monthly on '.$m.($m > 28 ? ' (or last day)' : ''); }

  /** Create the routine's occurrences between $from and $to (inclusive). Idempotent. Returns the number of rows created. */
  public static function generate(array $s, string $from, string $to): int {
    if (!empty($s['project_id'])) { return self::generateTasks($s, $from, $to); }
    $n = 0; $now = date('Y-m-d H:i:s'); $wk = self::weekend();
    for ($d = max($from, $s['start_date']); $d <= $to; $d = self::next($d)) {
      if (!empty($s['end_date']) && $d > $s['end_date']) { break; }
      if (!self::occursOn($s, $d, $wk)) { continue; }
      $n += DB::query("INSERT IGNORE INTO todos (title, description, priority, assignee_id, created_by, due_date, start_date, estimate_hours, status, series_id, occurrence, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,'open',?,?,?,?)",
        [$s['title'], $s['description'], $s['priority'], (int) $s['assignee_id'], (int) $s['created_by'], $d, $d, $s['estimate_hours'] ?? null, (int) $s['id'], $d, $now, $now])->rowCount(); }
    return $n; }

  /** Why a project routine may not create tasks right now (null = it may): Projects off, project finished, creator lost access, assignee left the team. */
  public static function projectBlock(array $s): ?string {
    $pid = (int) $s['project_id'];
    if (!feature_on('projects')) { return 'Projects is switched off'; }
    $st = DB::value('SELECT status FROM projects WHERE id=?', [$pid]);
    if ($st === null || in_array($st, ['completed', 'inactive'], true)) { return 'the project is '.($st ?: 'gone'); }
    if (!PS::isActive($pid)) { return 'the client of the project is inactive'; }
    PA::flush();
    $c = DB::first("SELECT u.id, u.role_id, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.status='active'", [(int) $s['created_by']]);
    if (!$c || !PA::canManageTasks($c, $pid)) { return 'the creator can no longer add tasks to the project'; }
    if (!empty($s['assignee_id']) && !isset(PS::team($pid)[(int) $s['assignee_id']])) { return 'the assignee is no longer on the project team'; }
    return null; }

  /** Project routine: one project task per occurrence day, claimed in todo_series_tasks first (idempotent, also under concurrent runs). */
  private static function generateTasks(array $s, string $from, string $to): int {
    if (self::projectBlock($s) !== null) { return 0; }
    $n = 0; $wk = self::weekend(); $pid = (int) $s['project_id']; $sid = (int) $s['id'];
    for ($d = max($from, $s['start_date']); $d <= $to; $d = self::next($d)) {
      if (!empty($s['end_date']) && $d > $s['end_date']) { break; }
      if (!self::occursOn($s, $d, $wk)) { continue; }
      $tid = DB::transaction(static function () use ($s, $d, $pid, $sid): int {
        $now = date('Y-m-d H:i:s');
        if (!DB::query('INSERT IGNORE INTO todo_series_tasks (series_id, occurrence, created_at) VALUES (?,?,?)', [$sid, $d, $now])->rowCount()) { return 0; }
        $ms = $s['milestone_id'] && DB::value('SELECT 1 FROM milestones WHERE id=? AND project_id=?', [(int) $s['milestone_id'], $pid]) ? (int) $s['milestone_id'] : null;
        $tid = DB::insert('tasks', ['project_id' => $pid, 'milestone_id' => $ms, 'title' => $s['title'], 'description' => $s['description'], 'status' => 'todo', 'priority' => $s['priority'], 'assignee_id' => $s['assignee_id'] ? (int) $s['assignee_id'] : null,
          'start_date' => $d, 'due_date' => $d, 'estimated_hours' => $s['estimate_hours'], 'billable' => (int) $s['billable'], 'position' => (int) DB::value("SELECT IFNULL(MAX(position),0)+1 FROM tasks WHERE project_id=? AND status='todo'", [$pid]), 'created_by' => (int) $s['created_by'], 'created_at' => $now, 'updated_at' => $now]);
        DB::update('todo_series_tasks', ['task_id' => $tid], 'series_id=? AND occurrence=?', [$sid, $d]);
        return $tid; });
      if ($tid) { $n++; \Core\Audit::log('projects.task.create', 'task', $tid, ['project_id' => $pid, 'title' => $s['title'], 'series_id' => $sid], (int) $s['created_by']); } }
    if ($n) { PS::recalcProgress($pid); DB::update('projects', ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$pid]); }
    return $n; }

  /** After create / edit / resume: today's occurrence right away, no back-fill of earlier days. */
  public static function sync(int $id, ?string $today = null): int {
    $today ??= date('Y-m-d');
    $s = DB::first('SELECT * FROM todo_series WHERE id=?', [$id]);
    if (!$s || !(int) $s['active']) { return 0; }
    $n = self::generate($s, $today, $today);
    if (!$s['last_generated'] || $s['last_generated'] < $today) { DB::update('todo_series', ['last_generated' => $today], 'id=?', [$id]); }
    return $n; }

  /** Cron (daily): occurrences of every active routine up to today, catching up missed days (at most CATCH_UP_DAYS back). */
  public static function generateDue(?string $today = null): string {
    $today ??= date('Y-m-d');
    $floor = self::next($today, -self::CATCH_UP_DAYS);
    $series = DB::all('SELECT *, (SELECT u.status FROM users u WHERE u.id=assignee_id) AS assignee_status FROM todo_series WHERE active=1 AND start_date<=? AND (end_date IS NULL OR end_date>=?) AND (last_generated IS NULL OR last_generated<?)', [$today, $floor, $today]);
    $n = 0;
    foreach ($series as $s) {
      $from = max($floor, $s['last_generated'] ? self::next($s['last_generated']) : $s['start_date']);
      if (in_array($s['assignee_status'], [null, 'active'], true)) { $n += self::generate($s, $from, $today); } /* pauses while the person's account is off, without a backlog afterwards */
      DB::update('todo_series', ['last_generated' => $today], 'id=?', [(int) $s['id']]); }
    return 'created '.$n.' from '.count($series).' routines'; }

  /* ---------- access ---------- */

  public static function canCreate(?array $u = null): bool { return Gate::any(['todos.use', 'todos.assign', 'todos.assign_all'], $u); }
  public static function canAssign(?array $u = null): bool { return Gate::any(['todos.assign', 'todos.assign_all'], $u); }

  /** SQL condition + params for todos / todo_series rows (alias $a) the user may see. */
  public static function scope(array $u, string $a = 't'): array {
    if (Gate::allows('todos.assign_all', $u)) { return ['1=1', []]; }
    $id = (int) $u['id'];
    $sql = "($a.assignee_id=? OR $a.created_by=?"; $p = [$id, $id];
    if (Gate::allows('todos.assign', $u)) { $sql .= " OR $a.assignee_id IN (SELECT id FROM users WHERE manager_id=?)"; $p[] = $id; }
    return [$sql.')', $p]; }

  private static function reportsTo(int $uid, int $mgr): bool { return (bool) DB::value('SELECT 1 FROM users WHERE id=? AND manager_id=?', [$uid, $mgr]); }

  /** May edit / delete the row (todo or routine): its creator, HR-wide assigners, or the assignee's manager holding todos.assign. */
  public static function canManage(array $u, array $row): bool {
    if ((int) $row['created_by'] === (int) $u['id'] || Gate::allows('todos.assign_all', $u)) { return true; }
    return Gate::allows('todos.assign', $u) && self::reportsTo((int) $row['assignee_id'], (int) $u['id']); }

  /** May see (and tick) the row: the assignee or anyone who may manage it. */
  public static function canSee(array $u, array $row): bool { return (int) $row['assignee_id'] === (int) $u['id'] || self::canManage($u, $row); }

  /** People the user may assign to: [id => name], "Me" first. Only active users whose role can use tasks. */
  public static function assignable(array $u): array {
    $id = (int) $u['id'];
    $me = [$id => 'Me'];
    $all = Gate::allows('todos.assign_all', $u);
    if (!$all && !Gate::allows('todos.assign', $u)) { return $me; }
    $sql = "SELECT u.id, u.name FROM users u JOIN roles r ON r.id=u.role_id WHERE ".\Core\Gate::holdsSql()." AND u.status='active' AND u.id<>?".($all ? '' : ' AND u.manager_id=?').' ORDER BY u.name';
    return $me + DB::pairs($sql, $all ? ['todos.use', $id] : ['todos.use', $id, $id]); }

  /* ---------- writes (web form and MCP) ---------- */

  /**
   * Validated input of the task form (same fields everywhere). $mode: new (once or repeat), todo (one-time edit), series (routine edit).
   * $pid: project of a project routine (assignee must be on its team, milestone of the project), 0 for to-dos (assignee from Todos::assignable).
   */
  public static function input(array $u, array $in, string $mode, ?int $keepAssignee = null, int $pid = 0): array {
    $d = Validator::make($in, ['title' => 'required|max:255', 'description' => 'nullable|max:'.($pid ? 20000 : 5000), 'priority' => 'required|in:'.implode(',', array_keys(self::PRIORITIES)), 'status' => 'nullable|in:'.implode(',', array_keys(PS::TASK_STATUSES)), 'assignee_id' => 'nullable|integer',
      'repeat' => $mode === 'todo' ? 'nullable' : 'required|in:'.($mode === 'new' ? 'once,' : '').'daily,weekly,monthly', 'due_date' => 'nullable|date', 'workdays_only' => 'boolean', 'month_day' => 'nullable|integer|min:1|max:31',
      'start_date' => 'nullable|date', 'end_date' => 'nullable|date', 'estimated_hours' => 'nullable|numeric|min:0|max:99999', 'milestone_id' => 'nullable|integer', 'billable' => 'boolean'],
      ['assignee_id' => 'Assign to', 'month_day' => 'Day of month', 'estimated_hours' => 'Estimate', 'milestone_id' => 'Milestone']);
    $d['milestone_id'] = $d['milestone_id'] ?: null;
    if ($pid) {
      $d['assignee_id'] = $d['assignee_id'] ?: null;
      if ($d['assignee_id'] && $d['assignee_id'] !== $keepAssignee && !isset(PS::team($pid)[$d['assignee_id']])) { throw new ValidationException(['assignee_id' => 'Assignee must be a member of this project.']); }
      if ($d['milestone_id'] && !DB::value('SELECT 1 FROM milestones WHERE id=? AND project_id=?', [$d['milestone_id'], $pid])) { throw new ValidationException(['milestone_id' => 'Milestone is invalid.']); } }
    else {
      $d['assignee_id'] = (int) ($d['assignee_id'] ?: $u['id']);
      if ($d['assignee_id'] !== $keepAssignee && !isset(self::assignable($u)[$d['assignee_id']])) { throw new ValidationException(['assignee_id' => 'You cannot assign tasks to this person.']); } }
    $base = ['title' => $d['title'], 'description' => $d['description'], 'priority' => $d['priority'], 'assignee_id' => $d['assignee_id'], 'status' => $d['status'] ?: 'todo', 'estimate_hours' => $d['estimated_hours'] === null || $d['estimated_hours'] === '' ? null : round((float) $d['estimated_hours'], 2)];
    $rep = $mode === 'todo' ? 'once' : $d['repeat'];
    if ($rep === 'once') {
      if ($d['start_date'] && $d['due_date'] && $d['due_date'] < $d['start_date']) { throw new ValidationException(['due_date' => 'Due date must be on or after the start date.']); }
      return $base + ['repeat' => 'once', 'start_date' => $d['start_date'], 'due_date' => $d['due_date']]; }
    if ($base['status'] === 'done') { throw new ValidationException(['status' => 'A repeating task starts as To do, In progress or In review.']); }
    $s = $base + ['repeat' => $rep, 'frequency' => $rep, 'workdays_only' => $rep === 'daily' ? $d['workdays_only'] : 0, 'weekdays' => null, 'month_day' => null, 'start_date' => $d['start_date'] ?: date('Y-m-d'), 'end_date' => $d['end_date'],
      'project_id' => $pid ?: null, 'milestone_id' => $pid ? ($d['milestone_id'] ?: null) : null, 'billable' => $pid ? $d['billable'] : 0];
    if ($rep === 'weekly') {
      $days = self::days(is_array($in['weekdays'] ?? null) ? $in['weekdays'] : []);
      if (!$days) { throw new ValidationException(['weekdays' => 'Pick at least one weekday.']); }
      $s['weekdays'] = implode(',', $days); }
    if ($rep === 'monthly') {
      if (!$d['month_day']) { throw new ValidationException(['month_day' => 'Day of month is required.']); }
      $s['month_day'] = $d['month_day']; }
    if ($s['end_date'] && $s['end_date'] < $s['start_date']) { throw new ValidationException(['end_date' => 'End date must be on or after the start date.']); }
    return $s; }

  /** Columns of a one-time to-do from the form: Status To do / In progress / In review keeps it open (stage), Done completes it. */
  public static function cols(array $d, ?array $old = null): array {
    $done = $d['status'] === 'done';
    $c = ['title' => $d['title'], 'description' => $d['description'], 'priority' => $d['priority'], 'assignee_id' => $d['assignee_id'], 'start_date' => $d['start_date'], 'due_date' => $d['due_date'], 'estimate_hours' => $d['estimate_hours'],
      'status' => $done ? 'done' : 'open', 'stage' => $done ? ($old['stage'] ?? null) : $d['status']];
    $c['completed_at'] = $done ? ($old && $old['status'] === 'done' ? $old['completed_at'] : date('Y-m-d H:i:s')) : null;
    return $c; }

  /** Tell the assignee about a task or routine $u gave them (not when they assigned it to themselves). */
  public static function notifyAssigned(array $u, ?int $assignee, string $title, string $body, bool $routine, string $url = '/todos'): void {
    if (!$assignee || $assignee === (int) $u['id']) { return; }
    Notify::user($assignee, ($routine ? 'New routine from ' : 'New task from ').$u['name'].': '.$title, $body, $url, false, $routine ? 'refresh' : 'check-square'); }


  /** One-time to-do from input() output ($d['repeat'] === 'once'); notifies the assignee. Returns its id. */
  public static function createOnce(array $u, array $d): int {
    $now = date('Y-m-d H:i:s');
    $id = DB::insert('todos', self::cols($d) + ['created_by' => (int) $u['id'], 'created_at' => $now, 'updated_at' => $now]);
    self::notifyAssigned($u, $d['assignee_id'], $d['title'], $d['due_date'] ? 'Due '.fdate($d['due_date']).'.' : '', false);
    Audit::log('todos.create', 'todo', $id, ['assignee_id' => $d['assignee_id']]);
    return $id; }

  /** Tick a visible to-do (ROW_SQL row) as done; the assigner hears when the assignee finished it. Returns the updated row. */
  public static function complete(array $u, array $t): array {
    if ($t['status'] === 'done') { return $t; }
    $now = date('Y-m-d H:i:s'); $uid = (int) $u['id'];
    DB::update('todos', ['status' => 'done', 'completed_at' => $now, 'updated_at' => $now], 'id=?', [(int) $t['id']]);
    if ((int) $t['assignee_id'] === $uid && (int) $t['created_by'] !== $uid && !$t['occurrence']) { Notify::user((int) $t['created_by'], $u['name'].' completed: '.$t['title'], 'Task you assigned is done.', '/todos?view=assigned&status=done', false, 'check-circle'); }
    return ['status' => 'done', 'completed_at' => $now] + $t; }

  /* ---------- presentation helpers ---------- */

  /** [label, tone] for a due date. */
  public static function due(?string $d, string $status = 'open'): array {
    if (!$d) { return ['', 'muted']; }
    $today = date('Y-m-d');
    $label = match ($d) { $today => 'Today', self::next($today) => 'Tomorrow', self::next($today, -1) => 'Yesterday', default => fdate($d) };
    return [$label, $status === 'open' && $d < $today ? 'late' : ($d === $today ? 'today' : 'muted')]; }

  /** Group open tasks: overdue, today, upcoming, none. */
  public static function groups(array $rows): array {
    $today = date('Y-m-d');
    $g = ['overdue' => [], 'today' => [], 'upcoming' => [], 'none' => []];
    foreach ($rows as $r) { $g[!$r['due_date'] ? 'none' : ($r['due_date'] < $today ? 'overdue' : ($r['due_date'] === $today ? 'today' : 'upcoming'))][] = $r; }
    return $g; }

  /** Stylesheet link for the dashboard widget (emitted once). */
  public static function css(): string {
    if (self::$css) { return ''; }
    self::$css = true;
    return '<link rel="stylesheet" href="'.e(asset('css/todos.css')).'">'; }

  /* ---------- hooks ---------- */

  /** Dashboard: my open tasks due today or overdue (two queries). */
  public static function widget(array $u): array {
    $uid = (int) $u['id']; $today = date('Y-m-d');
    $rows = DB::all(self::ROW_SQL." WHERE t.assignee_id=? AND t.status='open' AND t.due_date<=? ORDER BY t.due_date, ".self::PRIO_ORDER.", t.id LIMIT 5", [$uid, $today]);
    $c = count($rows) < 5 ? ['n' => count($rows), 'late' => count(array_filter($rows, static fn ($r) => $r['due_date'] < $today))] : DB::first("SELECT COUNT(*) AS n, SUM(due_date<?) AS late FROM todos WHERE assignee_id=? AND status='open' AND due_date<=?", [$today, $uid, $today]);
    $total = (int) $c['n']; $late = (int) $c['late'];
    return ['html' => View::partial('todos::widgets/today', ['rows' => $rows, 'total' => $total, 'uid' => $uid, 'css' => self::css()]), 'order' => $total ? 11 : 75,
      'attention' => [...attention($late, 'Overdue task on your list', 'Overdue tasks on your list', '/todos', 'check-square', $late ? 'Oldest: '.str_limit($rows[0]['title'], 40) : '', true), ...attention($total - $late, 'Task on your list due today', 'Tasks on your list due today', '/todos', 'check-square')]]; }

  /** Global search: visible tasks by title. */
  public static function search(string $q, array $u): array {
    if (!feature_on('todos')) { return []; }
    [$w, $p] = self::scope($u);
    $rows = DB::all("SELECT t.id, t.title, t.status, t.due_date, t.assignee_id, t.created_by, a.name AS assignee FROM todos t JOIN users a ON a.id=t.assignee_id WHERE $w AND t.title LIKE ? ORDER BY t.status='done', t.due_date IS NULL, t.due_date DESC, t.id DESC LIMIT 8", [...$p, DB::like($q)]);
    $me = (int) $u['id'];
    return ['Tasks & routines' => array_map(static fn ($r) => ['title' => $r['title'], 'meta' => trim(((int) $r['assignee_id'] === $me ? 'Mine' : $r['assignee']).' · '.($r['status'] === 'done' ? 'Done' : 'Open').($r['due_date'] ? ' · due '.fdate($r['due_date']) : '')),
      'url' => '/todos'.((int) $r['assignee_id'] === $me ? '' : '?view=assigned&who='.((int) $r['created_by'] === $me ? 'mine' : 'team').'&status=all').'#todo-'.$r['id'], 'icon' => 'check-square'], $rows)]; } }
