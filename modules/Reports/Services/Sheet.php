<?php
namespace Modules\Reports\Services;
use Core\Pdf;

/**
 * Report pages on top of Core\Pdf (A4 portrait): title band, running header and footer, page breaks, tiles, bars, column charts and
 * tables whose heading repeats on every page. Core\Pdf only draws forward, so a page gets its footer the moment it is opened.
 */
final class Sheet {
  public const L = 40.0;
  public const R = 555.28;
  private const BOTTOM = 790.0;
  public const INK = '#17162E';
  public const MUTED = '#6B6985';
  public const LINE = '#E4E3EE';
  public const SOFT = '#F5F5FB';
  /** Chart and status colours by the names the screen uses (css/reports.css). */
  public const HEX = ['good' => '#12B5A0', 'mint' => '#12B5A0', 'warn' => '#E0940F', 'lemon' => '#E0940F', 'bad' => '#EF4444', 'red' => '#EF4444', 'lav' => '#5B4CF5', 'sky' => '#2E9BF6', 'idle' => '#A9A7BD', 'peach' => '#FF6F59', 'pink' => '#F0508A'];
  /** Status label colours: [background, text]. */
  private const PILL = ['ok' => ['#DDF6F1', '#0A8573'], 'warn' => ['#FFF2DA', '#8F5700'], 'risk' => ['#FEE9E9', '#C42626'], 'hold' => ['#EFEEF6', '#5F5D78'], 'done' => ['#E2F0FE', '#156DBF']];
  private Pdf $pdf;
  private int $page = 1;
  public float $y = 0;

  public function __construct(private readonly string $title, string $sub, string $period, string $against, private readonly string $brand) {
    $this->pdf = new Pdf($title);
    $this->rect(0, 0, $this->pdf->width(), 104, $brand)->rect(0, 104, $this->pdf->width(), 4, '#FF6F59');
    $this->font(true, 9)->text(self::L, 32, mb_strtoupper(company_name()), '#E9E6FF');
    $this->font(true, 21); $this->text(self::L, 58, $this->fit($title, 330), '#FFFFFF');
    $this->font(false, 10); $this->text(self::L, 78, $this->fit($sub, 330), '#E9E6FF');
    $this->font(false, 9)->text(self::R, 32, 'Company report', '#E9E6FF', 'right');
    $this->font(true, 13)->text(self::R, 58, $period, '#FFFFFF', 'right');
    $this->font(false, 9)->text(self::R, 78, 'compared with '.$against, '#E9E6FF', 'right');
    $this->footer(); $this->y = 128; }

  /** Helvetica character widths for codes 32 to 126 (regular, bold); Core\Pdf only estimates them, which is too coarse for right-aligned columns. */
  private const WIDTHS = [
    [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584],
    [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584]];
  private int $bold = 0;
  private float $size = 10;

  private function font(bool $bold, float $size): self { $this->bold = (int) $bold; $this->size = $size; $this->pdf->font($bold, $size); return $this; }
  /** Width of a text in the current font. */
  private function tw(string $s): float { $u = 0; foreach (mb_str_split($s) as $c) { $u += self::WIDTHS[$this->bold][ord($c) - 32] ?? 600; } return $u * $this->size / 1000; }
  private function text(float $x, float $y, string $s, string $color, string $align = 'left'): self { $this->pdf->text($align === 'left' ? $x : $x - $this->tw($s) / ($align === 'right' ? 1 : 2), $y, $s, $color); return $this; }
  private function rect(float $x, float $y, float $w, float $h, string $fill, ?string $stroke = null): self { $this->pdf->rect($x, $y, $w, $h, $fill, $stroke); return $this; }
  private function line(float $x1, float $y1, float $x2, float $y2, string $color, float $wd = .6): self { $this->pdf->line($x1, $y1, $x2, $y2, $color, $wd); return $this; }

  private function footer(): void {
    $this->line(self::L, 806, self::R, 806, self::LINE);
    $this->font(false, 8)->text(self::L, 821, company_name().', created '.fdatetime(date('Y-m-d H:i:s')).'. Internal, please do not pass on.', self::MUTED)->text(self::R, 821, 'Page '.$this->page, self::MUTED, 'right'); }

  /** Start a new page when less than $need points are left; true when it did. */
  public function need(float $need): bool {
    if ($this->y + $need <= self::BOTTOM) { return false; }
    $this->pdf->addPage(); $this->page++;
    $this->font(true, 9)->text(self::L, 34, $this->title, self::INK); $this->line(self::L, 42, self::R, 42, self::LINE);
    $this->footer(); $this->y = 58;
    return true; }

  public function output(): string { return $this->pdf->output(); }

  /** Text cut to a width with the current font. */
  public function fit(string $s, float $w): string {
    $s = trim((string) preg_replace('/\s+/', ' ', $s));
    if ($this->tw($s) <= $w) { return $s; }
    while ($s !== '' && $this->tw($s.'...') > $w) { $s = mb_substr($s, 0, -1); }
    return rtrim($s, ' ,.').'...'; }

  public function heading(string $t, string $right = '', float $with = 60): void {
    $this->need(26 + $with);
    $this->font(true, 12.5)->text(self::L, $this->y + 12, $t, self::INK);
    if ($right !== '') { $this->font(false, 9)->text(self::R, $this->y + 12, $right, self::MUTED, 'right'); }
    $this->y += 24; }

  /** Small wrapped text. */
  public function note(string $t): void {
    $this->font(false, 8.5); $line = ''; $out = [];
    foreach (preg_split('/\s+/', trim($t)) as $w) { $try = $line === '' ? $w : $line.' '.$w; if ($line !== '' && $this->tw($try) > self::R - self::L) { $out[] = $line; $line = $w; } else { $line = $try; } }
    $out[] = $line; $this->need(12 * count($out) + 5); $this->font(false, 8.5);
    foreach ($out as $l) { $this->text(self::L, $this->y + 9, $l, self::MUTED); $this->y += 12; }
    $this->y += 5; }

  /** Status label; returns its width. */
  public function pill(float $x, float $y, string $h, bool $right = false): float {
    [$bg, $fg] = self::PILL[$h]; $t = Health::LABELS[$h]; $this->font(true, 8); $w = $this->tw($t) + 14;
    if ($right) { $x -= $w; }
    $this->rect($x, $y, $w, 15, $bg)->text($x + $w / 2, $y + 10.4, $t, $fg, 'center');
    return $w; }

  /** Status label with all its reasons, on a soft panel. */
  public function status(array $h, string $right = ''): void {
    $n = count($h[1]); $hh = 32 + 13 * $n;
    $this->rect(self::L, $this->y, self::R - self::L, $hh, self::SOFT)->rect(self::L, $this->y, 3, $hh, self::PILL[$h[0]][1]);
    $this->pill(self::L + 14, $this->y + 9, $h[0]);
    if ($right !== '') { $this->font(false, 9)->text(self::R - 12, $this->y + 19, $right, self::MUTED, 'right'); }
    foreach ($h[1] as $i => $t) { $this->font(false, 9.5); $this->text(self::L + 14, $this->y + 38 + 13 * $i, $this->fit($t, 480), self::INK); }
    $this->y += $hh + 14; }

  /** Key numbers from Services/Tiles, four in a row. */
  public function tiles(array $tiles): void {
    $gap = 10; $n = [1 => 4, 2 => 4, 3 => 4, 5 => 5, 6 => 3][count($tiles)] ?? 4;
    $w = (self::R - self::L - $gap * ($n - 1)) / $n;
    foreach (array_chunk($tiles, $n) as $row) {
      $this->need(64);
      foreach ($row as $i => [$l, $v, , $tone, $ch, $sub]) {
        $x = self::L + $i * ($w + $gap); $c = self::HEX[$tone] ?? $this->brand;
        $this->rect($x, $this->y, $w, 56, self::SOFT)->rect($x, $this->y, $w, 2.5, $c);
        $this->font(false, 8); $this->text($x + 9, $this->y + 17, $this->fit($l, $w - 16), self::MUTED);
        $this->font(true, 14); $this->text($x + 9, $this->y + 34, $this->fit((string) $v, $w - 16), self::INK);
        $dx = $ch ? $this->change($x + 9, $this->y + 48, $ch) : 0; $this->font(false, 7.5);
        if ($sub !== '' && $w - 16 - $dx > 20) { $this->text($x + 9 + $dx, $this->y + 48, $this->fit($sub, $w - 14 - $dx), self::MUTED); } }
      $this->y += 66; }
    $this->y += 4; }

  /** "+12%" in the colour of good or bad news; returns the width used. */
  private function change(float $x, float $y, array $ch): float {
    $c = Ui::change($ch[0], $ch[1], $ch[2], $ch[3]);
    if (!$c || $c[1] === null) { return 0; }
    $t = ($ch[1] || $ch[3] ? ($c[1] ? '+' : '-') : '').$c[0]; $this->font(true, 7.5)->text($x, $y, $t, ['good' => '#0A8573', 'bad' => '#C42626', 'flat' => self::MUTED][$c[2]]);
    return $this->tw($t) + 5; }

  /** One bar in parts [[label, value, colour], ...]. */
  public function split(float $x, float $y, float $w, float $h, array $parts, ?float $of = null): void {
    $this->rect($x, $y, $w, $h, '#E9E8F2'); $parts = array_values(array_filter($parts, static fn ($p) => $p[1] > 0)); $of = max($of ?? array_sum(array_column($parts, 1)), 0.0001); $at = $x;
    foreach ($parts as $i => [, $v, $c]) { $pw = $w * $v / $of; $this->rect($at, $y, max(1, $pw - ($i < count($parts) - 1 ? 1.2 : 0)), $h, self::HEX[$c]); if ($i < count($parts) - 1) { $this->rect($at + $pw - 1.2, $y, 1.2, $h, '#FFFFFF'); } $at += $pw; } }

  public function legend(array $parts, bool $values = true): void {
    $x = self::L; $this->font(false, 8.5);
    foreach ($parts as [$l, $v, $c]) {
      $t = $l.($values ? ' '.$v : ''); $this->rect($x, $this->y + 2, 8, 8, self::HEX[$c])->text($x + 12, $this->y + 9.2, $t, self::INK); $x += $this->tw($t) + 28; }
    $this->y += 20; }

  /** Heading, one tall bar and its legend. */
  public function share(string $title, array $parts, string $right = ''): void {
    $this->heading($title, $right, 44); $this->split(self::L, $this->y, self::R - self::L, 14, $parts); $this->y += 21; $this->legend($parts); $this->y += 6; }

  /** Two column charts side by side (or one over the full width) from Metrics::trend(). */
  public function trend(array $trend, string $title, string $per): void {
    $all = array_values(array_filter([$trend['tasks'] !== null ? ['Tasks finished', $trend['tasks'], 'lav', ''] : null, $trend['hours'] !== null ? ['Hours tracked', $trend['hours'], 'sky', ' h'] : null]));
    if (!$all) { return; }
    $this->heading($title, $per, 158); $gap = 24; $w = (self::R - self::L - $gap * (count($all) - 1)) / count($all); $H = 96;
    foreach ($all as $i => [$l, $vals, $c, $u]) {
      $x = self::L + $i * ($w + $gap); $y = $this->y; $max = max([0, ...array_values($vals)]); $top = Charts::top($max); $px = $x + 22; $pw = $w - 22; $n = count($vals); $cw = $pw / $n; $base = $y + 30 + $H; $hit = false;
      $this->rect($x, $y + 3, 8, 8, self::HEX[$c])->font(true, 9)->text($x + 12, $y + 10.5, $l, self::INK)->text($x + $w, $y + 10.5, number_format(array_sum($vals)).$u, self::INK, 'right');
      foreach ([0, .5, 1] as $g) { $gy = $base - $H * $g; $this->line($px, $gy, $x + $w, $gy, $g ? '#ECEBF4' : '#C9C7DA', .6); $this->font(false, 7)->text($px - 5, $gy + 2.5, Charts::num($top * $g), self::MUTED, 'right'); }
      $every = max(1, (int) ceil($n / 6)); $k = 0; $bw = min(18, max(1.5, $cw - max(1.5, $cw * .25)));
      foreach ($vals as $d => $v) {
        $cx = $px + $cw * ($k + .5); $bh = $H * $v / $top;
        if ($v > 0) { $this->rect($cx - $bw / 2, $base - $bh, $bw, $bh, self::HEX[$c]); }
        if ($v > 0 && $v == $max && !$hit) { $hit = true; $this->font(true, 7.5)->text($cx, $base - $bh - 3.5, Charts::num($v), self::INK, 'center'); }
        if ($k % $every === 0) { $this->font(false, 7)->text($cx, $base + 11, $trend['labels'][$d], self::MUTED, 'center'); }
        $k++; } }
    $this->y += 30 + $H + 28; }

  /**
   * Table. $cols: [[label, width share, align], ...]; a cell is text or ['t' => text, 'sub' => line below, 'c' => colour, 'b' => bold] with one of
   * 'bar' => percent, 'split' => parts, 'h' => status row [level, reasons].
   */
  public function table(array $cols, array $rows): void {
    $sum = array_sum(array_column($cols, 1)); $x = self::L; $at = [];
    foreach ($cols as [, $w]) { $cw = (self::R - self::L) * $w / $sum; $at[] = [$x, $cw]; $x += $cw; }
    $head = function () use ($cols, $at): void {
      $this->rect(self::L, $this->y, self::R - self::L, 19, '#EEEBFF'); $this->font(true, 7.8);
      foreach ($cols as $i => $c) { $r = ($c[2] ?? '') === 'right'; $this->text($r ? $at[$i][0] + $at[$i][1] - 6 : $at[$i][0] + 6, $this->y + 12.6, $c[0], '#3B2FB8', $r ? 'right' : 'left'); }
      $this->y += 19; };
    $this->need(60); $head();
    foreach ($rows as $row) {
      $two = false; foreach ($row as $c) { if (is_array($c) && (($c['sub'] ?? '') !== '' || isset($c['h']) && $c['h'][1] || isset($c['split']))) { $two = true; } }
      $h = $two ? 31 : 21; if ($this->need($h)) { $head(); }
      foreach ($row as $i => $c) {
        [$cx, $cw] = $at[$i]; $c = is_array($c) ? $c : ['t' => (string) $c]; $r = ($cols[$i][2] ?? '') === 'right'; $tx = $r ? $cx + $cw - 6 : $cx + 6; $al = $r ? 'right' : 'left'; $w = $cw - 10; $ty = $this->y + 13.5;
        if (isset($c['h'])) { $this->pill($cx + 6, $this->y + 3.5, $c['h'][0]); $this->font(false, 7); $this->text($cx + 6, $this->y + 26.5, $this->fit($c['h'][1][0] ?? '', $w), self::MUTED); continue; }
        if (array_key_exists('bar', $c)) { if ($c['bar'] === null) { $this->font(false, 8.8)->text($cx + 6, $ty, '-', self::MUTED); continue; } $bw = max(10, $w - 28); $this->split($cx + 6, $this->y + 7.5, $bw, 6, [['', $c['bar'], 'lav']], 100); $this->font(true, 8)->text($cx + $cw - 4, $ty, $c['bar'].'%', self::INK, 'right'); }
        elseif (($c['t'] ?? '') !== '') { $this->font(!empty($c['b']), 8.8); $this->text($tx, $ty, $this->fit((string) $c['t'], $w), $c['c'] ?? self::INK, $al); }
        if (isset($c['split'])) { $this->split($cx + 6, $this->y + 20, $w - 2, 5, $c['split']); }
        elseif (($c['sub'] ?? '') !== '') { $this->font(false, 7.4); $this->text($tx, $this->y + 24.5, $this->fit($c['sub'], $w), $c['sc'] ?? self::MUTED, $al); } }
      $this->y += $h; $this->line(self::L, $this->y, self::R, $this->y, self::LINE, .5); }
    $this->y += 16; }

  /** Panel of one project manager: name, status, reasons, on-time bar and the numbers of the card on the page. */
  public function manager(array $r): void {
    $t = $r['tasks'] ?? null; $why = array_slice($r['health'][1], 0, 3); $f = Tiles::facts($r); $rows = array_chunk($f, 4); $h = 46 + 12 * count($why) + ($t ? 28 : 0) + 31 * count($rows) + 4;
    $this->need($h + 10); $x = self::L + 14; $w = self::R - self::L - 28; $y = $this->y;
    $this->rect(self::L, $y, self::R - self::L, $h, '#FFFFFF', self::LINE)->rect(self::L, $y, 3, $h, self::PILL[$r['health'][0]][1]);
    $this->font(true, 12); $this->text($x, $y + 21, $this->fit($r['name'], 330), self::INK);
    $this->font(false, 8.5); $this->text($x, $y + 33, $this->fit($r['designation'] ?: $r['role'], 330), self::MUTED); $this->pill(self::R - 14, $y + 11, $r['health'][0], true); $y += 48;
    foreach ($why as $s) { $this->font(false, 9); $this->text($x, $y + 2, $this->fit($s, $w), self::INK); $y += 12; }
    if ($t) {
      $this->font(false, 8)->text($x, $y + 5, !empty($r['staff']) ? 'Tasks of the team, due in this period' : 'Tasks on their projects, due in this period', self::MUTED)->font(true, 8)->text($x + $w, $y + 5, $t['rate'] === null ? 'Nothing was due' : $t['rate'].'% on time ('.$t['ontime'].' of '.$t['judged'].')', self::INK, 'right');
      $this->split($x, $y + 10, $w, 8, array_map(static fn ($k, $d) => [$d[0], $t[$k], $d[1]], array_keys(Charts::DUE), Charts::DUE)); $y += 28; }
    foreach ($rows as $l) { foreach ($l as $i => [$k, $v, $s, $late]) { $cx = $x + $i * $w / 4; $this->font(false, 7.6)->text($cx, $y + 4, $k, self::MUTED)->font(true, 10.5)->text($cx, $y + 16, $v, $late ? '#C42626' : self::INK); $nx = $cx + $this->tw($v) + 5; $this->font(false, 7.6); $this->text($nx, $y + 16, $this->fit($s, $cx + $w / 4 - $nx - 6), self::MUTED); } $y += 31; }
    $this->y += $h + 10; } }
