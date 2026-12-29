<?php
namespace Modules\Meetings\Services;
use Core\{DB, Request};

/**
 * Filters of the Meetings page and My meetings: title, client, project and team member, plus reviewed state and source for the list of notes.
 * A team member took part when they were invited and did not decline, organised it, are named among the people of the notes (by their Niyanta address, the address of
 * their connected note taker or calendar, or their name), or when their own note taker recorded it. Notes without any names count for whoever added them.
 */
final class Filter {
  public const STATES = ['' => 'All', 'new' => 'Not reviewed yet', 'done' => 'Reviewed', 'dismissed' => 'Dismissed'];
  /** Logged with a finished (or failed) summary that nobody opened yet. */
  public const REVIEW = "(mt.status='linked' AND mt.reviewed_at IS NULL AND mt.summary_status IN ('done','failed'))";
  private const BOTS = "('fireflies','fathom','tldv')";

  private function __construct(public string $q, public int $client, public int $project, public int $person, public string $state, public string $source) {}

  public static function from(Request $r): self {
    $pid = feature_on('projects') ? max(0, $r->int('project')) : 0; $cid = max(0, $r->int('client')); $st = $r->str('state'); $src = $r->str('source');
    if ($pid && $cid && (int) DB::value('SELECT client_id FROM projects WHERE id=?', [$pid]) !== $cid) { $pid = 0; } /* another client was chosen: its projects do not fit any more */
    return new self(trim(mb_substr($r->str('q'), 0, 100)), $cid, $pid, max(0, $r->int('person')), isset(self::STATES[$st]) ? $st : '', isset(Recap::SOURCES[$src]) ? $src : ''); }

  /** What the filter bar sets, for links and paging. */
  public function query(): array { return array_filter(['q' => $this->q, 'client' => $this->client, 'project' => $this->project, 'person' => $this->person]); }
  public function active(): bool { return $this->query() !== [] || $this->source !== ''; }

  /** [" AND ...", params] for client, project and title on alias $a. */
  private function base(string $a): array {
    $s = ''; $p = [];
    if ($this->q !== '') { $s .= " AND $a.title LIKE ?"; $p[] = DB::like($this->q); }
    if ($this->client) { $s .= " AND $a.client_id=?"; $p[] = $this->client; }
    if ($this->project) { $s .= " AND $a.project_id=?"; $p[] = $this->project; }
    return [$s, $p]; }

  /** Notes and transcripts, alias mt. */
  public function notes(): array {
    [$s, $p] = $this->base('mt');
    if ($uid = $this->person) {
      $or = ["EXISTS (SELECT 1 FROM meeting_attendees fa JOIN client_activities fo ON fo.id=fa.activity_id WHERE fa.activity_id=mt.activity_id AND ((fa.user_id=? AND COALESCE(fa.response,'')<>'no') OR fo.user_id=?))",
        '(mt.owner_id=? AND (mt.source IN '.self::BOTS." OR COALESCE(mt.participants,'') IN ('','[]','null')))"];
      array_push($p, $uid, $uid, $uid);
      foreach (self::known([$uid])[$uid] ?? [] as $k => $v) { $or[] = 'mt.participants LIKE ?'; $p[] = DB::like((str_starts_with($k, '@') ? '"email":' : '"name":').json_encode($v, JSON_UNESCAPED_UNICODE)); }
      $s .= ' AND ('.implode(' OR ', $or).')'; }
    return [$s, $p]; }

  /** Planned meetings, alias a. */
  public function planned(): array {
    [$s, $p] = $this->base('a');
    if ($this->person) { $s .= " AND (a.user_id=? OR EXISTS (SELECT 1 FROM meeting_attendees fa WHERE fa.activity_id=a.id AND fa.user_id=? AND COALESCE(fa.response,'')<>'no'))"; array_push($p, $this->person, $this->person); }
    return [$s, $p]; }

  /** The user's own Google events belong to no client or project: they stay in the list only without a filter. */
  public function google(): bool { return !$this->query(); }

  /** Names a person goes by in notes: [user id => ['@1' => address, ..., 'n' => name]]. */
  private static function known(array $ids): array {
    if (!$ids) { return []; }
    $in = DB::in($ids); $o = [];
    foreach (DB::all("SELECT id AS k, email, name FROM users WHERE id IN $in UNION ALL SELECT user_id, label, NULL FROM meeting_connections WHERE label LIKE '%@%' AND user_id IN $in UNION ALL SELECT user_id, email, NULL FROM meeting_google WHERE email IS NOT NULL AND user_id IN $in", [...$ids, ...$ids, ...$ids]) as $r) {
      $u = (int) $r['k']; if ($r['email']) { $m = strtolower(trim($r['email'])); if (!in_array($m, $o[$u] ?? [], true)) { $o[$u]['@'.count($o[$u] ?? [])] = $m; } } if ($r['name']) { $o[$u]['n'] = $r['name']; } }
    return $o; }

  /** Who took part in each note: [row id => ['team' => [names], 'guests' => number, 'by' => who recorded or added it when no names are known]]. Rows need id, activity_id, owner_id, owner_name, source, participants. */
  public static function people(array $rows): array {
    if (!$rows) { return []; }
    $names = DB::pairs('SELECT id, name FROM users'); $as = [];
    foreach (self::known(array_keys($names)) as $u => $l) { foreach ($l as $v) { $as[mb_strtolower($v)] ??= $u; } }
    $inv = []; $acts = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'activity_id')))));
    if ($acts) { foreach (DB::all("SELECT fa.activity_id, fa.user_id, fo.user_id AS org FROM meeting_attendees fa JOIN client_activities fo ON fo.id=fa.activity_id WHERE COALESCE(fa.response,'')<>'no' AND fa.activity_id IN ".DB::in($acts), $acts) as $r) { foreach (['org', 'user_id'] as $k) { if ($r[$k]) { $inv[(int) $r['activity_id']][(int) $r[$k]] = 1; } } } }
    $out = [];
    foreach ($rows as $r) {
      $team = $inv[(int) $r['activity_id']] ?? []; $guests = 0; $all = json_decode((string) $r['participants'], true) ?: []; $own = (int) $r['owner_id'];
      if ($own && in_array($r['source'], ['fireflies', 'fathom', 'tldv'], true)) { $team = [$own => 1] + $team; }
      foreach ($all as $x) { $u = $as[strtolower((string) ($x['email'] ?? ''))] ?? $as[mb_strtolower((string) ($x['name'] ?? ''))] ?? 0; if ($u) { $team[$u] = 1; } else { $guests++; } }
      $out[(int) $r['id']] = ['team' => array_values(array_intersect_key($names, $team)), 'guests' => $guests, 'by' => $team || $guests ? null : ($r['owner_name'] ?? null)]; }
    return $out; }

  /** "With Asha, Ravi and 2 guests" */
  public static function with(array $w): string {
    $n = $w['team']; if (count($n) > 4) { $more = count($n) - 3; $n = array_slice($n, 0, 3); $n[] = $more.' more'; }
    if ($w['guests']) { $n[] = plural($w['guests'], 'guest'); }
    if (!$n) { return $w['by'] ? 'Added by '.$w['by'] : ''; }
    $l = array_pop($n); return 'With '.($n ? implode(', ', $n).' and ' : '').$l; }

  /** Choices of the bar: only clients and projects that have a meeting the user may see (projects of the chosen client), and the active team. $mine: just the meetings the user takes part in. */
  public function options(array $u, bool $mine = false): array {
    [$aw, $ap] = $mine ? ['(a.user_id=? OR EXISTS (SELECT 1 FROM meeting_attendees ma WHERE ma.activity_id=a.id AND ma.user_id=?))', [(int) $u['id'], (int) $u['id']]] : Schedule::scope($u, 'a');
    $sql = "SELECT a.client_id AS c, a.project_id AS p FROM client_activities a WHERE a.type='meeting' AND a.meeting_status='scheduled' AND $aw";
    if (!$mine) { [$w, $p] = MeetingAccess::scope($u, 'mt'); $sql .= " UNION SELECT mt.client_id, mt.project_id FROM meeting_transcripts mt WHERE $w"; $ap = [...$ap, ...$p]; }
    $c = $pr = []; foreach (DB::all($sql, $ap) as $r) { if ($r['c']) { $c[(int) $r['c']] = 1; } if ($r['p']) { $pr[(int) $r['p']] = 1; } }
    if ($this->client) { $c[$this->client] ??= 0; } if ($this->project) { $pr[$this->project] ??= 0; }
    /* a client or project put into the address by hand is only named when it has a meeting the user sees */
    $c = array_keys(array_filter($c)); $pr = array_keys(array_filter($pr)); $name = "COALESCE(NULLIF(c.company,''), c.name)";
    $clients = $c ? DB::pairs("SELECT c.id, $name FROM clients c WHERE c.id IN ".DB::in($c).' ORDER BY 2', $c) : [];
    $projects = $pr && feature_on('projects') ? DB::pairs('SELECT p.id, '.($this->client ? 'p.name' : "CONCAT(p.name, IF(c.id IS NULL, '', CONCAT(' (', $name, ')')))").' FROM projects p LEFT JOIN clients c ON c.id=p.client_id WHERE p.id IN '.DB::in($pr).($this->client ? ' AND p.client_id=?' : '').' ORDER BY p.name, p.id', $this->client ? [...$pr, $this->client] : $pr) : [];
    return ['clients' => $clients, 'projects' => $projects, 'people' => DB::pairs("SELECT id, name FROM users WHERE status='active' OR id=? ORDER BY name", [$this->person])]; } }
