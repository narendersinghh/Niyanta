<?php
namespace Modules\Meetings\Services;
use Core\DB;

/**
 * Is this the same meeting? Several people of one meeting may use their own calendar and their own note-taker: the copies differ in title, start, length and wording.
 * Sure signs come first (reference, same words), then the same video link, then time together with title, people and wording. Doubt means two meetings: a duplicate can be
 * dismissed, a wrong merge would mix two conversations.
 */
final class Same {
  /** Sources that know when a meeting really started; an e-mail or a file often carries the time it was sent. */
  private const EXACT = ['fathom', 'fireflies', 'tldv'];
  private const WINDOW = 10800, NEAR = 1200;

  public static function idHash(string $ext): string { return hash('sha256', 'id:'.mb_substr($ext, 0, 190)); }

  /** Remember the reference and the words of a copy. */
  public static function remember(int $id, ?string $ext, ?string $hash): void {
    foreach (array_filter([$ext ? self::idHash($ext) : null, $hash]) as $h) { DB::query('INSERT IGNORE INTO meeting_hashes (hash, transcript_id) VALUES (?,?)', [$h, $id]); } }

  /** References already here, of any copy: [reference => transcript id, 0 when the meeting was deleted]. */
  public static function known(array $ids): array {
    if (!$ids) { return []; }
    $by = []; foreach ($ids as $i) { $by[self::idHash((string) $i)] = (string) $i; }
    $o = []; foreach (DB::column('SELECT hash FROM meeting_gone WHERE hash IN '.DB::in($by), array_keys($by)) as $h) { $o[$by[$h]] = 0; }
    foreach (DB::all('SELECT hash, MIN(transcript_id) AS t FROM meeting_hashes WHERE hash IN '.DB::in($by).' GROUP BY hash', array_keys($by)) as $r) { $o[$by[$r['hash']]] = (int) $r['t']; }
    return $o; }

  /** Was this deleted in Niyanta? Then a note-taker or an e-mail does not bring it back; a person may still add it again. */
  public static function gone(?string $ext, ?string $hash): bool { $h = array_values(array_filter([$ext ? self::idHash($ext) : null, $hash])); return $h && DB::value('SELECT 1 FROM meeting_gone WHERE hash IN '.DB::in($h).' LIMIT 1', $h); }

  /** Delete meetings for good (notes, transcript, summary) and keep only the hashes of their copies. */
  public static function delete(array $ids): int {
    if (!$ids) { return 0; }
    return DB::transaction(static function () use ($ids): int {
      DB::query('INSERT IGNORE INTO meeting_gone (hash, deleted_at) SELECT hash, NOW() FROM meeting_hashes WHERE transcript_id IN '.DB::in($ids), array_values($ids));
      return DB::delete('meeting_transcripts', 'id IN '.DB::in($ids), array_values($ids)); }); }

  /** These members have a copy of their own, so they keep access to the one record. */
  public static function copies(array $ids, int $uid, ?string $tool): void {
    if ($ids) { DB::query('INSERT IGNORE INTO meeting_copies (transcript_id, user_id, tool, created_at) SELECT mt.id, ?, ?, NOW() FROM meeting_transcripts mt WHERE mt.id IN '.DB::in($ids).' AND NOT mt.owner_id<=>?', [$uid, $tool, ...array_values($ids), $uid]); } }

  /**
   * [row, how] of the record that already holds this meeting, or null. how: id, words (the copy carries the same text: proof of having been there) or signs.
   * $doc: title, meeting_at, duration_min, participants, link, external_id, source. $owner: whose copy it is, for meetings planned in Niyanta.
   */
  public static function find(array $doc, string $text, ?int $owner = null): ?array {
    $hash = Parser::hash($text);
    foreach (array_filter(['id' => !empty($doc['external_id']) ? self::idHash((string) $doc['external_id']) : null, 'words' => $hash]) as $how => $h) {
      if ($r = DB::first('SELECT mt.* FROM meeting_hashes h JOIN meeting_transcripts mt ON mt.id=h.transcript_id WHERE h.hash=? ORDER BY mt.id LIMIT 1', [$h])) { return [$r, $how]; } }
    if (!empty($doc['external_id']) && ($r = DB::first('SELECT * FROM meeting_transcripts WHERE external_id=? ORDER BY id LIMIT 1', [mb_substr((string) $doc['external_id'], 0, 190)]))) { return [$r, 'id']; }
    $ts = strtotime((string) ($doc['meeting_at'] ?? '')) ?: time(); $a = date('Y-m-d H:i:s', $ts - self::WINDOW); $b = date('Y-m-d H:i:s', $ts + self::WINDOW);
    foreach (DB::all('SELECT id, title, source, meeting_at, created_at, duration_min, participants, link_key, activity_id FROM meeting_transcripts WHERE meeting_at BETWEEN ? AND ? OR (meeting_at IS NULL AND created_at BETWEEN ? AND ?) ORDER BY ABS(TIMESTAMPDIFF(SECOND, COALESCE(meeting_at, created_at), ?)), id LIMIT 60', [$a, $b, $a, $b, date('Y-m-d H:i:s', $ts)]) as $r) {
      if ($how = self::check($doc, $text, $r, static fn () => (string) DB::value('SELECT COALESCE(transcript, source_summary) FROM meeting_transcripts WHERE id=?', [$r['id']]))) { return [DB::find('meeting_transcripts', (int) $r['id']), $how]; } }
    /* the planned meeting this belongs to already has notes */
    $p = $owner ? self::planned($doc, $owner) : null;
    if ($p && ($r = DB::first('SELECT * FROM meeting_transcripts WHERE activity_id=? ORDER BY id LIMIT 1', [$p]))) { return [$r, 'signs']; }
    return null; }

  /** words, signs or null for one candidate; its text is read only when time, title or people make it possible. */
  private static function check(array $d, string $text, array $r, \Closure $old): ?string {
    $near = self::near($d, $r); $strict = $near === 2;
    if ($strict && !empty($d['link']) && $d['link'] === $r['link_key']) { return 'signs'; }
    $title = self::titles((string) $d['title'], (string) $r['title']); $loose = $title === 1 || Parser::sameTitle((string) $d['title'], (string) $r['title']);
    [$both, $share, $known] = self::people($d['participants'] ?? [], json_decode((string) $r['participants'], true) ?: []);
    if (!$strict && !$loose) { return null; }
    [$o, $n, $fair] = self::words($text, $old());
    if ($loose && $o >= .6) { return $n >= 60 ? 'words' : 'signs'; } /* a few right words are no proof */
    if ($strict && $o >= .3 && $n >= 60) { return 'words'; }
    if (!$near) { return null; }
    $other = $fair && $o < .06; $crowd = $both >= 2 && $share >= .6;
    if ($title === 1) { return $strict && $crowd || !$other && ($both || $strict && !$known) ? 'signs' : null; }
    if (!$strict || !$crowd || $other) { return null; }
    return $title === null || $fair && $o >= .15 ? 'signs' : null; }

  /** 2 = at the same time, 1 = possibly (one side only knows when it was sent), 0 = no. */
  private static function near(array $d, array $r): int {
    if (empty($d['meeting_at']) || empty($r['meeting_at'])) { return 1; }
    $s = strtotime((string) $d['meeting_at']); $t = strtotime((string) $r['meeting_at']); $x = (int) ($d['duration_min'] ?? 0) * 60; $y = (int) $r['duration_min'] * 60;
    $exact = in_array($d['source'] ?? '', self::EXACT, true) && in_array($r['source'], self::EXACT, true);
    $on = $x && $y ? min($s + $x, $t + $y) - max($s, $t) >= .5 * min($x, $y) : abs($s - $t) <= self::NEAR;
    return $on ? 2 : ($exact ? 0 : 1); }

  /** 1 = same, 0 = different, null = one of them says nothing ("Fathom meeting", a Meet code). */
  private static function titles(string $a, string $b): ?int {
    $plain = static fn (string $t) => trim(preg_replace('/\b(fwd?|re|notes?|transcript|recap|summary|by gemini|the|a|an|with|x|and|call|meet(ing)?|impromptu|instant|untitled|new|google|zoom|microsoft|teams|fathom|fireflies|ai|tl dv|tldv|recording|[a-z]{3} [a-z]{4} [a-z]{3})\b/u', ' ', Parser::norm($t)) ?? '');
    $x = preg_replace('/\s+/', ' ', $plain($a)); $y = preg_replace('/\s+/', ' ', $plain($b));
    if ($x === '' || $y === '') { return null; }
    if ($x === $y) { return 1; }
    [$s, $l] = mb_strlen($x) < mb_strlen($y) ? [$x, $y] : [$y, $x];
    if (mb_strlen($s) >= 8 && str_contains($s, ' ') && str_contains(' '.$l.' ', ' '.$s.' ')) { return 1; }
    similar_text($x, $y, $pct);
    return $pct >= 88 && preg_replace('/\D+/', ' ', $x) === preg_replace('/\D+/', ' ', $y) ? 1 : 0; }

  /** [people in both, share of the smaller list, both lists have people]. Matched by address, else by name; note-taker bots do not count. */
  private static function people(array $a, array $b): array {
    $clean = static fn (array $l) => array_values(array_filter($l, static fn ($p) => is_array($p) && !preg_match('/note ?-?taker|fireflies|fathom|tldv|tl;dv|read\.ai|otter\.ai|resource\.calendar/i', ($p['name'] ?? '').' '.($p['email'] ?? ''))));
    $a = $clean($a); $b = $clean($b); $n = 0; $left = $b;
    $k = static fn (?string $s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $s)) ?? '');
    foreach ($a as $p) { foreach ($left as $i => $q) {
      if (!empty($p['email']) && !empty($q['email']) ? strcasecmp($p['email'], $q['email']) === 0 : $k($p['name'] ?? '') !== '' && $k($p['name'] ?? '') === $k($q['name'] ?? '')) { $n++; unset($left[$i]); break; } } }
    return [$n, $a && $b ? $n / min(count($a), count($b)) : 0.0, $a && $b]; }

  /** [overlap, words of the shorter one, comparable]: two transcripts of some length in the same script. */
  private static function words(string $a, string $b): array {
    $n = min(count(explode(' ', Parser::norm(mb_substr($a, 0, 40000)))), count(explode(' ', Parser::norm(mb_substr($b, 0, 40000)))));
    $turns = static fn (string $t) => preg_match_all('/^[^\n:]{2,60}: /mu', $t) >= 4;
    $latin = static fn (string $t) => preg_match_all('/[a-z]/i', $t = mb_substr($t, 0, 6000)) > .5 * max(1, preg_match_all('/\p{L}/u', $t));
    return [Parser::overlap($a, $b), $n, $n >= 150 && $turns($a) && $turns($b) && $latin($a) === $latin($b)]; }

  /** The meeting planned in Niyanta that these notes belong to: same start and same video link, or same title with the member as organiser or guest. */
  public static function planned(array $doc, int $owner): ?int {
    if (empty($doc['meeting_at']) || !in_array($doc['source'] ?? '', self::EXACT, true)) { return null; }
    $ts = strtotime((string) $doc['meeting_at']);
    foreach (DB::all("SELECT a.id, a.title, mp.join_url FROM client_activities a LEFT JOIN meeting_plans mp ON mp.activity_id=a.id WHERE a.type='meeting' AND a.meeting_status IN ('scheduled','held') AND a.occurred_at BETWEEN ? AND ? AND (a.user_id=? OR EXISTS (SELECT 1 FROM meeting_attendees me WHERE me.activity_id=a.id AND me.user_id=?)) ORDER BY ABS(TIMESTAMPDIFF(SECOND, a.occurred_at, ?)), a.id LIMIT 20",
      [date('Y-m-d H:i:s', $ts - self::NEAR), date('Y-m-d H:i:s', $ts + self::NEAR), $owner, $owner, date('Y-m-d H:i:s', $ts)]) as $a) {
      $k = self::link($a['join_url']);
      if ($k && !empty($doc['link']) ? $k === $doc['link'] : self::titles((string) $doc['title'], (string) $a['title']) === 1) { return (int) $a['id']; } }
    return null; }

  /** Short key of a video link: "meet:abcdefghij", "zoom:123", else host and path. */
  public static function link(mixed $u): ?string {
    if (!is_string($u) || ($u = trim($u)) === '') { return null; }
    if (preg_match('/(?:^|meet\.google\.com\/)([a-z]{3})-?([a-z]{4})-?([a-z]{3})(?:$|[?\/#])/i', $u, $m)) { return 'meet:'.strtolower($m[1].$m[2].$m[3]); }
    if (preg_match('/zoom\.us\/(?:j|w|wc|s)\/(?:join\/)?(\d{8,12})/i', $u, $m)) { return 'zoom:'.$m[1]; }
    $p = parse_url($u); $path = rtrim((string) ($p['path'] ?? ''), '/');
    if (empty($p['host']) || $path === '') { return null; }
    $k = strtolower($p['host']).rawurldecode($path);
    return mb_strlen($k) > 120 ? 'h:'.hash('sha256', $k) : $k; }

  /** Is $uid among the people the record names? */
  public static function there(array $r, int $uid): bool {
    $mine = array_map('strtolower', array_filter(DB::column('SELECT email FROM users WHERE id=? UNION SELECT email FROM meeting_google WHERE user_id=?', [$uid, $uid])));
    return (bool) array_intersect($mine, array_map('strtolower', array_filter(array_column(json_decode((string) $r['participants'], true) ?: [], 'email')))); }

  /** One arrival at a time: two note-takers sent at the same moment would not see each other. After 20 seconds it goes on without the lock. */
  public static function alone(callable $fn): mixed {
    static $in = false;
    if ($in || !($h = @fopen(NY_ROOT.'/storage/cache/meeting-notes.lock', 'c'))) { return $fn(); }
    $in = true;
    try { for ($end = microtime(true) + 20; !flock($h, LOCK_EX | LOCK_NB) && microtime(true) < $end; usleep(100000)); return $fn(); }
    finally { $in = false; flock($h, LOCK_UN); fclose($h); } }

  /** Other members with a copy, for the details of a meeting. */
  public static function others(int $id): array { return DB::all('SELECT u.name, c.tool FROM meeting_copies c JOIN users u ON u.id=c.user_id WHERE c.transcript_id=? ORDER BY c.created_at, u.name', [$id]); } }
