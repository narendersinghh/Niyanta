<?php
namespace Modules\Reports\Services;
use Core\{DB, Gate, Modules};
use Modules\Crm\Services\ClientAccess;
use Modules\Projects\Services\ProjectAccess;

/**
 * Builds the four performance reports (project managers, team members, projects, clients) and their detail pages from Metrics. Whoever holds
 * reports.view sees the whole company. Amounts (budgets, pay, what a client owes) are never part of a list or a download: only whether a client
 * paid on time; the invoice list on a client's page shows them to readers who may open invoices. Parts of switched-off features are left out:
 * a missing key in a row means "not measured", so views and downloads skip it.
 */
final class Reports {
  public const TABS = ['managers' => ['Project managers', 'briefcase'], 'members' => ['Team member performance', 'users'], 'projects' => ['Projects', 'folder'], 'clients' => ['Clients', 'building']];
  public const LIMIT = 15;

  public static function on(string $f): bool { return match ($f) { 'time' => feature_on('attendance'), 'reports' => feature_on('work_reports'), 'hr' => Modules::enabled('hr'), default => feature_on($f) }; }

  /** Tabs that have something to show with the features switched on. */
  public static function tabs(): array { return array_filter(self::TABS, static fn (string $t) => in_array($t, ['managers', 'members'], true) || self::on($t), ARRAY_FILTER_USE_KEY); }

  private static function now(): string { return date('Y-m-d H:i:s'); }
  private const CLIENT = "COALESCE(NULLIF(c.company,''), c.name)";
  private const PID = 'COALESCE(te.project_id, t.project_id)';

  /** "Manager, HR" when somebody has several roles. */
  private static function roles(array $u): array { $u['role'] = Gate::roleNames(['id' => $u['id'], 'role_name' => $u['role']]); return $u; }

  /** Rows sorted by status (worst first), then by name. */
  private static function sort(array $rows): array {
    $o = ['risk' => 0, 'warn' => 1, 'ok' => 2, 'hold' => 3, 'done' => 4];
    uasort($rows, static fn ($a, $b) => [$o[$a['health'][0]], mb_strtolower($a['name'])] <=> [$o[$b['health'][0]], mb_strtolower($b['name'])]);
    return $rows; }

  /** Restrictions for Metrics::trend() and the overdue list: kind managers | members | projects | clients, with an id for a detail page; $show as in projects(). A list's chart covers exactly its rows. */
  public static function scope(string $kind, int $id = 0, string $show = 'open'): array {
    $pr = self::on('projects'); $s = [];
    if (!$id) {
      $live = "(SELECT au.id FROM users au WHERE au.status='active')"; $w = ['completed' => "p.status='completed'", 'all' => '1=1'][$show] ?? Metrics::OPEN;
      [$t, $h] = match ($kind) { 'members' => [["t.assignee_id IN $live", []], ["te.user_id IN $live", []]], 'clients' => [["c.status IN ('active','on_hold')", []], [self::PID." IN (SELECT p.id FROM projects p JOIN clients c ON c.id=p.client_id WHERE c.status IN ('active','on_hold'))", []]], default => [[$w, []], [self::PID." IN (SELECT p.id FROM projects p LEFT JOIN clients c ON c.id=p.client_id WHERE $w)", []]] }; }
    elseif ($kind === 'members') { $t = ['t.assignee_id=?', [$id]]; $h = ['te.user_id=?', [$id]]; }
    elseif ($kind === 'projects') { $t = ['t.project_id=?', [$id]]; $h = [self::PID.'=?', [$id]]; }
    elseif ($kind === 'clients') { $t = ['p.client_id=?', [$id]]; $h = [self::PID.' IN (SELECT id FROM projects WHERE client_id=?)', [$id]]; }
    if ($kind === 'managers') {
      if ($people = self::hasTeam($id ?: null)) { $w = 'IN (SELECT tu.id FROM users tu WHERE '.self::TEAM.($id ? ' AND tu.manager_id=?' : '').')'; $a = $id ? [$id] : []; $t = ["t.assignee_id $w", $a]; $h = ["te.user_id $w", $a]; }
      else { [$o, $a] = Metrics::own($id ?: null); $t = ["t.project_id IN (SELECT o.pid FROM ($o) o)", $a]; $h = [self::PID." IN (SELECT o.pid FROM ($o) o)", $a]; } }
    else { $people = $kind === 'members'; }
    if ($pr) { $s['tasks'] = $t; }
    if ($people && self::on('todos')) { $s['todos'] = $t; }
    if (self::on('time') && ($pr || $people)) { $s['hours'] = $h; }
    return $s; }

  /** Somebody (alias tu) who reports to an active manager. */
  private const TEAM = "tu.status='active' AND tu.manager_id IN (SELECT tm.id FROM users tm WHERE tm.status='active')";
  /** Does anybody report to this manager (or, without an id, to anyone)? A manager's numbers are then those of the team, else those of the projects. */
  public static function hasTeam(?int $id = null): bool { return (bool) DB::value('SELECT 1 FROM users tu WHERE '.self::TEAM.($id ? ' AND tu.manager_id=?' : '').' LIMIT 1', $id ? [$id] : []); }

  /** SQL conditions that put users row u among the managers: people report to them, the manager role (main or extra), an open project, or a client that is not inactive. */
  private static function managerSql(): array {
    $w = ["EXISTS (SELECT 1 FROM users tu WHERE tu.manager_id=u.id AND tu.status='active')", Gate::roleSql('u', "(SELECT mr.id FROM roles mr WHERE mr.slug='manager')")];
    if (self::on('projects')) { $w[] = "EXISTS (SELECT 1 FROM projects mp WHERE mp.manager_id=u.id AND mp.status IN ('active','on_hold'))"; }
    if (self::on('clients')) { $w[] = "EXISTS (SELECT 1 FROM client_managers mcm JOIN clients mc ON mc.id=mcm.client_id WHERE mcm.user_id=u.id AND mc.status<>'inactive')"; }
    return $w; }

  /**
   * Reporting managers: active people others report to, with the manager role (also as an extra role), or who manage a project or a client. Tasks and team hours are
   * those of the people who report to them (staff, with each person's own numbers); a manager without a team is measured by the projects they manage (of).
   */
  public static function managers(Period $p, ?int $id = null): array {
    $pr = self::on('projects'); $cl = self::on('clients'); $w = self::managerSql(); $rows = [];
    foreach (DB::all("SELECT u.id, u.name, u.avatar, u.designation, r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND (".implode(' OR ', $w).')'.($id ? ' AND u.id=?' : '').' ORDER BY u.name', $id ? [$id] : []) as $u) { $rows[(int) $u['id']] = self::roles($u); }
    if (!$rows) { return []; }
    [$own, $oa] = Metrics::own($id); $now = self::now(); $m = []; $time = self::on('time');
    $work = $pr || self::on('todos'); $teams = []; $all = null; foreach (self::members($p, null, $all) as $i => $x) { if ($x['manager_id'] && isset($rows[$x['manager_id']])) { $teams[$x['manager_id']][$i] = $x; } }
    if ($pr) {
      $m['projects'] = Metrics::projects($p, 'o.uid', "JOIN ($own) o ON o.pid=p.id", $oa); $m['delivery'] = Metrics::delivery($p, 'o.uid', "JOIN ($own) o ON o.pid=p.id", $oa);
      $m['tasks'] = Metrics::tasks($p, 'o.uid', "JOIN ($own) o ON o.pid=t.project_id", $oa);
      if ($time) { $m['team_hours'] = Metrics::hours($p, 'o.uid', "JOIN ($own) o ON o.pid=".self::PID, $oa); } }
    if ($time) { $m['hours'] = $all ?? Metrics::hours($p, 'te.user_id', '', [], $id ? 'te.user_id=?' : '1=1', $id ? [$id] : []); }
    if ($cl) {
      $m['clients'] = DB::pairs("SELECT cm.user_id, COUNT(*) FROM client_managers cm JOIN clients c ON c.id=cm.client_id WHERE c.status<>'inactive'".($id ? ' AND cm.user_id=?' : '').' GROUP BY cm.user_id', $id ? [$id] : []);
      $m['logs'] = Metrics::logs($p, $id); }
    if (self::on('meetings')) { $m['meetings'] = Metrics::meetings($p, $now, $id); }
    if (self::on('reports')) { $m['reviews'] = Metrics::reviews($p); }
    $last = Metrics::lastActive(array_keys($rows));
    foreach ($rows as $u => &$r) {
      if ($pr) { $r['projects'] = ($m['projects'][$u] ?? []) + ['active' => 0, 'on_hold' => 0, 'overdue' => 0, 'open_n' => 0, 'progress' => null]; $r['delivery'] = $m['delivery'][$u] ?? Metrics::onTime(null); }
      $team = $teams[$u] ?? []; $r['staff'] = $team; $r['of'] = $team ? 'team' : 'projects';
      if ($work) { $r['tasks'] = $team ? Metrics::add(array_column($team, 'tasks')) : ($m['tasks'][$u] ?? Metrics::tally(null)); }
      if ($time) { $r['hours'] = $m['hours'][$u] ?? ['cur' => 0, 'prev' => 0]; $r['team_hours'] = $team ? ['cur' => (int) array_sum(array_column($team, 'hours')), 'prev' => (int) array_sum(array_column($team, 'hours_prev'))] : ($m['team_hours'][$u] ?? ['cur' => 0, 'prev' => 0]); $r['team_expected'] = (int) array_sum(array_column($team, 'expected')); }
      if ($cl) { $r['clients'] = (int) ($m['clients'][$u] ?? 0); $r['logs'] = $m['logs'][$u] ?? ['cur' => 0, 'prev' => 0]; }
      if (isset($m['meetings'])) { $r['meetings'] = $m['meetings'][$u] ?? ['held' => 0, 'prev' => 0, 'planned' => 0]; }
      if (isset($m['reviews'])) { $v = $m['reviews'][$u] ?? []; $r['reviewed'] = $v['reviewed'] ?? 0; $r['waiting'] = $v['waiting'] ?? 0; $r['waiting_since'] = $v['since'] ?? null; }
      $r['last_active'] = $last[$u] ?? null;
      $r['health'] = Health::manager($r, $now); }
    unset($r);
    return self::sort($rows); }

  /** Everyone with an active account (super admins only when they have tasks or hours of their own). $hours gets the tracked time of every person counted, for managers(). */
  public static function members(Period $p, ?int $id = null, ?array &$hours = null): array {
    $rows = [];
    foreach (DB::all("SELECT u.id, u.name, u.avatar, u.designation, u.department, u.joined_on, u.manager_id, tm.name AS reports_to, r.name AS role, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN users tm ON tm.id=u.manager_id AND tm.status='active' WHERE u.status='active'".($id ? ' AND u.id=?' : '').' ORDER BY u.name', $id ? [$id] : []) as $u) { $rows[(int) $u['id']] = self::roles($u); }
    if (!$rows) { return []; }
    $pr = self::on('projects'); $time = self::on('time'); $work = $pr || self::on('todos'); $a1 = $id ? [$id] : [];
    $tasks = $work ? Metrics::people($p, $id) : [];
    $hours = $time ? Metrics::hours($p, 'te.user_id', '', [], $id ? 'te.user_id=?' : '1=1', $a1) : [];
    if (!$id) { $rows = array_filter($rows, static fn ($r, $u) => $r['role_slug'] !== 'super_admin' || !empty($tasks[$u]['open']) || !empty($tasks[$u]['done']) || !empty($hours[$u]['cur']), ARRAY_FILTER_USE_BOTH); if (!$rows) { return []; } }
    $ids = array_keys($rows); $n = $present = $leave = $days = $sched = []; $L = \Modules\Hr\Services\LeaveService::class; $hr = self::on('hr');
    if ($pr) { $n = Metrics::projects($p, 'x.uid', 'JOIN (SELECT pm.user_id AS uid, pm.project_id AS pid FROM project_members pm UNION SELECT mp.manager_id AS uid, mp.id AS pid FROM projects mp WHERE mp.manager_id IS NOT NULL) x ON x.pid=p.id', [], $id ? 'x.uid=?' : '1=1', $a1); }
    if ($time) { $present = DB::pairs("SELECT user_id, SUM(CASE status WHEN 'present' THEN 1 WHEN 'half_day' THEN 0.5 ELSE 0 END) FROM attendance WHERE work_date BETWEEN ? AND ?".($id ? ' AND user_id=?' : '').' GROUP BY user_id', [$p->from, $p->end, ...$a1]); }
    $lv = $hr && self::on('leave');
    if ($lv) { $leave = $L::approvedLeaveDaysMany($ids, $p->from, $p->end); }
    if ($time && $hr) { $days = $L::workingDaysMany($ids, $p->from, $p->end); $sched = $L::schedules($ids); }
    $plan = $lv && $L::flexible(); /* flexible hours: leave does not lower the hours of the month */
    $last = Metrics::lastActive($ids);
    foreach ($rows as $u => &$r) {
      if ($work) { $r['tasks'] = $tasks[$u] ?? Metrics::tally(null); }
      if ($pr) { $r['project_n'] = $n[$u]['open_n'] ?? 0; }
      if ($time) {
        $r['hours'] = $hours[$u]['cur'] ?? 0; $r['hours_prev'] = $hours[$u]['prev'] ?? 0; $r['present'] = (float) ($present[$u] ?? 0);
        if (isset($sched[$u])) {
          $wd = $r['joined_on'] && $r['joined_on'] > $p->from ? ($r['joined_on'] > $p->end ? 0.0 : $L::workingDaysFor($u, $r['joined_on'], $p->end)) : (float) ($days[$u] ?? 0);
          $r['workdays'] = $plan ? $wd : max(0.0, $wd - ($leave[$u] ?? 0)); $r['expected'] = (int) round($r['workdays'] * $sched[$u]['hours_per_day'] * 3600); } }
      if ($lv) { $r['leave'] = (float) ($leave[$u] ?? 0); }
      $r['last_active'] = $last[$u] ?? null;
      $r['health'] = Health::member($r);
      unset($r['role_slug'], $r['joined_on']); }
    unset($r);
    return self::sort($rows); }

  /** Projects. $f: show (open | completed | all) for the list, or one of id, own (manager id), member, client. */
  public static function projects(Period $p, array $f = []): array {
    if (!self::on('projects')) { return []; }
    $w = Metrics::OPEN; $a = []; $join = '';
    if (isset($f['id'])) { $w = 'p.id=?'; $a = [$f['id']]; }
    elseif (isset($f['own'])) { [$o, $oa] = Metrics::own($f['own']); $w .= " AND p.id IN (SELECT o.pid FROM ($o) o)"; $a = $oa; }
    elseif (isset($f['member'])) { $w .= ' AND (p.manager_id=? OR p.id IN (SELECT pm.project_id FROM project_members pm WHERE pm.user_id=?))'; $a = [$f['member'], $f['member']]; }
    elseif (isset($f['client'])) { $w = "p.status<>'inactive' AND p.client_id=?"; $a = [$f['client']]; }
    elseif (($f['show'] ?? '') === 'completed') { $w = "p.status='completed'"; }
    elseif (($f['show'] ?? '') === 'all') { $w = '1=1'; }
    $rows = [];
    foreach (DB::all("SELECT p.id, p.name, p.code, p.status, p.progress, p.start_date, p.deadline, p.completed_on, p.estimated_hours, p.client_id, p.manager_id, ".self::CLIENT." AS client, c.status AS client_status, u.name AS manager, u.avatar AS manager_avatar
      FROM projects p LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users u ON u.id=p.manager_id WHERE $w ORDER BY p.name", $a) as $r) { $rows[(int) $r['id']] = $r; }
    if (!$rows) { return []; }
    $ids = array_keys($rows); $in = DB::in($ids);
    $tasks = Metrics::tasks($p, 't.project_id', '', [], "t.project_id IN $in", $ids);
    $status = []; foreach (DB::all("SELECT project_id, status, COUNT(*) AS n FROM tasks WHERE project_id IN $in GROUP BY project_id, status", $ids) as $r) { $status[(int) $r['project_id']][$r['status']] = (int) $r['n']; }
    $ms = []; foreach (DB::all("SELECT project_id, COUNT(*) AS n, SUM(status='completed') AS done, SUM(status<>'completed' AND due_date<?) AS late, MIN(CASE WHEN status<>'completed' AND due_date>=? THEN due_date END) AS next_due FROM milestones WHERE project_id IN $in GROUP BY project_id", [$p->today, $p->today, ...$ids]) as $r) { $ms[(int) $r['project_id']] = $r; }
    $team = []; foreach (DB::all("SELECT pm.project_id, u.id, u.name, u.avatar FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE u.status='active' AND pm.project_id IN $in ORDER BY u.name", $ids) as $r) { $team[(int) $r['project_id']][] = $r; }
    $hours = self::on('time') ? Metrics::hours($p, self::PID, '', [], self::PID." IN $in", $ids) : null;
    foreach ($rows as $i => &$r) {
      if ($r['client_status'] === 'inactive' && $r['status'] !== 'completed') { $r['status'] = 'inactive'; }
      if (!self::on('clients')) { $r['client'] = null; }
      $r['progress'] = (int) $r['progress']; $r['tasks'] = $tasks[$i] ?? Metrics::tally(null); $r['by_status'] = ($status[$i] ?? []) + ['todo' => 0, 'in_progress' => 0, 'review' => 0, 'done' => 0]; $r['team'] = $team[$i] ?? [];
      $r['ms'] = (int) ($ms[$i]['n'] ?? 0); $r['ms_done'] = (int) ($ms[$i]['done'] ?? 0); $r['ms_late'] = (int) ($ms[$i]['late'] ?? 0); $r['ms_next'] = $ms[$i]['next_due'] ?? null;
      if ($hours !== null) { $r['hours'] = $hours[$i] ?? ['cur' => 0, 'prev' => 0]; }
      $r['health'] = Health::project($r, $p->today); }
    unset($r);
    return self::sort($rows); }

  /** Clients that are active or on hold (leads and inactive ones only on their own detail page). $manager: only that person's clients. */
  public static function clients(Period $p, ?int $id = null, ?int $manager = null): array {
    if (!self::on('clients')) { return []; }
    $w = $id ? 'c.id=?' : "c.status IN ('active','on_hold')".($manager ? ' AND c.id IN (SELECT cm.client_id FROM client_managers cm WHERE cm.user_id=?)' : ''); $a = $id ? [$id] : ($manager ? [$manager] : []);
    $rows = []; foreach (DB::all('SELECT c.id, '.self::CLIENT." AS name, c.status, c.industry FROM clients c WHERE $w ORDER BY name", $a) as $r) { $rows[(int) $r['id']] = $r; }
    if (!$rows) { return []; }
    $ids = array_keys($rows); $in = DB::in($ids); $pr = self::on('projects'); $now = self::now(); [$x, $y, $px, $py] = $p->bounds(); $time = $pr && self::on('time');
    $proj = $pr ? Metrics::projects($p, 'p.client_id', '', [], "p.client_id IN $in", $ids) : [];
    $tasks = $pr ? Metrics::tasks($p, 'p.client_id', '', [], "p.client_id IN $in", $ids) : [];
    $del = $pr ? Metrics::delivery($p, 'p.client_id', '', [], "p.client_id IN $in", $ids) : []; $pay = self::on('invoices') ? Metrics::payments($p, $ids) : null;
    $hours = $time ? Metrics::hours($p, 'p.client_id', 'JOIN projects p ON p.id='.self::PID, [], "p.client_id IN $in", $ids) : [];
    $log = []; $live = "COALESCE(a.meeting_status,'')<>'cancelled'";
    foreach (DB::all("SELECT a.client_id, MAX(CASE WHEN a.type IN ".Metrics::CONTACT." AND $live AND a.occurred_at<=? THEN a.occurred_at END) AS last_contact, MIN(CASE WHEN a.type='meeting' AND $live AND a.occurred_at>? THEN a.occurred_at END) AS next_meeting,
      SUM(a.type NOT IN ('payment','assignment') AND $live AND a.occurred_at>=? AND a.occurred_at<?) AS cur, SUM(a.type NOT IN ('payment','assignment') AND $live AND a.occurred_at>=? AND a.occurred_at<?) AS prev FROM client_activities a WHERE a.client_id IN $in GROUP BY a.client_id", [$now, $now, $x, $y, $px, $py, ...$ids]) as $r) { $log[(int) $r['client_id']] = $r; }
    $mg = []; foreach (DB::all("SELECT cm.client_id, u.id, u.name, u.avatar FROM client_managers cm JOIN users u ON u.id=cm.user_id WHERE u.status='active' AND cm.client_id IN $in ORDER BY u.name", $ids) as $r) { $mg[(int) $r['client_id']][] = $r; }
    foreach ($rows as $i => &$r) {
      if ($pr) { $r['projects'] = ($proj[$i] ?? []) + ['active' => 0, 'on_hold' => 0, 'overdue' => 0, 'open_n' => 0, 'progress' => null]; $r['delivery'] = $del[$i] ?? Metrics::onTime(null); $r['tasks'] = $tasks[$i] ?? Metrics::tally(null); if ($time) { $r['hours'] = $hours[$i] ?? ['cur' => 0, 'prev' => 0]; } }
      if ($pay !== null) { $r['pay'] = $pay[$i] ?? Metrics::paid(null); }
      $r['last_contact'] = $log[$i]['last_contact'] ?? null; $r['logs'] = ['cur' => (int) ($log[$i]['cur'] ?? 0), 'prev' => (int) ($log[$i]['prev'] ?? 0)];
      if (self::on('meetings')) { $r['next_meeting'] = $log[$i]['next_meeting'] ?? null; }
      $r['managers'] = $mg[$i] ?? [];
      $r['health'] = $r['status'] === 'on_hold' ? ['hold', ['On hold']] : ($r['status'] === 'inactive' ? ['hold', ['Inactive']] : Health::client($r, $now)); }
    unset($r);
    return self::sort($rows); }

  /** Rows of a tab. */
  public static function rows(string $tab, Period $p, string $show = 'open'): array { return match ($tab) { 'managers' => self::managers($p), 'members' => self::members($p), 'projects' => self::projects($p, ['show' => $show]), 'clients' => self::clients($p) }; }

  /** Company totals above a tab. Projects shared by several client managers count once. */
  public static function totals(string $tab, Period $p, array $rows): array {
    $sum = static fn (callable $f): int => (int) array_sum(array_map($f, $rows)); $t = [];
    if ($tab === 'managers' && ($team = array_filter($rows, static fn ($r) => $r['staff']))) { /* everybody has one manager, so nobody counts twice */
      if (isset(reset($team)['tasks'])) { $t['tasks'] = Metrics::add(array_column($team, 'tasks')); }
      if (isset(reset($team)['team_hours'])) { $h = array_column($team, 'team_hours'); $t['hours'] = ['cur' => (int) array_sum(array_column($h, 'cur')), 'prev' => (int) array_sum(array_column($h, 'prev'))]; }
      $t['people'] = array_sum(array_map(static fn ($r) => count($r['staff']), $team)); }
    elseif ($tab === 'managers' && self::on('projects')) {
      $s = self::scope('managers'); $t['tasks'] = Metrics::tasks($p, '(t.id>0)', '', [], ...$s['tasks'])[1] ?? Metrics::tally(null);
      if (isset($s['hours'])) { $t['hours'] = Metrics::hours($p, '(te.id>0)', '', [], ...$s['hours'])[1] ?? ['cur' => 0, 'prev' => 0]; } }
    elseif ($rows && isset(reset($rows)['tasks'])) {
      $t['tasks'] = Metrics::add(array_column($rows, 'tasks')); }
    if ($tab === 'clients' && $rows) {
      if (isset(reset($rows)['delivery'])) { $o = []; foreach (['finished', 'fin_ok', 'fin_late', 'run_ok', 'run_late', 'undated'] as $k) { $o[$k] = $sum(static fn ($r) => $r['delivery'][$k]); } $t['delivery'] = Metrics::onTime($o); }
      if (isset(reset($rows)['pay'])) { $o = []; foreach (['n', 'open_n', 'ontime', 'late', 'unpaid', 'overdue', 'y_ok', 'y_bad'] as $k) { $o[$k] = $sum(static fn ($r) => $r['pay'][$k]); } $t['pay'] = Metrics::paid($o); } }
    if (!isset($t['hours']) && $rows && isset(reset($rows)['hours'])) { $t['hours'] = $tab === 'members' ? ['cur' => $sum(static fn ($r) => $r['hours']), 'prev' => $sum(static fn ($r) => $r['hours_prev'])] : ['cur' => $sum(static fn ($r) => $r['hours']['cur']), 'prev' => $sum(static fn ($r) => $r['hours']['prev'])]; }
    $t['health'] = array_count_values(array_map(static fn ($r) => $r['health'][0], $rows)); $t['n'] = count($rows);
    return $t; }

  /** The longest overdue project tasks of a detail page. */
  public static function overdue(Period $p, array $scope): array {
    if (!isset($scope['tasks'])) { return []; }
    return DB::all('SELECT t.id, t.title, t.due_date, t.priority, t.status, t.project_id, p.name AS project, u.id AS uid, u.name AS assignee FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN clients c ON c.id=p.client_id LEFT JOIN users u ON u.id=t.assignee_id WHERE t.status<>\'done\' AND t.due_date<? AND '.Metrics::OPEN.' AND '.$scope['tasks'][0].' ORDER BY t.due_date, t.id LIMIT '.self::LIMIT, [$p->today, ...$scope['tasks'][1]]); }

  /** Project tasks a person finished in the range, newest first (due_date against completed_at says whether it was on time). */
  private static function finished(Period $p, int $uid): array {
    return DB::all("SELECT t.id, t.title, t.due_date, DATE(t.completed_at) AS done_on, t.project_id, p.name AS project FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.assignee_id=? AND t.status='done' AND t.completed_at>=? AND t.completed_at<? ORDER BY t.completed_at DESC, t.id DESC LIMIT ".self::LIMIT, [$uid, ...array_slice($p->bounds(), 0, 2)]); }

  /** Client and project meetings a person took part in during the range, newest first. Meetings inside the team are only counted, not named. */
  private static function events(Period $p, int $uid): array {
    if (!self::on('meetings') || !self::on('clients')) { return []; }
    return DB::all("SELECT a.id, a.title, a.occurred_at, ".self::CLIENT." AS client, p.name AS project FROM client_activities a LEFT JOIN clients c ON c.id=a.client_id LEFT JOIN projects p ON p.id=a.project_id WHERE a.type='meeting' AND COALESCE(a.meeting_status,'')<>'cancelled' AND (a.client_id IS NOT NULL OR a.project_id IS NOT NULL) AND a.occurred_at>=? AND a.occurred_at<? AND a.occurred_at<=?
      AND (a.user_id=? OR EXISTS (SELECT 1 FROM meeting_attendees ma WHERE ma.activity_id=a.id AND ma.user_id=? AND COALESCE(ma.response,'')<>'no')) ORDER BY a.occurred_at DESC, a.id DESC LIMIT 10", [...array_slice($p->bounds(), 0, 2), self::now(), $uid, $uid]); }

  /** Names for the "choose one" menu of a tab: [id => name], the open page's own entry always included. */
  public static function names(string $tab, int $id = 0): array {
    return match ($tab) {
      'managers' => DB::pairs("SELECT u.id, u.name FROM users u WHERE u.status='active' AND (".implode(' OR ', self::managerSql()).') ORDER BY u.name'),
      'members' => DB::pairs("SELECT id, name FROM users WHERE status='active' ORDER BY name"),
      'projects' => DB::pairs('SELECT p.id, p.name FROM projects p LEFT JOIN clients c ON c.id=p.client_id WHERE '.Metrics::OPEN.' OR p.id=? ORDER BY p.name', [$id]),
      'clients' => DB::pairs('SELECT c.id, '.self::CLIENT." FROM clients c WHERE c.status IN ('active','on_hold') OR c.id=? ORDER BY 2", [$id]) }; }

  /** Who did the work inside a scope (a manager's projects, a project, a client): [id, name, avatar, tasks, hours], most work first. */
  public static function people(Period $p, array $scope): array {
    if (!isset($scope['tasks'])) { return []; }
    $t = Metrics::tasks($p, 't.assignee_id', '', [], 't.assignee_id IS NOT NULL AND '.$scope['tasks'][0], $scope['tasks'][1]);
    $h = isset($scope['hours']) ? Metrics::hours($p, 'te.user_id', '', [], ...$scope['hours']) : [];
    $ids = array_keys($t + $h); if (!$ids) { return []; }
    $out = [];
    foreach (DB::all('SELECT id, name, avatar FROM users WHERE id IN '.DB::in($ids), $ids) as $u) { $i = (int) $u['id']; $u['tasks'] = $t[$i] ?? Metrics::tally(null); if (isset($scope['hours'])) { $u['hours'] = $h[$i] ?? ['cur' => 0, 'prev' => 0]; } if ($u['tasks']['done'] || $u['tasks']['open'] || !empty($u['hours']['cur'])) { $out[] = $u; } }
    usort($out, static fn ($a, $b) => [$b['tasks']['done'], $b['hours']['cur'] ?? 0, $b['tasks']['overdue']] <=> [$a['tasks']['done'], $a['hours']['cur'] ?? 0, $a['tasks']['overdue']]);
    return $out; }

  /** Everything of one detail page, or null when there is nothing (or nobody) to report on. */
  public static function detail(string $tab, int $id, Period $p): ?array {
    $row = (match ($tab) { 'managers' => self::managers($p, $id), 'members' => self::members($p, $id), 'projects' => self::projects($p, ['id' => $id]), 'clients' => self::clients($p, $id) })[$id] ?? null;
    if (!$row) { return null; }
    $s = self::scope($tab, $id);
    $d = ['row' => $row, 'trend' => Metrics::trend($p, $s), 'overdue' => empty($row['tasks']['overdue']) ? [] : self::overdue($p, $s)];
    if ($tab !== 'projects') { $d['projects'] = self::projects($p, [['managers' => 'own', 'members' => 'member', 'clients' => 'client'][$tab] => $id]); }
    if ($tab !== 'members' && empty($row['staff'])) { $d['people'] = self::people($p, $s); }
    if ($tab === 'managers' || $tab === 'members') { $d['events'] = self::events($p, $id); }
    if ($tab === 'members' && isset($s['tasks'])) { $d['finished'] = self::finished($p, $id); }
    if ($tab === 'clients' && isset($row['pay'])) { $d['invoices'] = Metrics::invoices($id); }
    if ($tab === 'managers') { $d['clients'] = self::clients($p, null, $id); }
    if ($tab === 'members') { $d['also'] = self::isManager($id) ? 'managers' : null; }
    if ($tab === 'projects') {
      $d['milestones'] = DB::all('SELECT title, due_date, status, completed_at FROM milestones WHERE project_id=? ORDER BY position, due_date IS NULL, due_date, id', [$id]);
      if (self::on('time')) { $d['total_seconds'] = (int) (DB::value('SELECT SUM('.\Modules\Attendance\Services\TimeService::secondsSql('te.').") FROM time_entries te WHERE te.status NOT IN ('rejected','pending') AND te.project_id=?", [$id]) ?? 0)
        + (int) (DB::value('SELECT STRAIGHT_JOIN SUM('.\Modules\Attendance\Services\TimeService::secondsSql('te.').") FROM tasks t JOIN time_entries te ON te.task_id=t.id WHERE t.project_id=? AND te.project_id IS NULL AND te.status NOT IN ('rejected','pending')", [$id]) ?? 0); } }
    if ($tab === 'clients') { $d['log'] = DB::all("SELECT a.type, a.title, a.occurred_at, u.name AS author, p.name AS project FROM client_activities a LEFT JOIN users u ON u.id=a.user_id LEFT JOIN projects p ON p.id=a.project_id WHERE a.client_id=? AND a.type NOT IN ('payment','assignment') AND COALESCE(a.meeting_status,'')<>'cancelled' AND a.occurred_at<=? ORDER BY a.occurred_at DESC, a.id DESC LIMIT 8", [$id, self::now()]); }
    return $d; }

  /** Is the person a manager in the sense of the first tab? */
  public static function isManager(int $id): bool { return (bool) DB::value('SELECT 1 FROM users u WHERE u.id=? AND ('.implode(' OR ', self::managerSql()).')', [$id]); }

  /** Link to the real project / client / task page when the reader may open it, otherwise null (the report itself shows every name). */
  public static function link(string $kind, int $id, ?int $project = null): ?string {
    static $see = []; $u = user();
    if (!$u) { return null; }
    $k = (int) $u['id'];
    if ($kind === 'client') { if (!self::on('clients') || !Gate::allows('crm.clients.view', $u)) { return null; } if (!isset($see[$k.'c'])) { $see[$k.'c'] = [ClientAccess::visibleClientIds($u)]; } $cids = $see[$k.'c'][0]; return $cids === null || in_array($id, $cids, true) ? url('/clients/'.$id) : null; }
    if (!self::on('projects')) { return null; }
    if (!isset($see[$k.'p'])) { $see[$k.'p'] = [ProjectAccess::visibleProjectIds($u)]; }
    $pids = $see[$k.'p'][0]; $pid = $kind === 'task' ? (int) $project : $id;
    return $pids === null || in_array($pid, $pids, true) ? url($kind === 'task' ? '/tasks/'.$id : '/projects/'.$id) : null; } }
