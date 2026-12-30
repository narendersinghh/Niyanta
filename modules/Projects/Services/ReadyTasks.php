<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, Notify, ValidationException};
use Modules\Hr\Services\LeaveService;

/**
 * Ready task list of a service (service_tasks): its rows become the tasks of a new project, with people, dates and dependencies.
 * A row takes whole working days. It starts after everything above it (after_prev, and then waits for the rows just above), or together with the row above.
 * Rights (projects.manage for the lists, tasks of the project for adding them) are the caller's check.
 */
final class ReadyTasks {
  public const MAX = 60;
  public const MAX_DAYS = 60;

  /** Lists of services in order, one query: [service_id => [['title','description','assignee_id','person','active','days','hours','after'], ...]]. */
  public static function lists(array $sids): array {
    $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
    $out = [];
    foreach ($sids ? DB::all('SELECT t.service_id, t.title, t.description, t.assignee_id, t.days, t.hours, t.after_prev, u.name AS person, u.status AS st FROM service_tasks t LEFT JOIN users u ON u.id=t.assignee_id WHERE t.service_id IN '.DB::in($sids).' ORDER BY t.service_id, t.position', $sids) : [] as $r) {
      $out[(int) $r['service_id']][] = ['title' => $r['title'], 'description' => (string) $r['description'], 'assignee_id' => $r['assignee_id'] ? (int) $r['assignee_id'] : null, 'person' => $r['person'], 'active' => $r['st'] === 'active', 'days' => (int) $r['days'], 'hours' => $r['hours'] === null ? null : (float) $r['hours'], 'after' => (bool) $r['after_prev']]; }
    return $out; }

  /** Number of tasks and working days of every service that has a list, one query: [service_id => [tasks, days]]. */
  public static function totals(): array {
    $by = [];
    foreach (DB::all('SELECT service_id, days, after_prev AS after FROM service_tasks ORDER BY service_id, position') as $r) { $by[(int) $r['service_id']][] = $r; }
    return array_map(static fn ($l) => [count($l), self::length($l)], $by); }

  /** First and last working day of each row, day 1 is the start: [[1, 3], [4, 4], ...]. A row of 0 days (already done) takes no time. */
  public static function plan(array $rows): array {
    $end = 0; $start = 1; $out = [];
    foreach (array_values($rows) as $i => $r) {
      if ($i && $r['after']) { $start = $end + 1; }
      $to = $start + (int) $r['days'] - 1;
      $end = max($end, $to); $out[] = [$start, $to]; }
    return $out; }

  public static function length(array $rows): int { return max([0, ...array_column(self::plan($rows), 1)]); }
  public static function dayLabel(array $p): string { return 'Day '.$p[0].($p[1] > $p[0] ? '-'.$p[1] : ''); }

  /** The list in lines, for a card or an app: "1. Design homepage (Asha, day 1-3)". */
  public static function lines(array $rows): string {
    $p = self::plan($rows); $out = [];
    foreach ($rows as $i => $r) { $out[] = ($i + 1).'. '.$r['title'].' ('.($r['person'] ? $r['person'].', ' : '').lcfirst(self::dayLabel($p[$i])).($r['hours'] ? ', '.$r['hours'].' h' : '').')'.($r['description'] !== '' ? ': '.str_limit(trim((string) preg_replace('/\s+/', ' ', $r['description'])), 160) : ''); }
    return implode("\n", $out); }

  /** Form rows (title, description, assignee_id, days, hours, after) checked and tidied; empty rows are dropped. People in $keep may stay although their account is off. */
  public static function valid(mixed $raw, array $keep = []): array {
    $s = static fn (array $r, string $k): string => is_scalar($r[$k] ?? '') ? trim((string) ($r[$k] ?? '')) : '';
    $out = []; $n = 0; $bad = static fn (string $m) => throw new ValidationException(['tasks' => $m]);
    foreach (is_array($raw) ? $raw : [] as $r) {
      if (!is_array($r)) { continue; }
      $n++; $title = trim((string) preg_replace('/\s+/u', ' ', $s($r, 'title'))); $text = str_replace("\r\n", "\n", $s($r, 'description')); $days = $s($r, 'days'); $hours = $s($r, 'hours');
      if ($title === '') { if ($text === '' && $hours === '' && !(int) $s($r, 'assignee_id')) { continue; } $bad('Task '.$n.' needs a name.'); }
      if (mb_strlen($title) > 255) { $bad('The name of task '.$n.' is too long (at most 255 characters).'); }
      if (mb_strlen($text) > 5000) { $bad('The details of “'.$title.'” are too long (at most 5000 characters).'); }
      if ($days !== '' && (!ctype_digit($days) || (int) $days < 1 || (int) $days > self::MAX_DAYS)) { $bad('“'.$title.'”: give 1 to '.self::MAX_DAYS.' whole working days.'); }
      if ($hours !== '' && (!is_numeric($hours) || $hours < 0 || $hours > 9999)) { $bad('“'.$title.'”: the hours must be a number.'); }
      $out[] = ['title' => $title, 'description' => $text, 'assignee_id' => (int) $s($r, 'assignee_id') ?: null, 'days' => (int) $days ?: 1, 'hours' => (float) $hours ? round((float) $hours, 2) : null, 'after' => !in_array($s($r, 'after'), ['0', ''], true) || !$out]; }
    if (count($out) > self::MAX) { $bad('A list can have at most '.self::MAX.' tasks.'); }
    if ($who = array_values(array_unique(array_filter(array_column($out, 'assignee_id'))))) {
      $ok = array_flip([...array_map('intval', DB::column("SELECT id FROM users WHERE status='active' AND id IN ".DB::in($who), $who)), ...$keep]);
      foreach ($out as &$r) { if (!isset($ok[(int) $r['assignee_id']])) { $r['assignee_id'] = null; } }
      unset($r); }
    return $out; }

  /** Replace the list of a service with these form rows. Returns the number of tasks. */
  public static function save(int $sid, mixed $raw, int $uid): int {
    $rows = self::valid($raw, array_map('intval', DB::column('SELECT assignee_id FROM service_tasks WHERE service_id=? AND assignee_id IS NOT NULL', [$sid])));
    DB::transaction(static function () use ($sid, $rows): void {
      DB::value('SELECT id FROM services WHERE id=? FOR UPDATE', [$sid]);
      DB::delete('service_tasks', 'service_id=?', [$sid]);
      DB::insertMany('service_tasks', array_map(static fn ($r, $i) => ['service_id' => $sid, 'position' => $i, 'title' => $r['title'], 'description' => $r['description'] === '' ? null : $r['description'], 'assignee_id' => $r['assignee_id'], 'days' => $r['days'], 'hours' => $r['hours'], 'after_prev' => (int) $r['after']], $rows, array_keys($rows)));
      DB::update('services', ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$sid]); });
    Audit::log('projects.service.tasks', 'service', $sid, ['tasks' => count($rows)], $uid);
    return count($rows); }

  /** The tasks of a project as rows for the form (seeing the project is the caller's check): in order of their dates, days from the dates. */
  public static function fromProject(int $pid): array {
    $rows = DB::all("SELECT t.title, t.description, t.start_date, t.due_date, t.estimated_hours, u.id AS uid, u.name AS person FROM tasks t LEFT JOIN users u ON u.id=t.assignee_id AND u.status='active' WHERE t.project_id=? AND t.parent_id IS NULL ORDER BY COALESCE(t.start_date, t.due_date) IS NULL, COALESCE(t.start_date, t.due_date), t.due_date, t.position, t.id LIMIT ".self::MAX, [$pid]);
    $out = []; $last = null;
    foreach ($rows as $r) {
      $from = $r['start_date'] ?? ($last && $r['due_date'] > $last ? date('Y-m-d', strtotime($last.' +1 day')) : $r['due_date']);
      $out[] = ['title' => $r['title'], 'description' => mb_substr((string) $r['description'], 0, 5000), 'assignee_id' => $r['uid'] ? (int) $r['uid'] : null, 'days' => $r['due_date'] ? max(1, min(self::MAX_DAYS, self::between($from, $r['due_date']))) : 1, 'hours' => $r['estimated_hours'] === null ? null : (float) $r['estimated_hours'], 'after' => !$out || !$last || !$r['start_date'] || $r['start_date'] > $last];
      $last = max($last, $r['due_date']) ?: null; }
    return $out; }

  /* ---------- working days ---------- */

  /** Company working day: weekly days off and the Saturday rule, and the fixed holidays when leave is on. */
  private static function works(string $d): bool { return !LeaveService::isWeekend($d) && !(feature_on('leave') && LeaveService::isHoliday($d)); }

  private static function between(string $from, string $to): int {
    for ($n = 0, $d = $from, $i = 0; $d <= $to && $i < 100; $i++, $d = date('Y-m-d', strtotime($d.' +1 day'))) { $n += (int) self::works($d); }
    return $n; }

  /** Dates of working day 1 to $n from $start on: [1 => Y-m-d, ...]. */
  public static function dates(string $start, int $n): array {
    $out = []; $d = $start; $off = 0;
    for ($i = 1; $i <= $n;) {
      if ($off > 30 || self::works($d)) { $out[$i++] = $d; $off = $off > 30 ? $off : 0; } else { $off++; } /* a calendar without any working day: every day counts */
      $d = date('Y-m-d', strtotime($d.' +1 day')); }
    return $out; }

  /* ---------- tasks of a project ---------- */

  /** Rows of the lists of $sids that the project has no task for yet (same title), and the working days they take: [tasks, days, already there]. */
  public static function missing(int $pid, array $sids): array {
    if (!$lists = self::lists($sids)) { return [0, 0, 0]; }
    $have = self::have(DB::all('SELECT id, project_id, title, status, position FROM tasks WHERE project_id=? AND parent_id IS NULL ORDER BY id', [$pid]));
    $n = 0; $days = 0; $all = 0;
    foreach ($lists as $rows) {
      $used = [];
      foreach ($rows as &$r) { $all++; if ($t = self::take($have, $r['title'])) { $r['days'] = $t[1] ? 0 : $r['days']; $used[] = [$r['title'], $t]; } else { $n++; $used[] = [$r['title'], [0, false]]; } }
      unset($r); foreach ($used as [$k, $t]) { $have[self::key($k)][] = $t; } $days = max($days, self::length($rows)); }
    return [$n, $days, $all - $n]; }

  private static function key(string $t): string { return mb_strtolower(trim($t)); }
  private static function have(array $tasks): array { $o = []; foreach ($tasks as $t) { $o[self::key($t['title'])][] = [(int) $t['id'], $t['status'] === 'done']; } return $o; }
  /** Within a list each task stands for one row only, so a list may use a title twice ("Client review"). */
  private static function take(array &$have, string $title): ?array { $k = self::key($title); return empty($have[$k]) ? null : array_shift($have[$k]); }

  /**
   * Create the ready tasks of services in projects, with grouped inserts. $jobs: [project id => ['name', 'services' => ids, 'start' => Y-m-d, 'billable' => bool, 'manager' => id, 'new' => the project was just made]].
   * Titles the project has already are left out (what follows waits for the task that is there). People who are not in the project team are added to it when $join, else their task
   * stays without a person, as it does for people whose account is off. Nobody is told here: see notify(). Returns [project id => ['name', 'tasks' => n, 'people' => [user id => [n, first task, start, due]]]].
   */
  public static function add(array $jobs, int $actor, bool $join = true): array {
    return DB::transaction(static function () use ($jobs, $actor, $join): array {
      $old = array_keys(array_filter($jobs, static fn ($j) => empty($j['new'])));
      if ($old) { DB::all('SELECT id FROM projects WHERE id IN '.DB::in($old).' FOR UPDATE', $old); } /* pressed twice: the second one finds the tasks of the first */
      $lists = self::lists(array_merge(...array_column($jobs, 'services')));
      $jobs = array_filter($jobs, static fn ($j) => array_intersect_key($lists, array_flip($j['services'])));
      if (!$jobs) { return []; }
      $have = []; $pos = []; $team = [];
      foreach ($old ? DB::all('SELECT id, project_id, title, status, position FROM tasks WHERE parent_id IS NULL AND project_id IN '.DB::in($old).' ORDER BY id', $old) : [] as $t) { $have[$t['project_id']][] = $t; if ($t['status'] === 'todo') { $pos[$t['project_id']] = max($pos[$t['project_id']] ?? 0, (int) $t['position']); } }
      if (!$join) { foreach (DB::all('SELECT project_id, user_id FROM project_members WHERE project_id IN '.DB::in(array_keys($jobs)), array_keys($jobs)) as $m) { $team[$m['project_id'].':'.$m['user_id']] = true; } }
      $now = date('Y-m-d H:i:s'); $rows = []; $links = []; $members = []; $out = []; $first = [];
      foreach ($jobs as $pid => $j) {
        $there = self::have($have[$pid] ?? []); $p = $first[$pid] = ($pos[$pid] ?? 0) + 1; $out[$pid] = ['name' => $j['name'], 'tasks' => 0, 'people' => []];
        foreach (array_unique($j['services']) as $sid) {
          $list = $lists[$sid] ?? []; $keys = []; $used = []; /* row => id of the task that is there, "p<position>" of a new one, null when done */
          foreach ($list as $i => $r) { if ($t = self::take($there, $r['title'])) { $keys[$i] = $t[1] ? null : $t[0]; $list[$i]['days'] = $t[1] ? 0 : $r['days']; $list[$i]['old'] = true; $used[] = [$r['title'], $t]; } }
          $plan = self::plan($list); $day = self::dates($j['start'], self::length($list)); $above = []; $group = [];
          foreach ($list as $i => $r) {
            if ($i && $r['after']) { $above = $group; $group = []; }
            if (empty($r['old'])) {
              $who = $r['active'] ? $r['assignee_id'] : null; $boss = $who === (int) ($j['manager'] ?? 0);
              if ($who && !$join && !$boss && !isset($team[$pid.':'.$who])) { $who = null; }
              if ($who && $join && !$boss) { $members[$pid.':'.$who] = [$pid, $who]; }
              [$a, $b] = [$day[$plan[$i][0]], $day[$plan[$i][1]]];
              $rows[] = ['project_id' => $pid, 'title' => $r['title'], 'description' => $r['description'] === '' ? null : $r['description'], 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $who, 'start_date' => $a, 'due_date' => $b, 'estimated_hours' => $r['hours'], 'billable' => (int) $j['billable'], 'position' => $p, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now];
              $keys[$i] = 'p'.$p++; $used[] = [$r['title'], [$keys[$i], false]]; $out[$pid]['tasks']++;
              foreach ($above as $k) { $links[] = [$pid, $keys[$i], $k]; }
              if ($who) { $w = &$out[$pid]['people'][$who]; $w = !isset($w) ? [1, $r['title'], $a, $b] : ($a < $w[2] ? [$w[0] + 1, $r['title'], $a, $b] : [$w[0] + 1, $w[1], $w[2], $w[3]]); unset($w); } }
            if ($keys[$i] !== null) { $group[] = $keys[$i]; } elseif ($above) { $group = [...$group, ...array_diff($above, $group)]; } } /* done: the next one waits for what is above it */
          foreach ($used as [$t, $k]) { $there[self::key($t)][] = $k; } } } /* a second service with the same step uses this task too */
      if (!$rows) { return []; }
      DB::insertMany('tasks', $rows);
      if ($links) {
        $id = [];
        foreach (DB::all("SELECT id, project_id, position, title FROM tasks WHERE status='todo' AND parent_id IS NULL AND created_at=? AND project_id IN ".DB::in(array_keys($jobs)).' ORDER BY id', [$now, ...array_keys($jobs)]) as $t) { $id[$t['project_id']][$t['position']][self::key($t['title'])] = (int) $t['id']; }
        $of = []; foreach ($rows as $r) { $of[$r['project_id']]['p'.$r['position']] = $id[$r['project_id']][$r['position']][self::key($r['title'])]; }
        $dep = []; foreach ($links as [$pid, $a, $b]) { $a = $of[$pid][$a]; $b = is_int($b) ? $b : $of[$pid][$b]; $dep[$a.':'.$b] = ['task_id' => $a, 'depends_on_id' => $b]; }
        DB::insertMany('task_dependencies', array_values($dep)); }
      foreach (array_chunk($members, 200) as $c) { DB::query('INSERT IGNORE INTO project_members (project_id, user_id) VALUES '.implode(',', array_fill(0, count($c), '(?,?)')), array_merge(...$c)); }
      ProjectAccess::flush();
      foreach ($old as $pid) { if (!empty($out[$pid]['tasks'])) { ProjectService::recalcProgress($pid); DB::update('projects', ['updated_at' => $now], 'id=?', [$pid]); } }
      return array_filter($out, static fn ($o) => $o['tasks'] > 0); }); }

  /** One notification per person for the tasks of add(), however many tasks and projects. */
  public static function notify(array $added, int $actor): void {
    $by = [];
    foreach ($added as $pid => $o) { foreach ($o['people'] as $who => $p) { if ($who !== $actor) { $by[$who][$pid] = $p; } } }
    foreach ($by as $who => $ps) {
      $n = array_sum(array_column($ps, 0)); $pid = array_key_first($ps); [, $t, $a, $b] = $ps[$pid];
      if (count($ps) === 1) { Notify::user($who, plural($n, 'task').' for you in '.$added[$pid]['name'], ($n > 1 ? 'First: ' : '').$t.', '.($a === $b ? fdate($a) : fdate($a, 'd M').' to '.fdate($b)), '/projects/'.$pid.'?tab=list&assignee='.$who, 'tasks', 'check-square'); }
      else { Notify::user($who, plural($n, 'task').' for you in '.count($ps).' projects', implode("\n", array_map(static fn ($i) => $added[$i]['name'].': '.plural($ps[$i][0], 'task'), array_slice(array_keys($ps), 0, 10))), '/tasks', 'tasks', 'check-square'); } } }

  /** "Add ready tasks" on a project that runs already: the ones it does not have yet, from $start on. Returns how many. */
  public static function addTo(array $pr, string $start, int $actor, bool $join): int {
    $pid = (int) $pr['id'];
    $r = self::add([$pid => ['name' => $pr['name'], 'services' => ServiceCatalog::linkedIds($pid), 'start' => $start, 'billable' => $pr['billing_type'] !== 'non_billable', 'manager' => (int) $pr['manager_id']]], $actor, $join);
    if (!$r) { return 0; }
    Audit::log('projects.project.ready_tasks', 'project', $pid, ['tasks' => $r[$pid]['tasks']], $actor);
    self::notify($r, $actor);
    return $r[$pid]['tasks']; } }
