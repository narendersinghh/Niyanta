<?php
namespace Modules\Reports\Services;

/**
 * Server-rendered charts: plain HTML, CSS and inline SVG, no library. Colours come from css/reports.css (--rp-*), so they follow the theme;
 * every chart has a spoken summary, a tooltip per mark (data-tip) and its numbers as text beside it or in a table.
 */
final class Charts {
  /** The three outcomes of a due task, in fixed order and colour. */
  public const DUE = ['ontime' => ['On time', 'good'], 'late' => ['Finished late', 'warn'], 'missed' => ['Overdue, still open', 'bad']];
  public const STATUS = ['done' => ['Done', 'mint'], 'review' => ['In review', 'lav'], 'in_progress' => ['In progress', 'sky'], 'todo' => ['To do', 'idle']];

  public static function legend(array $items): string { return '<ul class="rp-leg">'.implode('', array_map(static fn ($i) => '<li><i class="s-'.$i[1].'"></i>'.e($i[0]).(isset($i[2]) ? ' <b>'.e((string) $i[2]).'</b>' : '').'</li>', $items)).'</ul>'; }

  /** One bar split into parts: [[label, value, colour], ...]; zero parts draw nothing. $of: the full width (default: the sum). */
  public static function split(array $parts, ?float $of = null, string $class = ''): string {
    $sum = array_sum(array_column($parts, 1)); $of = max($of ?? $sum, 0.0001); $h = ''; $say = [];
    foreach ($parts as [$l, $v, $c]) { if ($v > 0) { $h .= '<i class="s-'.$c.'" style="width:'.round(100 * $v / $of, 2).'%" data-tip="'.e($l.': '.$v).'"></i>'; $say[] = $l.' '.$v; } }
    return '<span class="rp-split '.$class.'" role="img" aria-label="'.e($say ? implode(', ', $say) : 'Nothing yet').'">'.$h.'</span>'; }

  public static function due(array $t, ?float $of = null, string $class = ''): string { return self::split(array_map(static fn ($k, $d) => [$d[0], $t[$k], $d[1]], array_keys(self::DUE), self::DUE), $of, $class); }

  /** Horizontal bars, one row per item: [[name, url|null, parts, end label, mark|null], ...] on one shared scale. mark: a target on the same scale. */
  public static function rows(array $rows, string $say): string {
    $max = 0.0001; foreach ($rows as $r) { $max = max($max, array_sum(array_column($r[2], 1)), $r[4] ?? 0); }
    $h = '<div class="rp-rows" role="group" aria-label="'.e($say).'">';
    foreach ($rows as $r) {
      $bar = '<span class="rp-track">'.self::split($r[2], $max).(isset($r[4]) && $r[4] > 0 ? '<em style="left:'.round(100 * $r[4] / $max, 2).'%"></em>' : '').'</span>';
      $in = '<span class="rp-rn truncate">'.e($r[0]).'</span>'.$bar.'<b class="rp-rv">'.e($r[3]).'</b>';
      $h .= $r[1] ? '<a class="rp-row" href="'.e($r[1]).'">'.$in.'</a>' : '<div class="rp-row">'.$in.'</div>'; }
    return $h.'</div>'; }

  /** Round axis top for a maximum: 1, 2, 4, 5, 6, 8, 10 x 10^n. */
  public static function top(float $m): float { if ($m <= 0) { return 1; } $e = 10 ** floor(log10($m)); foreach ([1, 2, 4, 5, 6, 8, 10] as $s) { if ($s * $e >= $m - 1e-9) { return max($s * $e, 2); } } return 10 * $e; }
  private static function num(float $v): string { return rtrim(rtrim(number_format($v, 1), '0'), '.'); }

  /** Columns (kind bar) or a line with a soft area (kind line) over the chart buckets. $labels / $vals share keys. */
  public static function series(string $kind, array $labels, array $vals, string $unit, string $colour, string $what, string $per): string {
    $n = count($vals); $max = max([0, ...array_values($vals)]); $top = self::top($max); $sum = array_sum($vals); $hi = $max > 0 ? array_search($max, $vals, true) : null; $keys = array_keys($vals);
    $say = $what.' per '.$per.': '.self::num($sum).$unit.' in total'.($hi !== null ? ', most on '.$labels[$hi].' with '.self::num($max).$unit : '');
    $every = max(1, (int) ceil($n / 7)); $cols = ''; $ax = '';
    foreach ($keys as $i => $k) {
      $v = (float) $vals[$k]; $pc = round(100 * $v / $top, 2);
      $mark = $kind === 'bar' ? '<i style="height:'.$pc.'%"'.($v > 0 ? '' : ' class="z"').'></i>' : '<i class="dot" style="bottom:'.$pc.'%"></i>';
      $cols .= '<span class="rp-c'.($k === $hi ? ' hi' : '').'" data-tip="'.e(($per === 'week' ? 'Week of ' : '').$labels[$k].': '.self::num($v).$unit).'">'.$mark.($k === $hi ? '<b style="bottom:'.$pc.'%">'.self::num($v).'</b>' : '').'</span>';
      $ax .= '<span>'.($i % $every === 0 ? e($labels[$k]) : '').'</span>'; }
    $svg = '';
    if ($kind === 'line' && $n > 1) {
      $pts = []; foreach ($keys as $i => $k) { $pts[] = round(100 * ($i + .5) / $n, 3).' '.round(100 - 100 * $vals[$k] / $top, 3); }
      $x0 = round(50 / $n, 3); $x1 = round(100 - 50 / $n, 3);
      $svg = '<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><path class="a" d="M'.$x0.' 100L'.implode('L', $pts).'L'.$x1.' 100Z"/><path class="l" d="M'.implode('L', $pts).'"/></svg>'; }
    return '<div class="rp-ser '.$kind.' c-'.$colour.($n > 20 ? ' many' : '').'" role="img" aria-label="'.e($say).'"><div class="rp-y"><span>'.self::num($top).'</span><span>'.self::num($top / 2).'</span><span>0</span></div><div class="rp-plot">'.$svg.$cols.'</div><div class="rp-x">'.$ax.'</div></div>'; }

  /** Donut with the total inside: [[label, value, colour], ...]. */
  public static function donut(array $parts, string $centre, string $sub): string {
    $sum = array_sum(array_column($parts, 1)); $C = 2 * M_PI * 42; $at = 0; $arc = ''; $say = []; $live = count(array_filter($parts, static fn ($p) => $p[1] > 0)); $gap = $live > 1 ? 2.5 : 0;
    foreach ($parts as [$l, $v, $c]) {
      if ($v <= 0) { continue; }
      $len = $C * $v / $sum; $say[] = $l.' '.$v;
      $arc .= '<circle class="s-'.$c.'" cx="50" cy="50" r="42" stroke-dasharray="'.round(max(.5, $len - $gap), 2).' '.round($C - max(.5, $len - $gap), 2).'" stroke-dashoffset="'.round(-$at - $gap / 2, 2).'" data-tip="'.e($l.': '.$v.' of '.$sum).'"/>'; $at += $len; }
    return '<div class="rp-donut" role="img" aria-label="'.e($sub.': '.($say ? implode(', ', $say) : 'none')).'"><svg viewBox="0 0 100 100"><circle class="t" cx="50" cy="50" r="42"/><g transform="rotate(-90 50 50)">'.$arc.'</g></svg><span><b>'.e($centre).'</b><small>'.e($sub).'</small></span></div>'; } }
