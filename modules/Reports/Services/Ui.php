<?php
namespace Modules\Reports\Services;

/** Small HTML pieces shared by the report pages: links that keep the period, change arrows, status pills, names. */
final class Ui {
  /** Report address keeping the period (and extra query values). */
  public static function url(string $path, Period $p, array $q = []): string { return url('/reports'.($path !== '' ? '/'.$path : '').'?'.http_build_query($p->query() + $q)); }

  /** Change against the previous range: [text, up, tone good|bad|flat], or null when there is nothing to compare. $good: true = more is better, false = less is better, null = neither. */
  public static function change(int|float|null $cur, int|float|null $prev, ?bool $good = true, bool $points = false): ?array {
    if ($cur === null || $prev === null || (!$points && !$prev && !$cur)) { return null; }
    $d = $cur - $prev;
    if (!$d) { return ['no change', null, 'flat']; }
    $txt = $points ? abs($d).' pts' : ($prev ? min(999, (int) round(100 * abs($d) / $prev)).'%' : 'from 0');
    return [$txt, $d > 0, $good === null ? 'flat' : (($d > 0) === $good ? 'good' : 'bad')]; }

  public static function delta(int|float|null $cur, int|float|null $prev, ?bool $good = true, bool $points = false, string $was = ''): string {
    if (!$c = self::change($cur, $prev, $good, $points)) { return ''; }
    [$txt, $up, $tone] = $c; $say = ($up === null ? 'No change' : ($up ? 'Up ' : 'Down ').$txt).' against the previous period'.($was !== '' ? ' (was '.$was.')' : '');
    return '<span class="rp-d '.$tone.'" title="'.e($say).'"><i aria-hidden="true">'.($up === null ? '=' : ($up ? '▲' : '▼')).'</i>'.($up === null ? '' : ' '.e($txt)).'<span class="sr"> '.e($say).'</span></span>'; }

  public static function status(array $h): string { return '<span class="pill pill-'.Health::TONES[$h[0]].' rp-st" title="'.e(implode(' · ', $h[1])).'">'.icon(Health::ICONS[$h[0]], 'sm').' '.e(Health::LABELS[$h[0]]).'</span>'; }
  public static function reasons(array $h, int $max = 3): string { return '<ul class="rp-why">'.implode('', array_map(static fn ($t) => '<li>'.e($t).'</li>', array_slice($h[1], 0, $max))).'</ul>'; }

  public static function n(int $n, string $one, ?string $many = null): string { return $n.' '.($n === 1 ? $one : ($many ?? $one.'s')); }
  /** Whole hours for lists ("142 h", under ten "3.5 h"). */
  public static function h(int|float $sec): string { $h = $sec / 3600; return ($h > 0 && $h < 10 ? rtrim(rtrim(number_format($h, 1), '0'), '.') : number_format($h)).' h'; }
  public static function days(float $d): string { return rtrim(rtrim(number_format($d, 1), '0'), '.').' '.($d == 1.0 ? 'day' : 'days'); }
  public static function pct(?int $v): string { return $v === null ? '<span class="muted">-</span>' : $v.'%'; }

  /** Avatar, name (linked to the person's report) and a line below. */
  public static function person(array $r, string $tab, Period $p, string $sub = ''): string {
    return '<span class="rp-who">'.avatar($r['name'], $r['avatar'] ?? null, 'sm').'<span class="grow"><a class="row-link" href="'.e(self::url($tab.'/'.(int) $r['id'], $p)).'">'.e($r['name']).'</a>'.($sub !== '' ? '<span class="t-sub">'.e($sub).'</span>' : '').'</span></span>'; }

  /** "Add note" button; the shared dialog reads from it who gets the note (0 = choose there) and what it is about ($name: its words). Nothing for yourself. */
  public static function noteButton(int $to, string $about = 'performance', string $name = '', string $class = 'btn ghost sm', string $label = 'Add note'): string {
    if ($to && $to === (int) (user()['id'] ?? 0)) { return ''; }
    return '<button type="button" class="'.$class.'" data-modal="rp-note" data-note-id="'.($to ?: '').'" data-note-about="'.e($about).'"'.($name !== '' ? ' data-note-label="'.e($name).'"' : '').($label === '' ? ' title="Add a note about this" aria-label="Add a note'.($name !== '' ? ' about '.e($name) : '').'"' : '').'>'.icon('message', 'sm').($label !== '' ? ' '.e($label) : '').'</button>'; }

  /** Small note button at the end of a row or in a tile. */
  public static function noteIcon(int $to, string $about, string $name): string { return self::noteButton($to === (int) (user()['id'] ?? 0) ? 0 : $to, $about, $name, 'btn icon sm ghost rp-ni', ''); }

  /** What a note is about, linked when the reader may open it. */
  public static function about(array $n): string {
    if (!$n['subject']) { return ''; }
    [$l, $ic] = Notes::SUBJECTS[$n['subject']] ?? ['About', 'info']; $to = Notes::link($n, user());
    return '<p class="rp-ab">'.icon($ic, 'sm').'<span><span class="muted">'.e($l).'</span> '.($to ? '<a href="'.e($to).'">'.e($n['label']).'</a>' : '<b>'.e($n['label']).'</b>').($n['span'] ? '<span class="muted">, '.e($n['span']).'</span>' : '').'</span></p>'; }

  /** Does the client pay on time: words and a line below. */
  public static function pay(array $v, string $today): string {
    if (!$v['n']) { return '<span class="muted">No invoices</span>'; }
    if ($v['overdue']) { return '<b class="rp-late nowrap">Overdue '.self::n(Period::diff($v['oldest'], $today), 'day').'</b><span class="t-sub">'.self::n($v['overdue'], 'invoice').' unpaid</span>'; }
    if ($v['judged']) { return '<b>'.($v['late'] ? 'Paid late' : 'Paid on time').'</b><span class="t-sub">'.$v['ontime'].' of '.$v['judged'].' on time</span>'; }
    return $v['year'] ? '<b>'.$v['year_rate'].'% on time</b><span class="t-sub">last 12 months'.($v['days_late'] ? ', about '.self::n($v['days_late'], 'day').' late' : '').'</span>' : '<span class="muted">Nothing due yet</span>'; }
  /** Projects of a client or manager against their deadlines. */
  public static function onTime(array $v): string {
    if (!$v['judged']) { return '<span class="muted">'.($v['undated'] ? 'No deadline set' : 'No projects').'</span>'; }
    return '<span class="nowrap"><b'.($v['late'] ? ' class="rp-late"' : '').'>'.$v['ontime'].' of '.$v['judged'].'</b> on time</span>'.($v['undated'] ? '<span class="t-sub">'.$v['undated'].' without a deadline</span>' : ''); }
  /** Outcome of one invoice: [text, tone]. */
  public static function invoice(array $i, string $today): array {
    if ($i['status'] === 'paid') { $d = $i['paid_on'] && $i['due_date'] ? Period::diff($i['due_date'], $i['paid_on']) : 0; return $d > 0 ? ['Paid '.self::n($d, 'day').' late', 'lemon'] : ['Paid on time', 'mint']; }
    if ($i['due_date'] && $i['due_date'] < $today) { return ['Overdue '.self::n(Period::diff($i['due_date'], $today), 'day'), 'red']; }
    return [$i['due_date'] ? ($i['due_date'] === $today ? 'Due today' : 'Due in '.self::n(Period::diff($today, $i['due_date']), 'day')) : 'No due date', 'gray']; }

  /** Progress bar with its number. */
  public static function progress(?int $v, string $tone = ''): string { return $v === null ? '<span class="muted">-</span>' : '<span class="rp-prog"><span class="progress'.($tone ? ' '.$tone : '').'" role="img" aria-label="'.$v.'% done"><span style="width:'.max(0, min(100, $v)).'%"></span></span><b>'.$v.'%</b></span>'; }

  /** "12 days left", "Due today" or "3 days late". */
  public static function left(string $d, string $today): string { $n = Period::diff($today, $d); return $n < 0 ? self::n(-$n, 'day').' late' : ($n ? self::n($n, 'day').' left' : 'Due today'); }
  public static function deadline(?string $d, string $today, string $status = 'active', ?string $done = null): string {
    if (!$d) { return '<span class="muted">No deadline</span>'; }
    $late = $d < $today && $status === 'active';
    if ($status === 'completed' && $done) { $n = Period::diff($d, $done); return '<span class="rp-dt">'.e(fdate($d)).'</span><span class="t-sub'.($n > 0 ? ' rp-late' : '').'">'.($n > 0 ? 'Finished '.self::n($n, 'day').' late' : 'Finished on time').'</span>'; }
    return '<span class="rp-dt">'.e(fdate($d)).'</span>'.($status === 'active' ? '<span class="t-sub'.($late ? ' rp-late' : '').'">'.self::left($d, $today).'</span>' : ''); }

  /** Name linked to its page when the reader may open it. */
  public static function named(string $kind, int $id, string $name, ?int $project = null, string $class = ''): string {
    $u = Reports::link($kind, $id, $project);
    return $u ? '<a'.($class ? ' class="'.$class.'"' : '').' href="'.e($u).'">'.e($name).'</a>' : '<span'.($class ? ' class="'.$class.'"' : '').'>'.e($name).'</span>'; } }
