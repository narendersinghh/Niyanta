<?php
namespace Modules\Reports\Services;

/**
 * The status label of a report row. Plain rules, no hidden score: each rule that applies adds a sentence, the worst one decides.
 * The same rules are listed for readers under "How the status is decided" (RULES). Levels: ok (On track), warn (Needs attention), risk (At risk).
 */
final class Health {
  public const LABELS = ['ok' => 'On track', 'warn' => 'Needs attention', 'risk' => 'At risk', 'hold' => 'On hold', 'done' => 'Completed'];
  public const TONES = ['ok' => 'mint', 'warn' => 'lemon', 'risk' => 'red', 'hold' => 'gray', 'done' => 'sky'];
  public const ICONS = ['ok' => 'check-circle', 'warn' => 'alert', 'risk' => 'flag', 'hold' => 'pause', 'done' => 'check'];
  /** Bar and chip colours (s-* in css/reports.css). */
  public const COLOURS = ['risk' => 'bad', 'warn' => 'warn', 'ok' => 'good', 'hold' => 'idle', 'done' => 'sky'];
  /** On-time rates count only with at least this many finished or missed tasks. */
  public const MIN_TASKS = 5;
  /** Tracked hours are compared with the schedule only over at least this many working days. */
  public const MIN_WORKDAYS = 5;
  public const RULES = [
    'managers' => ['Tasks are those of the people who report to the manager; without a team, those of the projects they manage.',
      'At risk: 2 or more active projects past their deadline (or half of them), 5 or more overdue tasks that are at least 30% of the open ones, or fewer than half of the tasks finished on time.',
      'Needs attention: 1 project past its deadline, 5 or more overdue tasks (or 10% of the open ones), under 80% of the tasks on time, work reports waiting for more than 7 days, or no activity for more than 7 days.', 'On track: none of these.'],
    'members' => ['At risk: 5 or more overdue tasks that are at least 30% of the open ones, or fewer than half of the tasks finished on time.',
      'Needs attention: 5 or more overdue tasks (or 10% of the open ones), under 80% of the tasks on time, or tracked hours under 70% of the scheduled hours (from 5 working days on).', 'On track: none of these.'],
    'projects' => ['At risk: past the deadline and not completed, or 5 or more overdue tasks that are at least 30% of the open ones.',
      'Needs attention: due within 7 days with less than 80% progress, a milestone past its date, or 5 or more overdue tasks (or 10% of the open ones).', 'On track: none of these. Projects on hold are not judged.'],
    'clients' => ['At risk: 2 or more active projects past their deadline (or half of them), 2 or more overdue invoices or one overdue for more than 30 days, or 5 or more overdue tasks that are at least 30% of the open ones.',
      'Needs attention: 1 project past its deadline, an overdue invoice, 5 or more overdue tasks (or 10% of the open ones), or no contact logged for more than 30 days.', 'On track: none of these.']];

  /** Counts per level ([level => n]) as chart parts, good news first. */
  public static function parts(array $counts): array { $o = []; foreach (['ok', 'warn', 'risk', 'hold', 'done'] as $k) { if (!empty($counts[$k])) { $o[] = [self::LABELS[$k], (int) $counts[$k], self::COLOURS[$k]]; } } return $o; }

  private static function n(int $n, string $one, ?string $many = null): string { return $n.' '.($n === 1 ? $one : ($many ?? $one.'s')); }

  private static function tasks(array $t): array {
    $o = (int) ($t['overdue'] ?? 0); $open = max($o, (int) ($t['open'] ?? 0));
    if (!$o) { return []; }
    $pct = 100 * $o / max(1, $open); $txt = self::n($o, 'task').' overdue out of '.$open.' open';
    return $o >= 5 && $pct >= 30 ? [['risk', $txt]] : ($o >= 5 || $pct >= 10 ? [['warn', $txt]] : []); }

  private static function rate(array $t): array {
    if (($t['judged'] ?? 0) < self::MIN_TASKS || ($t['rate'] ?? null) === null) { return []; }
    return $t['rate'] < 80 ? [[$t['rate'] < 50 ? 'risk' : 'warn', $t['rate'].'% of the tasks due were finished on time']] : []; }

  private static function projects(array $p): array {
    $o = (int) ($p['overdue'] ?? 0); $n = (int) ($p['active'] ?? 0);
    return $o ? [[$o >= 2 || $o * 2 >= $n && $n > 1 ? 'risk' : 'warn', self::n($o, 'project').' past the deadline']] : []; }

  /** [level, reasons]: the worst level among the findings and their sentences, worst first; one calm sentence when nothing applies. */
  private static function result(array $found, string $calm): array {
    if (!$found) { return ['ok', [$calm]]; }
    usort($found, static fn ($a, $b) => ($a[0] === 'risk' ? 0 : 1) <=> ($b[0] === 'risk' ? 0 : 1));
    return [$found[0][0], array_column($found, 1)]; }

  private static function calm(array $t): string { return ($t['judged'] ?? 0) >= self::MIN_TASKS && ($t['rate'] ?? null) !== null ? $t['rate'].'% of the tasks due were finished on time' : (($t['overdue'] ?? 0) ? self::n((int) $t['overdue'], 'overdue task') : 'Nothing is overdue'); }

  public static function manager(array $r, string $now): array {
    $f = [...self::projects($r['projects'] ?? []), ...self::tasks($r['tasks'] ?? []), ...self::rate($r['tasks'] ?? [])];
    if (!empty($r['waiting']) && !empty($r['waiting_since']) && ($d = (int) floor((strtotime($now) - strtotime($r['waiting_since'])) / 86400)) > 7) { $f[] = ['warn', self::n((int) $r['waiting'], 'work report').' waiting for review, the oldest for '.$d.' days']; }
    if (!empty($r['last_active']) && ($d = (int) floor((strtotime($now) - strtotime($r['last_active'])) / 86400)) > 7) { $f[] = ['warn', 'No activity for '.$d.' days']; }
    return self::result($f, empty($r['staff']) && !($r['projects']['open_n'] ?? 1) && !($r['clients'] ?? 0) ? 'Has no team, open project or client right now' : self::calm($r['tasks'] ?? [])); }

  public static function member(array $r): array {
    $f = [...self::tasks($r['tasks'] ?? []), ...self::rate($r['tasks'] ?? [])];
    if (($r['workdays'] ?? 0) >= self::MIN_WORKDAYS && ($r['expected'] ?? 0) > 0 && isset($r['hours']) && ($pc = (int) round(100 * $r['hours'] / $r['expected'])) < 70) { $f[] = ['warn', 'Tracked '.$pc.'% of the scheduled hours']; }
    return self::result($f, self::calm($r['tasks'] ?? [])); }

  public static function project(array $r, string $today): array {
    if ($r['status'] === 'completed') { $n = ($r['completed_on'] ?? null) && $r['deadline'] ? Period::diff($r['deadline'], $r['completed_on']) : null; return ['done', [$n === null ? 'Finished' : ($n > 0 ? 'Finished '.self::n($n, 'day').' late' : 'Finished on time')]]; }
    if ($r['status'] !== 'active') { return ['hold', [$r['status'] === 'on_hold' ? 'On hold' : 'Inactive']]; }
    $f = []; $left = $r['deadline'] ? Period::diff($today, $r['deadline']) : null;
    if ($left !== null && $left < 0) { $f[] = ['risk', self::n(-$left, 'day').' past the deadline at '.(int) $r['progress'].'% progress']; }
    elseif ($left !== null && $left <= 7 && $r['progress'] < 80) { $f[] = ['warn', ($left ? 'Due in '.self::n($left, 'day') : 'Due today').' at '.(int) $r['progress'].'% progress']; }
    $f = [...$f, ...self::tasks($r['tasks'] ?? [])];
    if (!empty($r['ms_late'])) { $f[] = ['warn', self::n((int) $r['ms_late'], 'milestone').' past the date']; }
    return self::result($f, $left !== null ? ($left ? self::n($left, 'day').' to the deadline' : 'Due today') : self::calm($r['tasks'] ?? [])); }

  public static function client(array $r, string $now): array {
    $f = [...self::projects($r['projects'] ?? []), ...self::tasks($r['tasks'] ?? [])];
    if (!empty($r['pay']['overdue'])) { $d = Period::diff($r['pay']['oldest'], substr($now, 0, 10)); $f[] = [$r['pay']['overdue'] > 1 || $d > 30 ? 'risk' : 'warn', self::n((int) $r['pay']['overdue'], 'invoice').' overdue, '.($r['pay']['overdue'] > 1 ? 'the oldest ' : '').'for '.self::n($d, 'day')]; }
    if (array_key_exists('last_contact', $r) && ($r['projects']['open_n'] ?? 0)) {
      $d = $r['last_contact'] ? (int) floor((strtotime($now) - strtotime($r['last_contact'])) / 86400) : null;
      if ($d === null) { $f[] = ['warn', 'No contact logged yet']; } elseif ($d > 30) { $f[] = ['warn', 'No contact logged for '.$d.' days']; } }
    return self::result($f, self::calm($r['tasks'] ?? [])); } }
