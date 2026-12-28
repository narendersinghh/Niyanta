<?php
namespace Modules\Reports\Services;

/**
 * The key numbers above a report, shared by the page and its PDF: [[label, value, icon, tone, change|null, line below], ...].
 * change = [now, before, more is good (true|false|null), in points, before as text], see Ui::change().
 */
final class Tiles {
  public const NOUN = ['managers' => ['project manager', 'project managers'], 'members' => ['person', 'people'], 'projects' => ['project', 'projects'], 'clients' => ['client', 'clients']];

  private static function tasks(array $t, string $below): array {
    return [['Tasks finished', number_format($t['done']), 'check-circle', 'mint', [$t['done'], $t['done_prev'], true, false, (string) $t['done_prev']], $below],
      ['Finished on time', $t['rate'] === null ? '-' : $t['rate'].'%', 'target', 'sky', [$t['rate'], $t['rate_prev'], true, true, $t['rate_prev'].'%'], $t['judged'] ? $t['ontime'].' of '.$t['judged'].' due' : 'Nothing was due'],
      ['Overdue now', number_format($t['overdue']), 'alert', $t['overdue'] ? 'red' : 'mint', null, 'of '.number_format($t['open']).' open']]; }
  private static function hours(string $label, array $h, string $below): array { return [$label, Ui::h($h['cur']), 'clock', 'lemon', [(int) round($h['cur'] / 3600), (int) round($h['prev'] / 3600), null, false, Ui::h($h['prev'])], $below]; }

  /** Company totals of a tab (Reports::totals()). */
  public static function tab(string $tab, array $totals): array {
    $hl = $totals['health']; $look = ($hl['risk'] ?? 0) + ($hl['warn'] ?? 0);
    $o = [[ucfirst(self::NOUN[$tab][$totals['n'] === 1 ? 0 : 1]), $totals['n'], Reports::TABS[$tab][1], 'lav', null, $look ? $look.' need'.($look === 1 ? 's' : '').' a look' : 'All on track']];
    if (isset($totals['tasks'])) { array_push($o, ...self::tasks($totals['tasks'], '')); }
    if (isset($totals['hours'])) { $o[] = self::hours('Hours tracked', $totals['hours'], ''); }
    return $o; }

  /** One person, project or client ($d: Reports::detail()). */
  public static function detail(string $tab, array $d, Period $p): array {
    $r = $d['row']; $t = $r['tasks'] ?? null; $x = $r['projects'] ?? null; $o = [];
    if ($tab === 'projects') { $o[] = ['Progress', $r['progress'].'%', 'target', 'lav', null, $r['by_status']['done'].' of '.array_sum($r['by_status']).' tasks done']; }
    if ($t) { array_push($o, ...self::tasks($t, $t['open'].' open')); }
    if (isset($r['hours'])) {
      $h = is_array($r['hours']) ? $r['hours'] : ['cur' => $r['hours'], 'prev' => $r['hours_prev']]; $ex = $r['expected'] ?? 0;
      $sub = $ex > 0 ? 'of '.Ui::h($ex).' scheduled' : (isset($r['team_hours']) ? Ui::h($r['team_hours']['cur']).' on their projects' : (isset($d['total_seconds']) ? Ui::h($d['total_seconds']).' in total'.($r['estimated_hours'] > 0 ? ' of '.number_format((float) $r['estimated_hours']).' h planned' : '') : ''));
      $o[] = self::hours($tab === 'managers' ? 'Own hours' : 'Hours tracked', $h, $sub); }
    if ($x) { $o[] = ['Active projects', $x['active'], 'folder', $x['overdue'] ? 'red' : 'lav', null, implode(', ', array_filter([$x['overdue'] ? $x['overdue'].' late' : '', $x['on_hold'] ? $x['on_hold'].' on hold' : ''])) ?: 'None late']; }
    if (isset($r['project_n'])) { $o[] = ['Open projects', $r['project_n'], 'folder', 'lav', null, 'taking part in']; }
    if (isset($r['meetings'])) { $m = $r['meetings']; $o[] = ['Meetings held', $m['held'], 'calendar', 'pink', [$m['held'], $m['prev'], null, false, (string) $m['prev']], $m['planned'].' planned']; }
    if (isset($r['clients'])) { $o[] = ['Client updates', $r['logs']['cur'], 'message', 'peach', [$r['logs']['cur'], $r['logs']['prev'], true, false, (string) $r['logs']['prev']], Ui::n($r['clients'], 'client')]; }
    if (isset($r['waiting'])) { $o[] = ['Work reports reviewed', $r['reviewed'], 'check', 'mint', null, $r['waiting'].' waiting']; }
    if (isset($r['present'])) { $o[] = ['Present', Ui::days($r['present']), 'calendar', 'mint', null, isset($r['leave']) ? Ui::days($r['leave']).' on leave' : '']; }
    elseif (isset($r['leave'])) { $o[] = ['On leave', Ui::days($r['leave']), 'calendar', 'peach', null, '']; }
    if ($tab === 'projects') { $o[] = ['Deadline', $r['deadline'] ? fdate($r['deadline']) : 'Not set', 'flag', 'peach', null, $r['deadline'] && $r['status'] === 'active' ? Ui::left($r['deadline'], $p->today) : '']; }
    if ($tab === 'clients') {
      $o[] = ['Last contact', $r['last_contact'] ? fdate($r['last_contact']) : 'None yet', 'message', 'peach', null, $r['last_contact'] ? ago($r['last_contact']) : ''];
      if (array_key_exists('next_meeting', $r)) { $o[] = ['Next meeting', $r['next_meeting'] ? fdate($r['next_meeting']) : 'None', 'calendar', 'pink', null, $r['next_meeting'] ? ftime($r['next_meeting']) : 'planned']; } }
    return $o; }

  /** Line under the name on a detail page. */
  public static function subtitle(string $tab, array $r): string {
    return match ($tab) {
      'projects' => implode(', ', array_filter([$r['client'], $r['manager'] ? 'managed by '.$r['manager'] : 'no project manager'])),
      'clients' => $r['managers'] ? 'Managed by '.implode(', ', array_column($r['managers'], 'name')) : 'No manager',
      default => $r['designation'] ?: $r['role'] }; }

  /** The numbers on a project manager's panel: [[label, value, words after it, is it late], ...]. */
  public static function facts(array $r): array {
    $o = []; $x = $r['projects'] ?? null; $t = $r['tasks'] ?? null;
    if ($x) { $o[] = ['Projects', (string) $x['active'], 'active'.($x['on_hold'] ? ', '.$x['on_hold'].' on hold' : '').($x['overdue'] ? ', '.$x['overdue'].' late' : ''), false]; $o[] = ['Average progress', $x['open_n'] ? $x['progress'].'%' : '-', '', false]; }
    if ($t) { $o[] = ['Tasks finished', (string) $t['done'], 'before '.$t['done_prev'], false]; $o[] = ['Overdue now', (string) $t['overdue'], 'of '.$t['open'].' open', $t['overdue'] > 0]; }
    if (isset($r['hours'])) { $o[] = ['Hours', Ui::h($r['hours']['cur']), 'own'.(isset($r['team_hours']) ? ', '.Ui::h($r['team_hours']['cur']).' projects' : ''), false]; }
    if (isset($r['meetings'])) { $o[] = ['Meetings', (string) $r['meetings']['held'], 'held, '.$r['meetings']['planned'].' planned', false]; }
    if (isset($r['clients'])) { $o[] = ['Clients', (string) $r['clients'], Ui::n($r['logs']['cur'], 'update').' logged', false]; }
    if (isset($r['waiting'])) { $o[] = ['Work reports', (string) $r['reviewed'], 'reviewed, '.$r['waiting'].' waiting', false]; }
    return $o; } }
