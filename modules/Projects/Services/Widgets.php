<?php
namespace Modules\Projects\Services;
use Core\{DB, View};

/** Dashboard widgets (all scoped to the user's visible projects). */
final class Widgets {
  private static array $counts = [];
  private static bool $css = false;

  /** The dashboard layout only loads app.css; emit the module stylesheet once (body <link> is valid HTML5). */
  private static function css(): string {
    if (self::$css) { return ''; }
    self::$css = true;
    return '<link rel="stylesheet" href="'.e(asset('css/projects.css')).'">'; }

  /** One query for the three task KPIs of the current user. */
  private static function counts(array $u): array {
    $uid = (int) $u['id']; if (isset(self::$counts[$uid])) { return self::$counts[$uid]; }
    [$w, $p] = ProjectAccess::scope($u, 't.project_id');
    $today = date('Y-m-d'); $sun = date('Y-m-d', strtotime('sunday this week'));
    $r = DB::first("SELECT COUNT(*) AS open, IFNULL(SUM(t.due_date<=?),0) AS week, IFNULL(SUM(t.due_date<?),0) AS late, IFNULL(SUM(t.due_date=?),0) AS today FROM tasks t JOIN projects p ON p.id=t.project_id WHERE $w AND ".ProjectService::activeSql('p')." AND t.assignee_id=? AND t.status<>'done'", [$sun, $today, $today, ...$p, $uid]);
    return self::$counts[$uid] = array_map('intval', $r); }

  private static function tile(string $color, string $icon, int $num, string $label, string $url, string $sub = ''): string {
    return '<a class="tile bg-'.$color.'" href="'.e(url($url)).'"><span class="tile-ic">'.icon($icon).'</span><div><div class="num">'.$num.'</div><div class="lbl">'.e($label).($sub ? ' · <span class="tile-sub">'.e($sub).'</span>' : '').'</div></div></a>'; }

  public static function openTasks(array $u): string { return self::tile('lav', 'check-square', self::counts($u)['open'], 'Open tasks', '/tasks'); }

  public static function dueThisWeek(array $u): string {
    $c = self::counts($u);
    return self::tile('lemon', 'calendar', $c['week'], 'Due this week', '/tasks', $c['late'] ? $c['late'].' overdue' : ''); }

  public static function activeProjects(array $u): string {
    [$w, $p] = ProjectAccess::scope($u, 'p.id');
    return self::tile('mint', 'folder', (int) DB::value("SELECT COUNT(*) FROM projects p WHERE $w AND p.status='active' AND ".ProjectService::activeSql('p'), $p), 'Active projects', '/projects?status=active'); }

  public static function myTasks(array $u): array {
    [$w, $p] = ProjectAccess::scope($u, 'p.id');
    $tasks = DB::all("SELECT t.id, t.title, t.status, t.priority, t.due_date, p.name AS project, p.color FROM tasks t JOIN projects p ON p.id=t.project_id WHERE $w AND ".ProjectService::activeSql('p')." AND t.assignee_id=? AND t.status<>'done' ORDER BY t.due_date IS NULL, t.due_date, FIELD(t.priority,'urgent','high','medium','low') LIMIT 6", [...$p, (int) $u['id']]);
    $c = self::counts($u);
    return ['html' => View::partial('projects::widgets/my_tasks', ['tasks' => $tasks, 'counts' => $c, 'css' => self::css()]), 'order' => $c['late'] || $c['today'] ? 15 : ($tasks ? 25 : 85),
      'attention' => [...attention($c['late'], 'Overdue project task', 'Overdue project tasks', '/tasks', 'alert', $tasks ? 'Oldest: '.str_limit($tasks[0]['title'], 40) : '', true), ...attention($c['today'], 'Project task due today', 'Project tasks due today', '/tasks', 'calendar')]]; }

  public static function projectProgress(array $u): array {
    [$w, $p] = ProjectAccess::scope($u, 'p.id');
    $projects = DB::all("SELECT p.id, p.name, p.color, p.progress, p.deadline, p.status, p.manager_id, c.name AS client FROM projects p LEFT JOIN clients c ON c.id=p.client_id WHERE $w AND p.status IN ('active','on_hold') AND ".ProjectService::activeSql('p')." ORDER BY p.deadline IS NULL, p.deadline LIMIT 5", $p);
    /* late projects: for whoever runs them; soonest deadline first, so the first row tells whether there are any */
    $late = 0; $today = date('Y-m-d');
    if ($projects && $projects[0]['deadline'] && $projects[0]['deadline'] < $today) { $all = ProjectAccess::unrestricted($u); $late = (int) DB::value("SELECT COUNT(*) FROM projects p WHERE $w AND p.status IN ('active','on_hold') AND ".ProjectService::activeSql('p').' AND p.deadline<?'.($all ? '' : ' AND p.manager_id=?'), $all ? [...$p, $today] : [...$p, $today, (int) $u['id']]); }
    return ['html' => View::partial('projects::widgets/progress', ['projects' => $projects, 'css' => self::css()]), 'order' => $late ? 28 : ($projects ? 50 : 86), 'attention' => attention($late, 'Project past its deadline', 'Projects past their deadline', '/projects?due=overdue', 'folder', '', true)]; }

  /** Work reports to review, and own reports that were sent back. */
  public static function workReports(array $u): array {
    [$w, $p] = \Modules\Projects\Controllers\WorkReportController::scope($u);
    $n = $w === '0=1' ? 0 : (int) DB::value("SELECT COUNT(*) FROM work_reports w JOIN users a ON a.id=w.user_id WHERE $w AND w.status='submitted'", $p);
    $back = \Core\Gate::allows('projects.reports.submit', $u) ? (int) DB::value("SELECT COUNT(*) FROM work_reports WHERE user_id=? AND status='rejected' AND period_end>=?", [(int) $u['id'], date('Y-m-d', strtotime('-31 days'))]) : 0;
    return ['attention' => [...attention($back, 'Work report sent back to you', 'Work reports sent back to you', '/work-reports?status=rejected', 'refresh', 'Correct and submit again', true), ...attention($n, 'Work report to review', 'Work reports to review', '/work-reports?tab=team&status=submitted', 'clipboard')]]; } }
