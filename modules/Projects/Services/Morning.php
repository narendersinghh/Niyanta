<?php
namespace Modules\Projects\Services;
use Core\{DB, Gate, Modules, Notify, Settings, View, WorkWeek};
use Modules\Crm\Services\ClientRequests;
use Modules\Hr\Services\LeaveService;

/**
 * Morning summary for managers: what was finished on the last working day, what is late, who is stuck, what is due today.
 * Who sees what: everything for ProjectAccess::unrestricted(); otherwise, inside the projects they may open, all tasks of projects they manage and
 * the tasks of their direct reports. Blockers follow WorkReports::scope, hours Attendance\Team. The same loaded facts serve one person
 * (page, dashboard) or all managers at once (cron), so the number of queries never grows with the number of managers.
 */
final class Morning {
  public const URL = '/projects/summary';
  /** Whoever tracked nothing at all for this many days does not use time tracking: their tasks are not called stuck for missing time. */
  private const TRACKS_DAYS = 30;
  /** Text of a report field on one line: list signs go, the points of a list are joined with "; ". */
  private static function plain(string $t): string { return trim((string) preg_replace(['/^\s*(?:[-*•]|\d+[.)])\s+/u', '/[.;,]?\s*\R\s*(?:[-*•]|\d+[.)])\s+/u', '/\s+/u'], ['', '; ', ' '], $t)); }
  /** Answers like "None" or "No blockers" in the blockers field of a report. */
  private const NO_BLOCKER = '~^\W*(none|no|nil|na|n\W?a|nope|nothing|not applicable|all (good|clear|fine)|no (blockers?|issues?|problems?))?( (for )?(now|today|yet|so far|at the moment|as of now))?\W*$~iu';

  public static function on(): bool { return feature_on('projects') && Settings::bool('projects.morning', true); }
  public static function time(): string { $t = (string) Settings::get('projects.morning_time', '09:30'); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '09:30'; }

  /* ---------- days ---------- */

  private static function working(string $d): bool { return Modules::enabled('hr') ? LeaveService::isWorkingDay($d) : WorkWeek::weight($d, LeaveService::weekendDays(), WorkWeek::companyRule()) > 0; }
  /** The company's $n-th working day before (or, with $dir 1, after) a date. */
  public static function step(string $d, int $n = 1, int $dir = -1): string {
    for ($i = 0; $i < 60 && $n > 0; $i++) { $d = date('Y-m-d', strtotime($d.($dir < 0 ? ' -1 day' : ' +1 day'))); if (self::working($d)) { $n--; } }
    return $d; }

  /** The day a summary is about: [day, to (exclusive: up to the next working day, so weekends count), current, prev, next|null]. No or a wrong date: the last working day. */
  public static function day(?string $date = null): array {
    $today = date('Y-m-d'); $last = self::step($today);
    $d = $date && \Core\Validator::isDate($date) && $date <= $today && $date > '2000-01-01' ? (self::working($date) ? $date : self::step($date)) : $last;
    $next = self::step($d, 1, 1);
    return ['day' => $d, 'to' => min($next, date('Y-m-d', strtotime('+1 day'))), 'current' => $d === $last, 'prev' => self::step($d), 'next' => $next <= $today ? $next : null]; }

  /* ---------- who ---------- */

  /** Has this person anybody or anything to manage? (one query at most) */
  public static function allowed(array $u): bool {
    if (!feature_on('projects')) { return false; }
    if (ProjectAccess::unrestricted($u)) { return true; }
    return Gate::allows('projects.view', $u) && DB::value("SELECT 1 FROM projects WHERE manager_id=? UNION ALL SELECT 1 FROM users WHERE manager_id=? AND status='active' LIMIT 1", [(int) $u['id'], (int) $u['id']]); }

  /** Everybody who gets a summary (or only $only), with what they may see. Three small queries for any number of people. */
  private static function base(?int $only = null): array {
    $users = $projects = $member = $viewers = [];
    foreach (DB::all('SELECT u.id, u.name, u.avatar, u.status, u.manager_id, u.role_id, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.name') as $u) { $users[(int) $u['id']] = $u; }
    foreach (DB::all('SELECT p.id, p.name, p.manager_id, p.status, p.deadline, '.ProjectService::activeSql('p').' AS client_on FROM projects p') as $p) { $projects[(int) $p['id']] = $p + ['active' => $p['status'] === 'active' && $p['client_on']]; }
    foreach (DB::all('SELECT project_id, user_id FROM project_members') as $m) { $member[(int) $m['project_id']][] = (int) $m['user_id']; }
    $lead = $reports = [];
    foreach ($projects as $id => $p) { if ($p['manager_id']) { $lead[(int) $p['manager_id']][$id] = true; } }
    foreach ($users as $id => $u) { if ($u['manager_id'] && $u['status'] === 'active') { $reports[(int) $u['manager_id']][$id] = true; } }
    foreach ($only ? array_intersect_key($users, [$only => 1]) : $users as $id => $u) {
      if ($u['status'] !== 'active') { continue; }
      $all = ProjectAccess::unrestricted($u); $l = $lead[$id] ?? []; $r = $reports[$id] ?? [];
      if (!$all && ((!$l && !$r) || !Gate::allows('projects.view', $u))) { continue; }
      $see = $l; if (!$all) { foreach ($member as $pid => $m) { if (in_array($id, $m, true)) { $see[$pid] = true; } } }
      /* people of the work report rule (members of any project they manage) and of the time pages (only open projects) */
      $team = $people = $r; foreach ($l as $pid => $x) { foreach ($member[$pid] ?? [] as $m) { $team[$m] = true; if (in_array($projects[$pid]['status'], ['active', 'on_hold'], true)) { $people[$m] = true; } } }
      if ($all) { $people = $users; }
      $people = array_filter($people, static fn ($x) => $x !== $id && ($users[$x]['status'] ?? '') === 'active', ARRAY_FILTER_USE_KEY);
      $viewers[$id] = ['id' => $id, 'user' => $u, 'all' => $all, 'lead' => $l, 'reports' => $r, 'see' => $see, 'team' => $team, 'people' => $people, 'edit' => Gate::allows('projects.tasks.manage', $u), 'approve' => Gate::allows('projects.reports.approve', $u),
        'todos' => feature_on('todos') ? (Gate::allows('todos.assign_all', $u) ? 'all' : (Gate::allows('todos.assign', $u) ? 'team' : 'own')) : null]; }
    return compact('users', 'projects', 'viewers'); }

  /** May the viewer have this task (or, without a person, this project or milestone) in the summary? */
  private static function sees(array $v, int $pid, ?int $uid): bool { return $v['all'] || isset($v['see'][$pid]) && (isset($v['lead'][$pid]) || ($uid && isset($v['reports'][$uid]))); }
  /** To-dos without a project: the rule of Todos::scope, only those somebody else asked for. */
  private static function seesTodo(array $v, array $t): bool { return $v['todos'] && ($v['todos'] === 'all' || (int) $t['created_by'] === $v['id'] || ($v['todos'] === 'team' && isset($v['reports'][(int) $t['assignee_id']]))); }
  private static function seesReport(array $v, array $r): bool { return $v['approve'] && (int) $r['user_id'] !== $v['id'] && ($v['all'] || isset($v['team'][(int) $r['user_id']]) || isset($v['lead'][(int) $r['project_id']])); }

  /* ---------- facts ---------- */

  /** Everything the viewers of $b need for day $d, in grouped queries. $people: also hours, updates and leave per person (the page). */
  private static function load(array $b, array $d, bool $people): array {
    $today = date('Y-m-d'); $from = $d['day'].' 00:00:00'; $to = $d['to'].' 00:00:00'; $cur = $d['current']; $V = $b['viewers'];
    $all = (bool) array_filter($V, static fn ($v) => $v['all']); $see = []; $who = [];
    foreach ($V as $v) { $see += $v['see']; $who += $v['people'] + $v['team']; }
    $pids = $all ? array_keys($b['projects']) : array_keys($see); $open = array_values(array_filter($pids, static fn ($p) => !empty($b['projects'][$p]['active'])));
    $f = ['done' => [], 'open' => [], 'waits' => [], 'idle' => [], 'todos' => [], 'milestones' => [], 'reports' => [], 'time' => [], 'leave' => [], 'requests' => $cur && Modules::enabled('crm') ? ClientRequests::allOpen() : []];
    if ($pids) { $f['done'] = DB::all("SELECT id, title, project_id, assignee_id, completed_at FROM tasks WHERE status='done' AND completed_at>=? AND completed_at<? AND project_id IN ".DB::in($pids).' ORDER BY completed_at, id', [$from, $to, ...$pids]); }
    if ($cur && $open) {
      $f['open'] = DB::all("SELECT t.id, t.title, t.status, t.due_date, t.project_id, t.assignee_id, t.updated_at FROM tasks t WHERE t.project_id IN ".DB::in($open)." AND t.status IN ('todo','in_progress','review') AND (t.due_date<=? OR t.status<>'todo' OR EXISTS (SELECT 1 FROM task_dependencies td JOIN tasks d ON d.id=td.depends_on_id WHERE td.task_id=t.id AND d.status<>'done' AND d.due_date<?)) ORDER BY t.due_date IS NULL, t.due_date, t.id", [...$open, $today, $today]);
      if ($ids = array_column($f['open'], 'id')) { foreach (DB::all('SELECT td.task_id, d.id, d.title, d.due_date, d.assignee_id FROM task_dependencies td JOIN tasks d ON d.id=td.depends_on_id WHERE td.task_id IN '.DB::in($ids)." AND d.status<>'done' AND d.due_date<? ORDER BY d.due_date, d.id", [...$ids, $today]) as $r) { $f['waits'][(int) $r['task_id']][] = $r; } }
      $f['idle'] = self::idle($f['open'], $today);
      $f['milestones'] = DB::all("SELECT id, title, project_id FROM milestones WHERE status<>'completed' AND due_date=? AND project_id IN ".DB::in($open).' ORDER BY id', [$today, ...$open]); }
    if (feature_on('todos')) {
      $sql = "SELECT id, title, status, due_date, assignee_id, created_by, completed_at FROM todos WHERE series_id IS NULL AND created_by<>assignee_id AND ";
      $f['todos'] = [...DB::all($sql."status='done' AND completed_at>=? AND completed_at<? ORDER BY completed_at, id", [$from, $to]), ...($cur ? DB::all($sql."completed_at IS NULL AND status='open' AND due_date<=? ORDER BY due_date, id", [$today]) : [])]; }
    if (feature_on('work_reports') && array_filter(array_column($V, 'approve'))) {
      $end = $cur ? $today : date('Y-m-d', strtotime($d['to'].' -1 day'));
      $f['reports'] = DB::all('SELECT id, user_id, project_id, type, period_start, period_end, blockers, created_at FROM work_reports WHERE period_start>=? AND period_start<=? AND period_end>=? ORDER BY id', [date('Y-m-d', strtotime($d['day'].' -7 days')), $end, $d['day']]); }
    if ($people && ($ids = array_keys($who))) {
      $in = DB::in($ids);
      if (feature_on('attendance')) { $s = \Modules\Attendance\Services\TimeService::secondsSql('te.');
        foreach (DB::all("SELECT te.user_id, COALESCE(te.project_id, t.project_id) AS pid, SUM(IF(te.started_at<?, $s, 0)) AS s, SUM($s) AS total FROM time_entries te LEFT JOIN tasks t ON t.id=te.task_id WHERE te.user_id IN $in AND te.started_at>=? AND te.started_at<? AND te.status NOT IN ('rejected','pending') GROUP BY te.user_id, pid ORDER BY s DESC", [date('Y-m-d', strtotime($d['day'].' +1 day')).' 00:00:00', ...$ids, $from, $to]) as $r) { $f['time'][(int) $r['user_id']][] = $r; } }
      if (feature_on('leave')) { foreach (DB::all("SELECT user_id, start_date, end_date, half_day FROM leave_requests WHERE user_id IN $in AND status='approved' AND start_date<=? AND end_date>=?", [...$ids, $today, $d['day']]) as $r) { foreach (array_unique([$d['day'], $today]) as $x) { if ($r['start_date'] <= $x && $r['end_date'] >= $x) { $f['leave'][$x][(int) $r['user_id']] = $r['half_day'] ? 'half' : 'full'; } } } } }
    return $f; }

  /** Tasks in progress nobody tracked time for in the last three working days: [task id => last tracked time or '']. Time on the project without a task by the task's person counts too. */
  private static function idle(array $open, string $today): array {
    $since = self::step($today, 3).' 00:00:00';
    $rows = array_filter($open, static fn ($t) => $t['status'] === 'in_progress' && $t['assignee_id'] && $t['updated_at'] < $since);
    if (!$rows || !feature_on('attendance')) { return []; }
    $ids = array_values(array_unique(array_column($rows, 'id'))); $who = array_values(array_unique(array_column($rows, 'assignee_id'))); $task = $proj = $uses = [];
    foreach (DB::all("SELECT 0 AS uid, 0 AS pid, task_id, MAX(started_at) AS at FROM time_entries WHERE task_id IN ".DB::in($ids)." AND status<>'rejected' GROUP BY task_id UNION ALL SELECT user_id, IF(task_id IS NULL, IFNULL(project_id,0), 0) AS pid, 0, MAX(started_at) FROM time_entries WHERE user_id IN ".DB::in($who)." AND started_at>=? AND status<>'rejected' GROUP BY user_id, pid", [...$ids, ...$who, date('Y-m-d 00:00:00', strtotime('-'.self::TRACKS_DAYS.' days'))]) as $r) {
      if ($r['task_id']) { $task[(int) $r['task_id']] = $r['at']; } else { $uses[(int) $r['uid']] = true; $proj[$r['uid'].'-'.$r['pid']] = $r['at']; } }
    $out = [];
    foreach ($rows as $t) { $last = max($task[(int) $t['id']] ?? '', $proj[$t['assignee_id'].'-'.$t['project_id']] ?? ''); if ($last < $since && isset($uses[(int) $t['assignee_id']])) { $out[(int) $t['id']] = $last; } }
    return $out; }

  /* ---------- one person's summary ---------- */

  /** The summary of viewer $v from loaded facts: lists of rows [title, url, uid, pid, ...] and the numbers. */
  private static function build(array $v, array $b, array $f, array $d): array {
    $today = date('Y-m-d'); $names = static fn (?int $id) => $id && isset($b['users'][$id]) ? $b['users'][$id]['name'] : '';
    $row = static function (array $t, array $x = []) use ($v, $b, $names): array {
      $uid = (int) $t['assignee_id'] ?: null; $pid = (int) ($t['project_id'] ?? 0); $u = $b['users'][$uid] ?? null;
      return $x + ['title' => $t['title'], 'uid' => $uid, 'who' => $names($uid), 'avatar' => $u['avatar'] ?? null, 'gone' => $u && $u['status'] !== 'active', 'pid' => $pid, 'project' => $b['projects'][$pid]['name'] ?? '', 'due' => $t['due_date'] ?? null,
        'id' => $pid ? (int) $t['id'] : 0, 'url' => $pid ? '/tasks/'.$t['id'] : '/todos'.($uid === $v['id'] ? '' : '?view=assigned&who='.((int) $t['created_by'] === $v['id'] ? 'mine' : 'team').'&status=all').'#todo-'.$t['id'], 'edit' => $pid && $v['edit'], 'note' => '']; };
    $days = static fn (string $x) => (int) round((strtotime($today) - strtotime($x)) / 86400);
    $r = ['done' => [], 'late' => [], 'stuck' => [], 'today' => [], 'projects' => [], 'blockers' => []];
    foreach ($f['done'] as $t) { if (self::sees($v, (int) $t['project_id'], (int) $t['assignee_id'])) { $r['done'][] = $row($t); } }
    foreach ($f['open'] as $t) {
      if (!self::sees($v, (int) $t['project_id'], (int) $t['assignee_id'])) { continue; }
      $id = (int) $t['id']; $w = $f['waits'][$id] ?? []; $x = [];
      if ($w) { $n = $names((int) $w[0]['assignee_id'] ?: null); $x = ['kind' => 'wait', 'note' => 'Waits for “'.str_limit($w[0]['title'], 60).'”'.($n !== '' ? ' ('.$n.')' : '').', '.plural($days($w[0]['due_date']), 'day').' late'.(count($w) > 1 ? ', and '.(count($w) - 1).' more' : '')]; }
      elseif ($t['status'] === 'review' && $t['updated_at'] < $d['day'].' 00:00:00') { $n = $names((int) $b['projects'][(int) $t['project_id']]['manager_id'] ?: null); $x = ['kind' => 'review', 'note' => 'Waiting for review since '.fdate($t['updated_at'], 'd M').($n !== '' && (int) $b['projects'][(int) $t['project_id']]['manager_id'] !== (int) $t['assignee_id'] ? ' ('.$n.')' : '')]; }
      elseif (isset($f['idle'][$id])) { $x = ['kind' => 'idle', 'note' => $f['idle'][$id] !== '' ? 'In progress, but no time tracked since '.fdate($f['idle'][$id], 'd M') : 'In progress, but no time tracked yet']; }
      if ($t['due_date'] && $t['due_date'] < $today) { $r['late'][] = $row($t, ['days' => $days($t['due_date'])] + $x); }
      else { if ($x) { $r['stuck'][] = $row($t, $x); } if ($t['due_date'] === $today) { $r['today'][] = $row($t); } } }
    foreach ($f['todos'] as $t) { if (!self::seesTodo($v, $t)) { continue; } if ($t['status'] === 'done') { $r['done'][] = $row($t); } elseif ($t['due_date'] < $today) { $r['late'][] = $row($t, ['days' => $days($t['due_date'])]); } else { $r['today'][] = $row($t); } }
    usort($r['late'], static fn ($a, $c) => $c['days'] <=> $a['days']);
    foreach ($f['milestones'] as $m) { if (self::sees($v, (int) $m['project_id'], null)) { $r['today'][] = ['kind' => 'milestone', 'url' => '/projects/'.$m['project_id'].'?tab=milestones', 'id' => 0] + $row($m + ['assignee_id' => null]); } }
    if ($d['current']) { foreach ($b['projects'] as $id => $p) { if ($p['active'] && $p['deadline'] && $p['deadline'] < $today && self::sees($v, $id, null)) { $r['projects'][] = ['title' => $p['name'], 'url' => '/projects/'.$id, 'days' => $days($p['deadline']), 'who' => $names((int) $p['manager_id'] ?: null)]; } } }
    usort($r['projects'], static fn ($a, $c) => $c['days'] <=> $a['days']);
    $sent = $weekly = $dailies = [];
    foreach ($f['reports'] as $w) {
      if (!self::seesReport($v, $w) || !isset($b['users'][(int) $w['user_id']])) { continue; }
      $daily = $w['type'] === 'daily'; if ($daily) { $dailies[(int) $w['user_id']] = true; } else { $weekly[(int) $w['user_id']] = true; }
      if ($w['period_start'] <= $d['day']) { $sent[(int) $w['user_id']] = (int) $w['id']; }
      $made = substr((string) $w['created_at'], 0, 10);
      if (preg_match(self::NO_BLOCKER, trim((string) $w['blockers'])) || ($daily ? $w['period_start'] < $d['day'] : $made < $d['day'] || (!$d['current'] && $made >= $d['to']))) { continue; }
      $u = $b['users'][(int) $w['user_id']];
      $r['blockers'][] = ['kind' => 'blocker', 'title' => str_limit(self::plain((string) $w['blockers']), 200), 'url' => '/work-reports/'.$w['id'], 'uid' => (int) $u['id'], 'who' => $u['name'], 'avatar' => $u['avatar'], 'gone' => false, 'pid' => 0, 'project' => '', 'note' => 'From the '.$w['type'].' report', 'id' => 0, 'edit' => false]; }
    $r['stuck'] = [...$r['blockers'], ...$r['stuck']];
    $r['n'] = ['done' => count($r['done']), 'late' => count($r['late']) + count($r['projects']), 'stuck' => count($r['stuck']), 'today' => count($r['today'])];
    return $r + ['sent' => $sent, 'weekly' => array_diff_key($weekly, $dailies), 'extra' => self::extra($v, $f)]; }

  /** More lines at the top of the page, e.g. new client requests: list of [icon, text, url]. Called for each manager in the cron too, so shared data comes from load(). */
  private static function extra(array $v, array $f): array {
    $n = ClientRequests::openFor($v['user'], $f['requests'], $v['all'] ? null : $v['see']);
    return $n ? [['message', plural($n, 'new client request'), '/client-requests']] : []; }

  /** One row per person: hours and projects of the day, tasks finished, update sent (whoever writes only weekly reports misses none), away. */
  private static function people(array $v, array $b, array $f, array $d, array $r): array {
    $u = $v['user']; $out = []; $done = array_count_values(array_filter(array_column($r['done'], 'uid')));
    $time = feature_on('attendance') && Gate::allows('attendance.view_all', $u); $team = $time ? \Modules\Attendance\Services\Team::memberIds($u) : [];
    $ids = array_keys($v['people']); $off = $ids && Modules::enabled('hr') ? array_filter(LeaveService::schedules($ids), static fn ($s) => WorkWeek::weight($d['day'], $s['off_days'], $s['saturday']) <= 0) : [];
    $reports = feature_on('work_reports') && $v['approve'];
    foreach ($ids as $id) {
      $p = $b['users'][$id]; $t = $time && ($team === null || in_array($id, $team, true)) ? ($f['time'][$id] ?? []) : null;
      $sec = $t === null ? null : (int) array_sum(array_column($t, 's')); $extra = $t ? (int) array_sum(array_column($t, 'total')) - $sec : 0; $away = $f['leave'][$d['day']][$id] ?? null;
      $on = array_values(array_unique(array_filter(array_map(static fn ($x) => (int) $x['s'] >= 60 ? ($b['projects'][(int) $x['pid']]['name'] ?? 'Time without a project') : '', $t ?? []))));
      $sent = $r['sent'][$id] ?? 0; $n = $done[$id] ?? 0;
      if ($p['role_slug'] === 'super_admin' && !$sec && !$n && !$sent) { continue; }
      $out[] = ['id' => $id, 'name' => $p['name'], 'avatar' => $p['avatar'], 'sec' => $sec, 'extra' => $extra, 'on' => $on, 'done' => $n, 'away' => $away, 'off' => isset($off[$id]),
        'report' => $sent, 'missing' => $reports && !$sent && !isset($r['weekly'][$id]) && $d['day'] < date('Y-m-d') && $away !== 'full' && !isset($off[$id]) && $p['role_slug'] !== 'super_admin' && Gate::allows('projects.reports.submit', $p)]; }
    return $out; }

  /** The whole summary for one person (null: nothing to manage). */
  public static function forUser(array $u, ?string $date = null, bool $people = false): ?array {
    if (!self::allowed($u)) { return null; }
    $b = self::base((int) $u['id']); $v = $b['viewers'][(int) $u['id']] ?? null; if (!$v) { return null; }
    $d = self::day($date); $f = self::load($b, $d, $people); $r = self::build($v, $b, $f, $d) + $d;
    if ($people) { $r['people'] = self::people($v, $b, $f, $d, $r); $r['away'] = array_values(array_map(static fn ($id) => $b['users'][$id] + ['half' => $f['leave'][date('Y-m-d')][$id] === 'half'], array_keys(array_intersect_key($f['leave'][date('Y-m-d')] ?? [], $v['people'])))); }
    return $r; }

  /** The most urgent lines of others: oldest late work first, and always room for somebody who is stuck. */
  private static function urgent(array $r, int $uid, int $n = 3): array {
    $late = array_values(array_filter($r['late'], static fn ($t) => $t['uid'] !== $uid)); $stuck = $r['stuck'];
    return array_slice([...array_slice($late, 0, $n - ($stuck ? 1 : 0)), ...$stuck, ...array_slice($late, $n - 1)], 0, $n); }

  /* ---------- dashboard and notification ---------- */

  /** Dashboard card: the numbers and three urgent lines. Own late tasks and late projects are already in "Needs your attention". */
  public static function widget(array $u): string|array {
    $r = self::forUser($u); if (!$r) { return ''; }
    return ['html' => View::partial('projects::widgets/morning', ['r' => $r, 'lines' => self::urgent($r, (int) $u['id'])]), 'order' => $r['n']['late'] || $r['n']['stuck'] ? 12 : 45]; }

  /** "Morning summary: 6 finished, 3 late, 2 stuck" (parts without a number are left out; '' = nothing to tell). */
  public static function headline(array $n): string {
    $p = array_filter([$n['done'] ? $n['done'].' finished' : '', $n['late'] ? $n['late'].' late' : '', $n['stuck'] ? $n['stuck'].' stuck' : '', $n['today'] && !$n['late'] && !$n['stuck'] ? $n['today'].' due today' : '']);
    return $p ? 'Morning summary: '.implode(', ', $p) : ''; }

  /** Daily cron: one notification per manager with something to show, on working days, never twice a day. */
  public static function send(): string {
    if (!self::on()) { return 'switched off'; }
    $today = date('Y-m-d'); if (!self::working($today)) { return 'not a working day'; }
    if (Settings::get('projects.morning_sent_on') === $today) { return 'already sent today'; }
    $b = self::base(); if (!$b['viewers']) { return 'nobody to tell'; }
    /* noted first: a run that breaks off does not tell the same people again */
    Settings::set('projects.morning_sent_on', $today);
    $d = self::day(); $f = self::load($b, $d, false); $n = 0;
    foreach ($b['viewers'] as $id => $v) {
      $r = self::build($v, $b, $f, $d); $t = self::headline($r['n']); if ($t === '') { continue; }
      Notify::user($id, $t, implode("\n", array_map(static fn ($x) => '• '.str_limit($x['title'], 70).' ('.implode(', ', array_filter([$x['who'], isset($x['days']) ? plural($x['days'], 'day').' late' : 'stuck'])).')', self::urgent($r, $id))), self::URL, false, 'sun'); $n++; }
    return 'told '.plural($n, 'manager'); } }
