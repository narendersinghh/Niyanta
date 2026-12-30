<?php
namespace Modules\Projects\Services;
use Core\{DB, Gate, Notify, Session, Settings};
use Modules\Ai\Services\{AiException, Assistant, Writer};
use Modules\Attendance\Services\TimeService;
use Modules\Hr\Services\LeaveService;

/**
 * The day update (/work-reports/day): today's daily work report prepared from the person's own time entries, finished tasks and comments, with a status
 * suggestion per task. Sending saves a normal daily report (WorkReports) and changes the chosen task statuses (TaskWrite). The plain text needs no AI;
 * Goraiya only words it better, and its text is kept per person and day (work_report_days) so opening the page again costs nothing.
 */
final class DayUpdate {
  /** Fields of the form => columns of work_reports. */
  public const FIELDS = ['did' => 'summary', 'stuck' => 'blockers', 'next' => 'next_steps'];
  public const CHOICES = ['open' => 'Still open', 'review' => 'Ready for review', 'done' => 'Done'];
  /** Days back an update can still be written on the day page. */
  public const BACK = 7;
  private const ASK = "This is my daily work report for my manager. Write all of it again in the first person, short, natural and easy to read. Keep the three headings \"What I did:\", \"Stuck on:\" and \"Next:\", exactly like that and each on its own line. Under \"What I did:\" write one line starting with \"- \" for each project, beginning with the name of the project. Under the other two write one line starting with \"- \" for each point, or only \"-\" when there is nothing. My comments show what I did: use what they say about the work, but do not copy them and leave the comments part out. Call something finished only when the text says so. Do not add anything that is not there, and no hours.";

  /* ---- settings and dates ---- */
  public static function remindOn(): bool { return Settings::bool('work_reports.day_reminder', true); }
  /** Time of the reminder, HH:MM. */
  public static function at(): string { return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t = substr((string) Settings::get('work_reports.day_reminder_time', '18:30'), 0, 5)) ? $t : '18:30'; }

  /** The asked day when an update for it can still be written here, else today. */
  public static function day(string $d): string { $today = date('Y-m-d'); return \Core\Validator::isDate($d) && $d <= $today && $d >= date('Y-m-d', strtotime('-'.self::BACK.' days')) ? $d : $today; }

  /** "Today's update", "Yesterday's update" or "Friday's update". */
  public static function label(string $d): string { return ($d === date('Y-m-d') ? 'Today' : ($d === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l', strtotime($d)))).'\'s update'; }

  /** The last working day of the person before today (at most a week back). */
  public static function lastWorkday(int $uid): ?string {
    for ($i = 1; $i <= self::BACK; $i++) { if (LeaveService::isWorkingDayFor($uid, $d = date('Y-m-d', strtotime("-$i day")))) { return $d; } }
    return null; }

  /** The daily report of a day (the one for the whole day before one for a single project). */
  public static function report(int $uid, string $day): ?array { return DB::first("SELECT * FROM work_reports WHERE user_id=? AND type='daily' AND period_start=? ORDER BY project_id IS NOT NULL, id LIMIT 1", [$uid, $day]); }

  /** The last working day when its update was forgotten, else null. */
  public static function missed(array $u): ?string {
    $d = self::lastWorkday((int) $u['id']);
    return $d && substr((string) ($u['created_at'] ?? ''), 0, 10) <= $d && !self::report((int) $u['id'], $d) ? $d : null; }

  /** Page that changes a report: the day page when it fits there, else the full form. */
  public static function editUrl(array $r): string {
    $simple = $r['type'] === 'daily' && !$r['project_id'] && !$r['accomplishments'] && self::day((string) $r['period_start']) === $r['period_start'];
    return $simple ? '/work-reports/day?change=1&date='.$r['period_start'] : '/work-reports/'.$r['id'].'/edit'; }

  /* ---- facts ---- */
  /** Everything the person did on a day, from their own time entries, tasks, comments and to-dos; names only of projects they may see. Seven grouped queries at most. */
  public static function facts(array $u, string $day): array {
    $uid = (int) $u['id']; $r = [$day.' 00:00:00', date('Y-m-d', strtotime($day.' +1 day')).' 00:00:00']; $pj = feature_on('projects');
    $vis = ProjectAccess::visibleProjectIds($u); $see = static fn (int $p): bool => $pj && ($vis === null || in_array($p, $vis, true));
    $f = ['day' => $day, 'seconds' => 0, 'running' => false, 'projects' => [], 'other' => [], 'otherSeconds' => 0, 'tasks' => [], 'comments' => [], 'todos' => [], 'upcoming' => []]; $sec = $names = [];
    foreach (ProjectService::on('time') ? DB::all('SELECT COALESCE(te.project_id, t.project_id) AS pid, te.task_id, te.description, p.name, MAX(te.is_running) AS run, SUM('.TimeService::secondsSql('te.').") AS s FROM time_entries te LEFT JOIN tasks t ON t.id=te.task_id LEFT JOIN projects p ON p.id=COALESCE(te.project_id, t.project_id) WHERE te.user_id=? AND te.started_at>=? AND te.started_at<? AND te.status NOT IN ('rejected','pending') GROUP BY pid, te.task_id, te.description, p.name ORDER BY MIN(te.started_at)", [$uid, ...$r]) : [] as $e) {
      $s = (int) $e['s']; $f['seconds'] += $s; $f['running'] = $f['running'] || $e['run']; $note = trim((string) $e['description']); $p = (int) $e['pid'];
      if (!$p || !$see($p)) { $f['otherSeconds'] += $s; if ($note !== '') { $f['other'][$note] = $note; } continue; }
      $names[$p] = $e['name']; $f['projects'][$p]['seconds'] = ($f['projects'][$p]['seconds'] ?? 0) + $s;
      if ($e['task_id']) { $sec[(int) $e['task_id']] = ($sec[(int) $e['task_id']] ?? 0) + $s; } elseif ($note !== '') { $f['projects'][$p]['notes'][$note] = $note; } }
    if ($pj) {
      $said = [];
      foreach (DB::all('SELECT task_id, body FROM task_comments WHERE user_id=? AND created_at>=? AND created_at<? ORDER BY id DESC LIMIT 40', [$uid, ...$r]) as $c) { $said[(int) $c['task_id']][] = (string) $c['body']; }
      $done = array_map('intval', DB::column("SELECT id FROM tasks WHERE assignee_id=? AND status='done' AND completed_at>=? AND completed_at<? ORDER BY completed_at LIMIT 60", [$uid, ...$r]));
      $ids = array_slice(array_values(array_unique([...array_keys($sec), ...$done, ...array_keys($said)])), 0, 80);
      if ($ids) {
        $in = DB::in($ids);
        $subs = array_column(DB::all("SELECT parent_id, COUNT(*) AS n, SUM(status='done') AS done FROM tasks WHERE parent_id IN $in GROUP BY parent_id", $ids), null, 'parent_id'); $wait = [];
        foreach (DB::all("SELECT td.task_id, d.title FROM task_dependencies td JOIN tasks d ON d.id=td.depends_on_id WHERE td.task_id IN $in AND d.status<>'done' ORDER BY d.id", $ids) as $d) { $wait[(int) $d['task_id']][] = $d['title']; }
        foreach (self::tasks($ids) as $t) {
          $id = (int) $t['id']; $p = (int) $t['project_id']; if (!$see($p)) { continue; }
          $names[$p] = $t['project_name']; $c = $said[$id] ?? []; $mine = (int) $t['assignee_id'] === $uid;
          $t += ['seconds' => $sec[$id] ?? 0, 'finished' => in_array($id, $done, true), 'edit' => self::mayChange($u, $t), 'wait' => $wait[$id] ?? [], 'commented' => (bool) $c, 'worked' => isset($sec[$id]) || in_array($id, $done, true) || $c && $mine];
          [$t['choice'], $t['sign'], $t['suggested']] = self::sign($t, (int) ($subs[$id]['n'] ?? 0), (int) ($subs[$id]['done'] ?? 0), $c);
          foreach ($c as $body) { $f['comments'][] = [$t['title'], $body]; }
          $f['tasks'][$id] = $t; $f['projects'][$p]['seconds'] ??= 0; $f['projects'][$p]['tasks'][] = $id; } }
      [$w, $wp] = ProjectAccess::scope($u, 'p.id');
      $f['upcoming'] = DB::all("SELECT t.id, t.title, t.due_date FROM tasks t JOIN projects p ON p.id=t.project_id WHERE $w AND t.assignee_id=? AND t.status IN ('todo','in_progress') AND t.due_date<=? AND p.status='active' AND ".ProjectService::activeSql('p').' ORDER BY t.due_date, t.id LIMIT 12', [...$wp, $uid, date('Y-m-d', strtotime($day.' +3 days'))]);
      uasort($f['tasks'], static fn ($a, $b) => $b['seconds'] <=> $a['seconds']); }
    if (feature_on('todos') && Gate::allows('todos.use', $u)) { $f['todos'] = DB::column("SELECT title FROM todos WHERE assignee_id=? AND status='done' AND completed_at>=? AND completed_at<? ORDER BY completed_at LIMIT 20", [$uid, ...$r]); }
    foreach ($f['projects'] as $p => $x) { $f['projects'][$p]['name'] = (string) $names[$p]; }
    uasort($f['projects'], static fn ($a, $b) => $b['seconds'] <=> $a['seconds']);
    $f['empty'] = !$f['seconds'] && !$f['running'] && !$f['tasks'] && !$f['todos'];
    $f['key'] = md5((string) json_encode([$f['other'], $f['comments'], $f['todos'], array_map(static fn ($x) => $x['notes'] ?? [], $f['projects']), array_map(static fn ($t) => [$t['title'], $t['finished'], $t['wait']], $f['tasks'])]));
    return $f; }

  /** Tasks by id, like TaskWrite::find() plus who has the parent task. */
  private static function tasks(array $ids): array { return $ids ? DB::all('SELECT t.*, p.name AS project_name, p.manager_id AS project_manager, pt.assignee_id AS parent_assignee FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN tasks pt ON pt.id=t.parent_id WHERE t.id IN '.DB::in($ids), $ids) : []; }

  private static function mayChange(array $u, array $t): bool { return ProjectAccess::canSetStatus($u, $t, $t['parent_id'] ? ['project_id' => $t['project_id'], 'assignee_id' => $t['parent_assignee']] : null); }

  /** [preselected choice, reason in a few words, is it a suggestion]. Only clear signs, and never "done" while something it waits for is open. */
  private static function sign(array $t, int $subs, int $subsDone, array $said): array {
    if ($t['status'] === 'done') { return ['done', $t['finished'] ? 'Finished' : 'Already done', false]; }
    $now = $t['status'] === 'review' ? 'review' : 'open';
    if ($t['wait']) { return [$now, 'Waits for “'.str_limit($t['wait'][0], 40).'”'.(count($t['wait']) > 1 ? ' and '.(count($t['wait']) - 1).' more' : ''), false]; }
    if ($subs && $subs === $subsDone) { return ['done', $subs === 1 ? 'Its subtask is finished' : 'All '.$subs.' subtasks are finished', true]; }
    if ($now === 'review') { return ['review', 'Already in review', false]; }
    if ($subs) { return ['open', $subsDone.' of '.plural($subs, 'subtask').' finished', false]; }
    /* only a comment that says nothing else: "done", "All finished!", "ready for review" */
    if ($said && preg_match('/^(?:it(?:\'s| is) |this is |all |now )*(done|finished|completed?|ready for review)( now| today)?[\s.!✅👍]*$/iu', trim($said[0]), $m)) { return stripos($m[1], 'review') ? ['review', 'Your comment says it is ready', true] : ['done', 'Your comment says it is '.(strtolower($m[1]) === 'done' ? 'done' : 'finished'), true]; }
    return ['open', '', false]; }

  /** The plain update made from the facts, without AI: [did, stuck, next]. */
  public static function text(array $f): array {
    $cut = static fn (string $s, int $n = 90): string => str_limit(trim((string) preg_replace('/\s+/u', ' ', $s)), $n);
    $few = static fn (array $l, int $n): string => implode('; ', array_slice($l, 0, $n)).(count($l) > $n ? '; and '.(count($l) - $n).' more' : '');
    $did = $stuck = $next = [];
    foreach ($f['projects'] as $x) {
      $l = array_map(static function (int $id) use ($f, $cut): string { $t = $f['tasks'][$id]; return ($t['worked'] ? '' : 'comments on ').$cut($t['title']).($t['finished'] ? ' (finished)' : ''); }, $x['tasks'] ?? []);
      $did[] = '- '.$cut($x['name']).(($l = [...$l, ...array_map($cut, array_values($x['notes'] ?? []))]) ? ': '.$few($l, 8) : ''); }
    if ($f['other'] || $did && $f['otherSeconds'] >= 60) { $did[] = '- Other work'.($f['other'] ? ': '.$few(array_map($cut, array_values($f['other'])), 6) : ''); }
    if ($f['todos']) { $did[] = '- Also finished: '.$few(array_map($cut, $f['todos']), 8); }
    foreach ($f['tasks'] as $id => $t) {
      if ($t['worked'] && $t['status'] !== 'done' && $t['wait']) { $stuck[] = '- '.$cut($t['title']).' waits for '.$few(array_map(static fn ($w) => '“'.$cut($w, 60).'”', $t['wait']), 2); }
      elseif ($t['worked'] && $t['choice'] === 'open' && $t['edit']) { $next[$id] = '- '.$cut($t['title']); } }
    foreach ($f['upcoming'] as $t) { if (!isset($f['tasks'][(int) $t['id']])) { $next[(int) $t['id']] = '- '.$cut($t['title']).' (due '.fdate($t['due_date'], 'd M').')'; } }
    return ['did' => mb_substr(implode("\n", $did), 0, 5000), 'stuck' => implode("\n", array_slice($stuck, 0, 5)), 'next' => implode("\n", array_slice($next, 0, 5))]; }

  /* ---- Goraiya ---- */
  public static function aiOn(array $u): bool { return feature_on('ai') && Gate::allows('ai.use', $u) && Assistant::status()[0]; }

  /** Goraiya's text of a day: [text|null, still true for these facts, asked not long ago]. */
  public static function kept(int $uid, array $f): array {
    $r = DB::first('SELECT text, asked_at FROM work_report_days WHERE user_id=? AND day=?', [$uid, $f['day']]); $t = json_decode((string) ($r['text'] ?? ''), true);
    return [is_array($t) ? $t : null, is_array($t) && ($t['key'] ?? '') === $f['key'], !empty($r['asked_at']) && strtotime($r['asked_at']) > time() - 600]; }

  /**
   * Goraiya's wording of the day's facts: the kept text, or a new one ($again: also when there is one). Null when AI is off, has no credit, fails or is
   * already writing: the page then keeps its plain text. Only the person's own facts go to the model (Writer: budget, limits, masking and usage log).
   */
  public static function word(array $u, string $day, bool $again): ?array {
    if (!self::aiOn($u)) { return null; }
    $uid = (int) $u['id']; $f = self::facts($u, $day); $plain = self::text($f); if ($plain['did'] === '') { return null; }
    [$kept] = self::kept($uid, $f); if ($kept && !$again) { return $kept; }
    /* one request at a time per person and day; after a failure opening the page asks again only after ten minutes */
    DB::query('INSERT IGNORE INTO work_report_days (user_id, day) VALUES (?,?)', [$uid, $day]);
    if (!DB::query('UPDATE work_report_days SET asked_at=? WHERE user_id=? AND day=? AND (asked_at IS NULL OR asked_at<=?)', [date('Y-m-d H:i:s'), $uid, $day, date('Y-m-d H:i:s', time() - ($again ? 120 : 600))])->rowCount()) { return null; }
    Session::release(); $t = null;
    try { $t = self::read(Writer::run($u, ['kind' => 'daily work report', 'do' => 'write', 'ask' => self::ASK, 'title' => '', 'text' => self::material($f, $plain), 'format' => 'text'])); }
    catch (AiException) { }
    if (!$t) { DB::update('work_report_days', ['asked_at' => date('Y-m-d H:i:s', time() - 120)], 'user_id=? AND day=?', [$uid, $day]); return null; }
    if (!$f['comments']) { foreach (['stuck', 'next'] as $k) { if ($plain[$k] === '') { $t[$k] = ''; } } } /* nothing known, nothing said */
    $t += ['key' => $f['key'], 'at' => date('Y-m-d H:i:s')];
    DB::update('work_report_days', ['text' => json_encode($t, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'asked_at' => null], 'user_id=? AND day=?', [$uid, $day]);
    return $t; }

  private static function material(array $f, array $plain): string {
    $c = array_map(static fn ($c) => '- '.str_limit($c[0], 90).': '.str_limit(trim((string) preg_replace('/\s+/u', ' ', $c[1])), 300), array_slice($f['comments'], 0, 12));
    return "What I did:\n".$plain['did']."\n\nStuck on:\n".($plain['stuck'] ?: '-')."\n\nNext:\n".($plain['next'] ?: '-').($c ? "\n\nMy comments:\n".implode("\n", $c) : ''); }

  /** The three parts of an answer, null when it is not usable. */
  public static function read(string $s): ?array {
    $o = ['did' => [], 'stuck' => [], 'next' => []]; $k = null; $h = ['what i did' => 'did', 'stuck on' => 'stuck', 'next' => 'next', 'my comments' => '-'];
    foreach (preg_split('/\R/u', $s) ?: [] as $l) {
      if (preg_match('/^[\s#*]*(what i did|stuck on|next|my comments)[*\s]*(?::[*\s]*(.*)|)$/iu', $l, $m)) { $k = $h[strtolower($m[1])]; $l = $m[2] ?? ''; }
      if ($k && isset($o[$k]) && !preg_match('/^[\s\-*•]*(?:nothing|none|n\/a)?[\s.\-]*$/iu', $l)) { $o[$k][] = rtrim($l); } }
    if (!$o['did']) { return null; }
    return array_map(static fn ($l) => mb_substr(implode("\n", $l), 0, 5000), $o); }

  /* ---- sending ---- */
  /** Save the update of a day ($old: the report being changed) from the form, then the chosen task statuses. Returns [report id, tasks changed, [[title, problem], ...]]. */
  public static function send(array $u, string $day, array $in, ?array $old): array {
    $uid = (int) $u['id']; $text = array_map(static fn ($k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '', array_combine(array_keys(self::FIELDS), array_keys(self::FIELDS)));
    \Core\Validator::make($text, ['did' => 'required|max:5000', 'stuck' => 'nullable|max:5000', 'next' => 'nullable|max:5000'], ['did' => '“What I did”', 'stuck' => '“Stuck on”', 'next' => '“Next”']);
    $top = null; $h = $old['hours'] ?? null;
    if (ProjectService::on('time')) {
      $by = DB::all('SELECT COALESCE(te.project_id, t.project_id) AS pid, SUM('.TimeService::secondsSql('te.').") AS s FROM time_entries te LEFT JOIN tasks t ON t.id=te.task_id WHERE te.user_id=? AND te.started_at>=? AND te.started_at<? AND te.status NOT IN ('rejected','pending') GROUP BY pid ORDER BY s DESC", [$uid, $day.' 00:00:00', date('Y-m-d', strtotime($day.' +1 day')).' 00:00:00']);
      if ($s = array_sum(array_column($by, 's'))) { $h = min(24, max((float) $h, round($s / 3600, 2))); } $top = array_values(array_filter(array_column($by, 'pid')))[0] ?? null; }
    $data = ['type' => 'daily', 'period_start' => $day, 'project_id' => '', 'accomplishments' => '', 'hours' => $h === null ? '' : (string) $h]; foreach (self::FIELDS as $k => $c) { $data[$c] = $text[$k]; }
    $id = WorkReports::save($u, $data, $old, $top && !(int) ($u['manager_id'] ?? 0) ? (int) DB::value('SELECT manager_id FROM projects WHERE id=?', [$top]) : 0);
    return [$id, ...(feature_on('projects') ? self::apply($u, is_array($in['task'] ?? null) ? $in['task'] : [], is_array($in['was'] ?? null) ? $in['was'] : []) : [0, []])]; }

  /**
   * Set the chosen statuses ($choice: task id => open|review|done, $was: the status the page showed, so a task changed by someone else meanwhile stays as it
   * is unless the person chose something). Tasks waiting for one another go in the right order. Returns [changed, [[title, problem], ...]].
   */
  public static function apply(array $u, array $choice, array $was): array {
    $want = [];
    foreach (array_slice($choice, 0, 100, true) as $id => $c) {
      $w = (string) (is_string($was[$id] ?? null) ? $was[$id] : ''); if (!is_string($c) || !isset(self::CHOICES[$c], ProjectService::TASK_STATUSES[$w])) { continue; }
      $to = $c === 'open' ? (in_array($w, ['review', 'done'], true) ? 'in_progress' : $w) : $c; if ($to !== $w) { $want[(int) $id] = $to; } }
    $rows = array_column(self::tasks(array_keys($want)), null, 'id'); $n = 0; $bad = [];
    do {
      $go = false; $bad = [];
      foreach ($want as $id => $to) {
        $t = $rows[$id] ?? null; if ($t && !ProjectAccess::canSee($u, (int) $t['project_id'])) { $t = null; }
        try { $err = !$t ? 'You no longer have access to it.' : (!self::mayChange($u, $t) ? 'Only tasks assigned to you can be changed.' : TaskWrite::status($t, $to, (int) $u['id'])); }
        catch (\Throwable $e) { error_log('Day update, task '.$id.': '.$e->getMessage()); $err = 'It could not be changed. Please try again on the task page.'; }
        if ($err === null) { unset($want[$id]); $n += $t['status'] !== $to ? 1 : 0; $go = true; } else { $bad[] = [$t['title'] ?? 'A task', $err]; } } }
    while ($go && $want);
    return [$n, $bad]; }

  /* ---- reminder ---- */
  /** Is an update of this day worth asking for? People without anyone to report to (super admins without a manager) are left alone. */
  private static function asks(array $u): bool { return self::remindOn() && ProjectService::on('time') && Gate::allows('projects.reports.submit', $u) && (($u['role_slug'] ?? '') !== 'super_admin' || (int) ($u['manager_id'] ?? 0)); }

  /** Days to send for "Needs your attention": today after the reminder time and the last working day, both only with tracked time and no report. */
  public static function open(array $u): array {
    if (!self::asks($u)) { return []; }
    $uid = (int) $u['id']; $days = array_filter([self::lastWorkday($uid), date('H:i') >= self::at() ? date('Y-m-d') : null]); if (!$days) { return []; }
    $q = "SELECT ? AS d FROM DUAL WHERE EXISTS (SELECT 1 FROM time_entries WHERE user_id=? AND started_at>=? AND started_at<? AND status NOT IN ('rejected','pending')) AND NOT EXISTS (SELECT 1 FROM work_reports WHERE user_id=? AND period_start=? AND type='daily')"; $p = [];
    foreach ($days as $d) { array_push($p, $d, $uid, $d.' 00:00:00', date('Y-m-d', strtotime($d.' +1 day')).' 00:00:00', $uid, $d); }
    return DB::column(implode(' UNION ALL ', array_fill(0, count($days), $q)), $p); }

  /** Evening cron: one in-app notification to everybody who can submit, tracked time today and has not sent today's update. Safe to run twice. */
  public static function remind(): string {
    if (!self::remindOn() || !feature_on('attendance')) { return 'off'; }
    $day = date('Y-m-d'); $now = date('Y-m-d H:i:s'); $n = 0;
    DB::delete('work_report_days', 'day<?', [date('Y-m-d', strtotime('-30 days'))]);
    foreach (DB::all('SELECT u.id, SUM('.TimeService::secondsSql('te.').") AS s FROM time_entries te JOIN users u ON u.id=te.user_id JOIN roles r ON r.id=u.role_id LEFT JOIN work_report_days d ON d.user_id=u.id AND d.day=? WHERE u.status='active' AND te.started_at>=? AND te.status NOT IN ('rejected','pending') AND d.reminded_at IS NULL AND (r.slug<>'super_admin' OR u.manager_id IS NOT NULL) AND ".Gate::holdsSql()." AND NOT EXISTS (SELECT 1 FROM work_reports w WHERE w.user_id=u.id AND w.period_start=? AND w.type='daily') GROUP BY u.id", [$day, $day.' 00:00:00', 'projects.reports.submit', $day]) as $u) {
      if (!DB::query('INSERT INTO work_report_days (user_id, day, reminded_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE reminded_at=COALESCE(reminded_at, VALUES(reminded_at))', [(int) $u['id'], $day, $now])->rowCount()) { continue; }
      Notify::user((int) $u['id'], 'Your day update is ready', ((int) $u['s'] >= 60 ? hours($u['s']).' tracked today. ' : '').'Check it and send it with one click.', '/work-reports/day', false, 'clipboard'); $n++; }
    return $n ? 'reminded '.plural($n, 'person', 'people') : 'nobody to remind'; } }
