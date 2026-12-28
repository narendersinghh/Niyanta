<?php
namespace Modules\Reports\Services;

/**
 * The time range of a report: a day, a week (Monday to Sunday), a month or any from-to range, read from the query string
 * (p = day|week|month|custom, d = any date inside it, from / to for custom) so links, tabs and downloads share it.
 * $end is the last day that has already begun; a range still running is compared with the same number of days before it.
 */
final class Period {
  public const MAX_DAYS = 366;
  public readonly string $end;
  public readonly string $prevFrom;
  public readonly string $prevEnd;

  private function __construct(public readonly string $kind, public readonly string $from, public readonly string $to, public readonly string $today) {
    $this->end = max($from, min($to, $today));
    $days = self::diff($from, $this->end);
    if ($kind === 'month') {
      $this->prevFrom = date('Y-m-01', strtotime($from.' -1 day'));
      $last = date('Y-m-t', strtotime($this->prevFrom));
      $this->prevEnd = $this->end === $to ? $last : min($last, self::add($this->prevFrom, $days)); }
    else {
      $len = $kind === 'custom' ? $days + 1 : ($kind === 'week' ? 7 : 1);
      $this->prevFrom = self::add($from, -$len);
      $this->prevEnd = self::add($this->prevFrom, $days); } }

  public static function add(string $d, int $n): string { return date('Y-m-d', strtotime($d.' '.($n < 0 ? '' : '+').$n.' day')); }
  /** Whole days from $a to $b. */
  public static function diff(string $a, string $b): int { return (int) round((strtotime($b) - strtotime($a)) / 86400); }
  private static function date(mixed $v): ?string { return is_string($v) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $m[1] >= '2000' && $m[1] < '2100' ? $v : null; }

  /** From query values; anything missing or wrong means this month. Ranges never start in the future and are at most a year long. */
  public static function make(array $q, ?string $today = null): self {
    $today ??= date('Y-m-d');
    $kind = in_array($q['p'] ?? '', ['day', 'week', 'month', 'custom'], true) ? $q['p'] : 'month';
    if ($kind === 'custom') {
      $a = self::date($q['from'] ?? null); $b = self::date($q['to'] ?? null);
      if (!$a && !$b) { $kind = 'month'; }
      else {
        $a ??= $b; $b ??= $a;
        if ($a > $b) { [$a, $b] = [$b, $a]; }
        $a = min($a, $today); $b = min($b, self::add($a, self::MAX_DAYS - 1));
        return new self('custom', $a, max($a, $b), $today); } }
    $d = min(self::date($q['d'] ?? null) ?? $today, $today);
    if ($kind === 'day') { return new self('day', $d, $d, $today); }
    if ($kind === 'week') { $m = self::add($d, 1 - (int) date('N', strtotime($d))); return new self('week', $m, self::add($m, 6), $today); }
    return new self('month', date('Y-m-01', strtotime($d)), date('Y-m-t', strtotime($d)), $today); }

  public function days(): int { return self::diff($this->from, $this->end) + 1; }
  public function running(): bool { return $this->to >= $this->today; }

  /** Query values that rebuild this range. */
  public function query(): array {
    if ($this->kind === 'custom') { return ['p' => 'custom', 'from' => $this->from, 'to' => $this->to]; }
    return ['p' => $this->kind] + ($this->from <= $this->today && $this->to >= $this->today ? [] : ['d' => $this->from]); }

  /** The range before (-1) or after (1); null when it would start in the future. */
  public function step(int $dir): ?array {
    if ($this->kind === 'custom') {
      $len = self::diff($this->from, $this->to) + 1; $a = self::add($this->from, $dir * $len);
      return $a > $this->today ? null : ['p' => 'custom', 'from' => $a, 'to' => self::add($a, $len - 1)]; }
    $d = $dir < 0 ? self::add($this->from, -1) : self::add($this->to, 1);
    return $d > $this->today ? null : ['p' => $this->kind, 'd' => $d]; }

  /** The preset buttons: [key => [label, query, active]]. */
  public function presets(): array {
    $last = date('Y-m-01', strtotime(date('Y-m-01', strtotime($this->today)).' -1 day'));
    $in = $this->from <= $this->today && $this->to >= $this->today;
    return ['day' => ['Today', ['p' => 'day'], $this->kind === 'day' && $in], 'week' => ['This week', ['p' => 'week'], $this->kind === 'week' && $in], 'month' => ['This month', ['p' => 'month'], $this->kind === 'month' && $in],
      'last' => ['Last month', ['p' => 'month', 'd' => $last], $this->kind === 'month' && $this->from === $last]]; }

  private static function span(string $a, string $b): string {
    if ($a === $b) { return date('j M Y', strtotime($a)); }
    $x = strtotime($a); $y = strtotime($b);
    return date(date('Y', $x) !== date('Y', $y) ? 'j M Y' : (date('m', $x) !== date('m', $y) ? 'j M' : 'j'), $x).' to '.date('j M Y', $y); }

  public function label(): string {
    return match ($this->kind) { 'day' => ($this->from === $this->today ? 'Today, ' : '').date('D j M Y', strtotime($this->from)), 'month' => date('F Y', strtotime($this->from)), default => self::span($this->from, $this->to) }; }
  /** What the arrows compare with, e.g. "1 to 28 Nov 2026". */
  public function against(): string { return self::span($this->prevFrom, $this->prevEnd); }
  public function slug(): string { return $this->from === $this->to ? $this->from : $this->from.'-to-'.$this->to; }

  /** Date-time bounds for >= / < comparisons: [from, end, previous from, previous end]. */
  public function bounds(): array { return [$this->from.' 00:00:00', self::add($this->end, 1).' 00:00:00', $this->prevFrom.' 00:00:00', self::add($this->prevEnd, 1).' 00:00:00']; }

  /** Chart range: a single day shows the two weeks up to it. */
  public function chartFrom(): string { return $this->days() < 2 ? self::add($this->end, -13) : $this->from; }

  /** Chart buckets from chartFrom() to $end: days (up to 31), weeks (up to about 26) or months. [unit, [first day => label]]. */
  public function buckets(): array {
    $a = $this->chartFrom(); $n = self::diff($a, $this->end) + 1;
    $unit = $n <= 31 ? 'day' : ($n <= 184 ? 'week' : 'month'); $out = [];
    for ($d = $a; $d <= $this->end; $d = self::add($d, 1)) { $k = self::bucket($unit, $d); $out[$k] ??= $unit === 'month' ? date('M y', strtotime($k)) : date('j M', strtotime($k)); }
    return [$unit, $out]; }
  public static function bucket(string $unit, string $d): string { return $unit === 'day' ? $d : ($unit === 'week' ? self::add($d, 1 - (int) date('N', strtotime($d))) : date('Y-m-01', strtotime($d))); } }
