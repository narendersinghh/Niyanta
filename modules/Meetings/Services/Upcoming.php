<?php
namespace Modules\Meetings\Services;
use Core\{DB, View};

/** What is coming up for one member: meetings they organise or are invited to plus the events of their own Google calendar, for the dashboard card, My meetings and the Upcoming tab. */
final class Upcoming {
  /** Join is highlighted from this long before the start until the end. */
  public const EARLY = 600;
  private static bool $assets = false;
  private static int $none = 0;

  /** The member's own list, soonest first. */
  public static function mine(array $u, int $limit = 8, ?Filter $f = null): array {
    $rows = Schedule::upcoming($u, null, null, $limit, true, $f ? $f->planned() : ['', []]);
    return $f && !$f->google() ? $rows : array_slice(self::withGoogle($rows, (int) $u['id']), 0, $limit); }

  /** Add the member's own Google events to Schedule::upcoming rows, leaving out those that are Niyanta meetings already (same event, or about the same start and same link or title); a link or title twice in the calendar shows once. */
  public static function withGoogle(array $rows, int $uid): array {
    if (!Google::configured() || !$ev = GoogleCalendar::events($uid)) { return $rows; }
    $ids = array_values(array_unique(array_column($ev, 'event_id')));
    $known = array_flip(DB::column('SELECT mp.google_event_id FROM meeting_plans mp JOIN client_activities a ON a.id=mp.activity_id LEFT JOIN meeting_attendees me ON me.activity_id=a.id AND me.user_id=? WHERE mp.google_event_id IN '.DB::in($ids).' AND (a.user_id=? OR me.id IS NOT NULL)', [$uid, ...$ids, $uid]));
    $sig = static fn (array $r): array => [strtotime($r['occurred_at']), Parser::norm((string) $r['title']), Same::link($r['join_url'] ?? null)];
    $seen = array_map($sig, $rows);
    foreach ($ev as $e) {
      if (isset($known[$e['event_id']])) { continue; }
      [$t, $n, $l] = $s = $sig($e);
      foreach ($seen as [$t2, $n2, $l2]) { if (abs($t - $t2) < 60 && $n !== '' && $n !== 'no title' && $n === $n2 || $l && $l === $l2 && abs($t - $t2) <= 900) { continue 2; } }
      $seen[] = $s; $rows[] = $e; }
    usort($rows, static fn ($a, $b) => strcmp($a['occurred_at'], $b['occurred_at']));
    return $rows; }

  public static function ends(array $r): int { $s = strtotime($r['occurred_at']); $e = $r['ends_at'] ? strtotime($r['ends_at']) : 0; return $e > $s ? $e : $s + 1800; }
  /** Time to join: from 10 minutes before the start until the end. */
  public static function live(array $r): bool { $t = time(); return $t >= strtotime($r['occurred_at']) - self::EARLY && $t < self::ends($r); }

  /** "Now", "in 25 min", "in 3 h", "Tomorrow", "Thu 12 Nov". assets/js/meet-plan.js keeps the near ones ticking. */
  public static function rel(array $r): string {
    $s = strtotime($r['occurred_at']); $m = (int) ceil(($s - time()) / 60);
    if ($m <= 0) { return self::ends($r) > time() ? 'Now' : 'Ended'; }
    if ($m < 60) { return 'in '.$m.' min'; }
    if (date('Y-m-d', $s) === date('Y-m-d')) { return 'in '.intdiv($m, 60).' h'.($m % 60 && $m < 360 ? ' '.($m % 60).' min' : ''); }
    return date('Y-m-d', $s) === date('Y-m-d', strtotime('+1 day')) ? 'Tomorrow' : fdate($r['occurred_at'], 'D d M'); }

  /** data attributes for the live countdown and Join highlight. */
  public static function clock(array $r): string { return ' data-mp-at="'.strtotime($r['occurred_at']).'" data-mp-end="'.self::ends($r).'"'; }

  /** The Join button of a meeting ('' without a link). */
  public static function join(array $r, string $class = 'btn sm'): string {
    if (empty($r['join_url']) || !($l = GoogleCalendar::link($r['join_url'])) || self::ends($r) <= time()) { return ''; }
    $n = GoogleCalendar::service($l);
    return '<a class="'.e($class).' mp-join'.(self::live($r) ? ' live' : '').'" href="'.e($l).'" target="_blank" rel="noopener noreferrer" title="'.e('Join'.($n !== '' ? ' on '.$n : '')).'"'.self::clock($r).'>'.icon('monitor', 'sm').' <span>Join<span class="mp-jx"> meeting</span></span></a>'; }

  /** Going / Maybe / Can't for an invited member. */
  public static function answer(int $id, ?string $now, bool $small = true): string {
    $h = '<form method="post" action="'.e(url('/meetings/event/'.$id.'/respond')).'" class="mp-rsvp'.($small ? ' sm' : '').'" aria-label="Your answer">'.csrf_field();
    foreach (['yes' => ['Going', 'check'], 'maybe' => ['Maybe', 'clock'], 'no' => ["Can't", 'x']] as $k => [$l, $i]) { $h .= '<button name="response" value="'.$k.'" class="'.$k.($now === $k ? ' on' : '').'" aria-pressed="'.($now === $k ? 'true' : 'false').'">'.icon($i, 'sm').' '.e($l).'</button>'; }
    return $h.'</form>'; }

  public static function answerPill(?string $r): string { return match ($r) { 'yes' => '<span class="pill pill-mint">'.icon('check', 'sm').' Going</span>', 'maybe' => '<span class="pill pill-lemon">Maybe</span>', 'no' => '<span class="pill pill-red">Can\'t join</span>', default => '<span class="pill pill-gray">No answer yet</span>' }; }

  /** Stylesheet and script of these pieces, once per page (they are embedded in pages of other modules). */
  public static function assets(): string {
    if (self::$assets) { return ''; }
    self::$assets = true;
    return '<link rel="stylesheet" href="'.e(asset('css/meet-plan.css')).'"><script src="'.e(asset('js/meet-plan.js')).'" defer></script>'; }
  public static function forgetAssets(): void { self::$assets = false; } /* tests render several pages in one process */

  /** Dashboard card for every member, their own meetings and invitations only. $focus (top of the page): the next meeting in focus, then the following ones; else (further down) one quiet line, only when nothing is planned. */
  public static function widget(array $u, bool $focus): string|array {
    $rows = !$focus && self::$none === (int) $u['id'] ? [] : self::mine($u, 6); $next = null; self::$none = $focus && !$rows ? (int) $u['id'] : 0; /* the second zone does not ask again */
    if ($focus !== (bool) $rows) { return ''; }
    $open = array_values(array_filter($rows, static fn ($r) => empty($r['google']) && !empty($r['invited']) && (int) ($r['user_id'] ?? 0) !== (int) $u['id'] && !($r['my_response'] ?? null)));
    foreach ($rows as $i => $r) { if (($r['my_response'] ?? null) !== 'no') { $next = $r; unset($rows[$i]); break; } }
    $ask = Google::configured() && Google::personal(); $gc = $ask ? Google::status((int) $u['id']) : null;
    return ['attention' => attention(count($open), 'Meeting invitation to answer', 'Meeting invitations to answer', count($open) === 1 ? '/meetings/event/'.(int) $open[0]['id'] : (can('meetings.use') ? '/meetings?tab=upcoming' : '/meetings/my'), 'calendar', $open ? str_limit($open[0]['title'], 40) : ''), 'html' => View::partial('meetings::partials/next_up', ['next' => $next, 'rows' => array_slice(array_values($rows), 0, 4), 'people' => $next && $next['id'] ? Schedule::attendees((int) $next['id']) : [], 'uid' => (int) $u['id'], 'listUrl' => can('meetings.use') ? '/meetings?tab=upcoming' : '/meetings/my',
      'offer' => $ask && ($gc['state'] ?? '') !== 'ok' ? ($gc ? 'Reconnect Google Calendar' : 'Connect Google Calendar') : null])]; }

  /** "Connect Google Calendar" / connected card (My account, Meetings > Connections, My meetings). $slim: one line. $page: the card among the other connections. */
  public static function googleCard(array $u, bool $slim = false, bool $page = false): string {
    if (!feature_on('meetings')) { return ''; }
    return View::partial('meetings::partials/google_card', ['c' => Google::personal() ? Google::status((int) $u['id']) : null, 'own' => Google::personal(), 'member' => (string) $u['name'], 'ready' => Google::configured(), 'slim' => $slim, 'page' => $page, 'admin' => ($u['role_slug'] ?? '') === 'super_admin']); } }
