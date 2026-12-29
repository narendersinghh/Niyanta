<?php
namespace Modules\Reports\Services;

/** PDF of a tab and of a detail page, drawn with Sheet from the same rows as the pages. Notes to people stay out of it: a file is easily passed on. */
final class ReportPdf {
  private const BAD = '#C42626';

  private static function sheet(string $title, string $sub, Period $p): Sheet {
    $c = (string) (setting('appearance.primary_color') ?: setting('branding.primary_color', '#0966F4'));
    return new Sheet($title, $sub, $p->label(), $p->against(), preg_match('/^#[0-9a-f]{6}$/i', $c) ? $c : '#0966F4'); }
  private static function parts(array $def, array $v): array { return array_map(static fn ($k, $d) => [$d[0], $v[$k], $d[1]], array_keys($def), $def); }
  private static function per(Period $p, array $trend): string { return $p->days() < 2 ? 'Last 14 days' : 'Per '.$trend['unit']; }

  public static function tab(string $tab, Period $p, array $rows, array $totals, array $trend): string {
    $s = self::sheet(Reports::TABS[$tab][0], Ui::n($totals['n'], ...Tiles::NOUN[$tab]), $p);
    if (!$rows) { $s->note('There is nothing to report for this list.'); return $s->output(); }
    $s->tiles(Tiles::tab($tab, $totals)); $s->share('Status now', Health::parts($totals['health']), Ui::n($totals['n'], ...Tiles::NOUN[$tab]));
    $s->trend($trend, $tab === 'managers' ? (isset($totals['people']) ? 'Work of their teams' : 'Work on managed projects') : ($tab === 'members' ? 'Work of the whole team' : 'Project work'), self::per($p, $trend));
    if ($tab === 'managers') { $s->heading(Reports::TABS[$tab][0], '', 150); if (isset(reset($rows)['tasks'])) { $s->legend(self::parts(Charts::DUE, ['ontime' => 0, 'late' => 0, 'missed' => 0]), false); } foreach ($rows as $r) { $s->manager($r); } }
    else { $s->heading(Reports::TABS[$tab][0]); $s->table(...(match ($tab) { 'members' => self::members($rows), 'projects' => self::projects($rows, $p), 'clients' => self::clients($rows, $p) })); }
    self::rules($s, $tab);
    return $s->output(); }

  public static function detail(string $tab, Period $p, array $d): string {
    $r = $d['row']; $t = $r['tasks'] ?? null;
    $s = self::sheet($r['name'], Tiles::subtitle($tab, $r), $p);
    $s->status($r['health'], !empty($r['last_active']) ? 'Last active '.ago($r['last_active']) : '');
    $s->tiles(Tiles::detail($tab, $d, $p));
    if ($tab === 'projects') { if (array_sum($r['by_status'])) { $s->share('Tasks by status', self::parts(Charts::STATUS, $r['by_status']), Ui::n(array_sum($r['by_status']), 'task')); } }
    elseif ($t && $t['ontime'] + $t['late'] + $t['missed']) { $s->share('Tasks due in this period', self::parts(Charts::DUE, $t), $t['rate'] === null ? '' : $t['rate'].'% on time'); }
    $s->trend($d['trend'], $tab === 'managers' ? (!empty($r['staff']) ? 'Work of the team' : 'Work on their projects') : 'Work over time', self::per($p, $d['trend']));
    if (!empty($r['staff'])) { $s->heading('Their team', (string) count($r['staff'])); $s->table(...self::members($r['staff'])); }
    if (!empty($d['projects'])) { $s->heading('Projects', (string) count($d['projects'])); $s->table(...self::projects($d['projects'], $p, $tab)); }
    if (!empty($d['clients'])) { $s->heading('Clients', (string) count($d['clients'])); $s->table(...self::clients($d['clients'], $p)); }
    if (!empty($d['invoices'])) { $s->heading('Payments', $r['pay']['year'] ? $r['pay']['year_rate'].'% on time in the last 12 months' : ''); $s->table([['Invoice', 4], ['Due', 2], ['Paid', 2], ['Result', 2.4]], array_map(static function ($i) use ($p) { [$t, $c] = Ui::invoice($i, $p->today); return [['t' => $i['number'], 'b' => true, 'sub' => (string) ($i['title'] ?: $i['project'])], $i['due_date'] ? fdate($i['due_date']) : 'Not set', $i['status'] === 'paid' && $i['paid_on'] ? fdate($i['paid_on']) : ((float) $i['amount_paid'] > 0 ? 'Partly' : 'Not yet'), ['t' => $t, 'c' => $c === 'red' ? self::BAD : Sheet::INK]]; }, $d['invoices'])); }
    if (!empty($d['milestones'])) { $s->heading('Milestones', $r['ms_done'].' of '.$r['ms'].' done'); $s->table([['Milestone', 5], ['Date', 2], ['Status', 2]], array_map(static function ($m) use ($p) { $late = $m['status'] !== 'completed' && $m['due_date'] && $m['due_date'] < $p->today; return [$m['title'], ['t' => $m['due_date'] ? fdate($m['due_date']) : 'No date', 'c' => $late ? self::BAD : Sheet::INK], $late ? ['t' => 'Late', 'c' => self::BAD] : ucfirst(str_replace('_', ' ', $m['status']))]; }, $d['milestones'])); }
    if (!empty($d['people'])) {
      $time = isset(reset($d['people'])['hours']); $s->heading('Who did the work');
      $s->table([['Person', 5], ['Finished', 1.6, 'right'], ['Open', 1.6, 'right'], ['Overdue', 1.6, 'right'], ...($time ? [['Hours', 1.8, 'right']] : [])], array_map(static fn ($u) => [['t' => $u['name'], 'b' => true], $u['tasks']['done'], $u['tasks']['open'], self::late($u['tasks']['overdue']), ...($time ? [Ui::h($u['hours']['cur'])] : [])], $d['people'])); }
    if ($d['overdue']) {
      $s->heading('Overdue tasks', $t['overdue'] > count($d['overdue']) ? 'Oldest '.count($d['overdue']).' of '.$t['overdue'] : (string) count($d['overdue']));
      $who = $tab !== 'members'; $s->table([['Task', 5.4], ...($who ? [['Assigned to', 2.4]] : []), ['Due', 1.7], ['Late by', 1.4, 'right']], array_map(static fn ($o) => [['t' => $o['title'], 'sub' => $tab === 'projects' ? '' : $o['project']], ...($who ? [$o['assignee'] ?? 'Nobody'] : []), fdate($o['due_date']), ['t' => Ui::n(Period::diff($o['due_date'], $p->today), 'day'), 'c' => self::BAD, 'b' => true]], $d['overdue'])); }
    if (!empty($d['log'])) { $s->heading('Latest activity'); $s->table([['What', 5], ['Kind', 1.7], ['Who', 2.2], ['Date', 1.7]], array_map(static fn ($a) => [['t' => $a['title'], 'sub' => (string) $a['project']], ucfirst(str_replace('_', ' ', $a['type'])), (string) $a['author'], fdate($a['occurred_at'])], $d['log'])); }
    return $s->output(); }

  private static function late(int $n): array { return ['t' => (string) $n, 'c' => $n ? self::BAD : Sheet::INK, 'b' => $n > 0]; }
  private static function rules(Sheet $s, string $tab): void { $s->heading('How the status is decided', '', 50); foreach (Health::RULES[$tab] as $r) { $s->note($r); } }

  /* the three tables: [columns, rows] for Sheet::table() */
  private static function members(array $rows): array {
    $one = reset($rows); $w = isset($one['tasks']); $time = isset($one['hours']); $lv = isset($one['leave']); $pr = isset($one['project_n']);
    return [[['Person', 3.1], ...($w ? [['Finished', 1.2, 'right'], ['On time', 1.5], ['Overdue', 1.2, 'right']] : []), ...($pr ? [['Projects', 1.2, 'right']] : []), ...($time ? [['Hours', 1.7, 'right'], ['Present', 1.5, 'right']] : ($lv ? [['Leave', 1.4, 'right']] : [])), ['Status', 3]],
      array_map(static function ($r) use ($w, $time, $lv, $pr) {
        $t = $r['tasks'] ?? null; $c = [['t' => $r['name'], 'b' => true, 'sub' => $r['designation'] ?: $r['role']]];
        if ($w) { array_push($c, ['t' => (string) $t['done'], 'sub' => $t['open'].' open'], $t['rate'] === null ? ['t' => '-', 'c' => Sheet::MUTED] : ['t' => $t['rate'].'%', 'split' => self::parts(Charts::DUE, $t)], self::late($t['overdue'])); }
        if ($pr) { $c[] = $r['project_n']; }
        if ($time) { $c[] = ['t' => Ui::h($r['hours']), 'sub' => !empty($r['expected']) ? 'of '.Ui::h($r['expected']) : '']; $c[] = ['t' => Ui::days($r['present']), 'sub' => !empty($r['leave']) ? Ui::days($r['leave']).' leave' : '']; } elseif ($lv) { $c[] = Ui::days($r['leave']); }
        $c[] = ['h' => $r['health']];
        return $c; }, array_values($rows))]; }

  /** $on: the detail page it stands on, whose own client or manager is not repeated. */
  private static function projects(array $rows, Period $p, string $on = ''): array {
    $noClient = $on === 'clients'; $mgr = $on !== 'managers';
    $time = array_filter($rows, static fn ($r) => isset($r['hours'])) !== [];
    return [[['Project', $mgr ? 3.2 : 4.4], ...($mgr ? [['Manager', 2.2]] : []), ['Progress', 1.7], ['Tasks', 1.3], ['Overdue', 1.2, 'right'], ...($time ? [['Hours', 1.2, 'right']] : []), ['Deadline', 1.8], ['Status', 2.7]],
      array_map(static function ($r) use ($time, $noClient, $mgr, $p) {
        $n = array_sum($r['by_status']); $late = $r['deadline'] && $r['deadline'] < $p->today && $r['status'] === 'active';
        return [['t' => $r['name'], 'b' => true, 'sub' => $noClient ? '' : (string) $r['client']], ...($mgr ? [$r['manager'] ?? 'Nobody'] : []), ['bar' => $r['progress']], $n ? ['t' => $r['by_status']['done'].' of '.$n, 'split' => self::parts(Charts::STATUS, $r['by_status'])] : ['t' => 'None', 'c' => Sheet::MUTED], self::late($r['tasks']['overdue']), ...($time ? [Ui::h($r['hours']['cur'])] : []),
          ['t' => $r['deadline'] ? fdate($r['deadline']) : 'Not set', 'sub' => $r['deadline'] && $r['status'] === 'active' ? Ui::left($r['deadline'], $p->today) : '', 'sc' => $late ? self::BAD : Sheet::MUTED], ['h' => $r['health']]]; }, array_values($rows))]; }

  private static function clients(array $rows, Period $p): array {
    $one = reset($rows); $pr = isset($one['projects']); $pay = isset($one['pay']);
    return [[['Client', 3], ...($pr ? [['Projects', 1.4], ['On time', 1.5], ['Tasks', 1.4]] : []), ...($pay ? [['Payments', 2.5]] : []), ['Last contact', 1.7], ['Status', 2.9]],
      array_map(static function ($r) use ($pr, $pay, $p) {
        $x = $r['projects'] ?? null; $c = [['t' => $r['name'], 'b' => true, 'sub' => implode(', ', array_column($r['managers'], 'name'))]];
        if ($pr) { array_push($c, ['t' => $x['active'].' active', 'sub' => implode(', ', array_filter([$x['on_hold'] ? $x['on_hold'].' on hold' : '', $x['overdue'] ? $x['overdue'].' late' : '']))], $r['delivery']['judged'] ? ['t' => $r['delivery']['ontime'].' of '.$r['delivery']['judged'], 'sub' => $r['delivery']['undated'] ? $r['delivery']['undated'].' no deadline' : '', 'c' => $r['delivery']['late'] ? self::BAD : Sheet::INK] : ['t' => $r['delivery']['undated'] ? 'No deadline' : '-', 'c' => Sheet::MUTED], ['t' => $r['tasks']['rate'] === null ? '-' : $r['tasks']['rate'].'%', 'sub' => $r['tasks']['overdue'] ? $r['tasks']['overdue'].' overdue' : $r['tasks']['open'].' open']); }
        if ($pay) { $v = explode('<span class="t-sub">', Ui::pay($r['pay'], $p->today)); $c[] = ['t' => strip_tags($v[0]), 'sub' => strip_tags($v[1] ?? ''), 'c' => $r['pay']['overdue'] ? self::BAD : Sheet::INK]; }
        $c[] = ['t' => $r['last_contact'] ? fdate($r['last_contact']) : 'None yet', 'sub' => $r['last_contact'] ? ago($r['last_contact']) : '']; $c[] = ['h' => $r['health']];
        return $c; }, array_values($rows))]; } }
