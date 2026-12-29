<?php
namespace Modules\Reports\Services;

/** Spreadsheet version of a tab: one line per person, project or client; columns of switched-off features are left out. Notes to people are never part of a download. */
final class Download {
  private static function h(int|float $sec): float { return round($sec / 3600, 1); }

  /** Columns as [heading => fn(row)]; $one is a sample row that tells which parts are measured. */
  private static function columns(string $tab, array $one): array {
    $t = isset($one['tasks']); $c = [];
    $tasks = $t ? ['Tasks finished' => static fn ($r) => $r['tasks']['done'], 'Tasks finished before' => static fn ($r) => $r['tasks']['done_prev'], 'Tasks due' => static fn ($r) => $r['tasks']['judged'], 'Finished on time' => static fn ($r) => $r['tasks']['ontime'], 'On time %' => static fn ($r) => $r['tasks']['rate'], 'On time % before' => static fn ($r) => $r['tasks']['rate_prev'], 'Open tasks' => static fn ($r) => $r['tasks']['open'], 'Overdue tasks' => static fn ($r) => $r['tasks']['overdue']] : [];
    $projects = isset($one['projects']) ? ['Active projects' => static fn ($r) => $r['projects']['active'], 'Projects on hold' => static fn ($r) => $r['projects']['on_hold'], 'Projects past the deadline' => static fn ($r) => $r['projects']['overdue'], 'Average progress %' => static fn ($r) => $r['projects']['open_n'] ? $r['projects']['progress'] : null] : [];
    $end = ['Status' => static fn ($r) => Health::LABELS[$r['health'][0]], 'Why' => static fn ($r) => implode('; ', $r['health'][1])];
    $person = ['Name' => static fn ($r) => $r['name'], 'Role' => static fn ($r) => $r['designation'] ?: $r['role']];
    $late = isset($one['delivery']) ? ['Projects on time' => static fn ($r) => $r['delivery']['ontime'], 'Projects late' => static fn ($r) => $r['delivery']['late'], 'Projects without a deadline' => static fn ($r) => $r['delivery']['undated'], 'Projects finished' => static fn ($r) => $r['delivery']['finished']] : [];
    if ($tab === 'managers') {
      $c = $person + ['Team' => static fn ($r) => count($r['staff']), 'Tasks counted' => static fn ($r) => $r['of'] === 'team' ? 'of the team' : 'on their projects'] + $projects + $late + $tasks;
      if (isset($one['hours'])) { $c['Own hours'] = static fn ($r) => self::h($r['hours']['cur']); }
      if (isset($one['team_hours'])) { $c['Team hours'] = static fn ($r) => self::h($r['team_hours']['cur']); }
      if (isset($one['meetings'])) { $c += ['Meetings held' => static fn ($r) => $r['meetings']['held'], 'Meetings planned' => static fn ($r) => $r['meetings']['planned']]; }
      if (isset($one['clients'])) { $c += ['Clients' => static fn ($r) => $r['clients'], 'Client updates logged' => static fn ($r) => $r['logs']['cur']]; }
      if (isset($one['waiting'])) { $c += ['Work reports reviewed' => static fn ($r) => $r['reviewed'], 'Work reports waiting' => static fn ($r) => $r['waiting']]; }
      return $c + ['Last active' => static fn ($r) => $r['last_active']] + $end; }
    if ($tab === 'members') {
      $c = $person + ['Department' => static fn ($r) => $r['department'], 'Reporting manager' => static fn ($r) => $r['reports_to']] + $tasks;
      if (isset($one['project_n'])) { $c['Open projects'] = static fn ($r) => $r['project_n']; }
      if (isset($one['hours'])) { $c += ['Hours' => static fn ($r) => self::h($r['hours']), 'Scheduled hours' => static fn ($r) => isset($r['expected']) ? self::h($r['expected']) : null, 'Days present' => static fn ($r) => $r['present']]; }
      if (isset($one['leave'])) { $c['Days on leave'] = static fn ($r) => $r['leave']; }
      return $c + ['Last active' => static fn ($r) => $r['last_active']] + $end; }
    if ($tab === 'projects') {
      $c = ['Project' => static fn ($r) => $r['name'], 'Code' => static fn ($r) => $r['code']] + (feature_on('clients') ? ['Client' => static fn ($r) => $r['client']] : []) + ['Manager' => static fn ($r) => $r['manager'], 'Team' => static fn ($r) => implode(', ', array_column($r['team'], 'name')), 'Progress %' => static fn ($r) => $r['progress'],
        'Start' => static fn ($r) => $r['start_date'], 'Deadline' => static fn ($r) => $r['deadline'], 'Finished on' => static fn ($r) => $r['completed_on'], 'To do' => static fn ($r) => $r['by_status']['todo'], 'In progress' => static fn ($r) => $r['by_status']['in_progress'], 'In review' => static fn ($r) => $r['by_status']['review'], 'Done' => static fn ($r) => $r['by_status']['done']] + $tasks
        + ['Milestones' => static fn ($r) => $r['ms'], 'Milestones done' => static fn ($r) => $r['ms_done'], 'Milestones late' => static fn ($r) => $r['ms_late']];
      if (isset($one['hours'])) { $c['Hours'] = static fn ($r) => self::h($r['hours']['cur']); }
      return $c + $end; }
    $c = ['Client' => static fn ($r) => $r['name'], 'Industry' => static fn ($r) => $r['industry'], 'Managers' => static fn ($r) => implode(', ', array_column($r['managers'], 'name'))] + $projects + $late + $tasks;
    if (isset($one['pay'])) { $c += ['Payments due' => static fn ($r) => $r['pay']['judged'], 'Paid on time' => static fn ($r) => $r['pay']['ontime'], 'Paid late' => static fn ($r) => $r['pay']['late'], 'Overdue payments' => static fn ($r) => $r['pay']['overdue'], 'Oldest overdue since' => static fn ($r) => $r['pay']['oldest'], 'Paid on time %, last 12 months' => static fn ($r) => $r['pay']['year_rate']]; }
    if (isset($one['hours'])) { $c['Hours'] = static fn ($r) => self::h($r['hours']['cur']); }
    $c += ['Updates logged' => static fn ($r) => $r['logs']['cur'], 'Last contact' => static fn ($r) => $r['last_contact']];
    if (array_key_exists('next_meeting', $one)) { $c['Next meeting'] = static fn ($r) => $r['next_meeting']; }
    return $c + $end; }

  /** [headings, lines] for Response::csv(). */
  public static function table(string $tab, array $rows): array {
    $c = self::columns($tab, $rows ? reset($rows) : []);
    return [array_keys($c), array_map(static fn ($r) => array_map(static fn ($f) => $f($r), array_values($c)), array_values($rows))]; } }
