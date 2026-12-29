<?php
namespace Modules\Meetings\Services;
use Core\{Crypto, DB, Notify};

/**
 * Google Calendar side of planned meetings. Niyanta is saved first; queue() marks the meeting, push() then creates, updates or removes the event on the organiser's primary calendar
 * (with a Meet link unless another link was given) and the cron job repeats what failed for a passing reason. The event id is chosen and stored here before the first call, so a lost
 * answer never makes a second event. Guests are only added, and Google only sends e-mail, for the groups the organiser ticked.
 * sync() reads the member's own next two weeks into meeting_google_events (encrypted); events() returns them to that member only.
 */
final class GoogleCalendar {
  public const DAYS = 14;
  private const EVENTS = '/calendars/primary/events';
  private const ANSWERS = ['accepted' => 'yes', 'tentative' => 'maybe', 'declined' => 'no'];

  /** A clean http(s) link or null. */
  public static function link(mixed $u): ?string {
    $u = is_string($u) ? trim($u) : '';
    if ($u === '' || strlen($u) > 500 || preg_match('/[\s\x00-\x1f\x7f<>"\\\\]/', $u) || !filter_var($u, FILTER_VALIDATE_URL)) { return null; }
    $p = parse_url($u);
    return in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) && !empty($p['host']) && !isset($p['user']) && !isset($p['pass']) ? $u : null; }

  /** Name of the meeting service behind a link, for buttons and hints. */
  public static function service(?string $u): string {
    $h = strtolower((string) parse_url((string) $u, PHP_URL_HOST)); $is = static fn (string $d) => $h === $d || str_ends_with($h, '.'.$d);
    return match (true) { $is('meet.google.com') => 'Google Meet', $is('zoom.us'), $is('zoom.com') => 'Zoom', $is('teams.microsoft.com'), $is('teams.live.com') => 'Microsoft Teams', $is('webex.com') => 'Webex', default => $h !== '' ? preg_replace('/^www\./', '', $h) : '' }; }

  /** Mark a meeting to go to its organiser's calendar. $add: put it there when it is not there yet. False when there is nothing to do. */
  public static function queue(array $a, bool $add): bool {
    if (self::over($a)) { return false; }
    $id = (int) $a['id']; $uid = (int) $a['user_id'];
    if (!$a['google_event_id'] && !$a['google_state'] && (!$add || !$uid || !Google::active($uid))) { return false; }
    DB::update('meeting_plans', ['google_user_id' => (int) $a['google_user_id'] ?: $uid, 'google_state' => 'pending', 'google_error' => null, 'google_tries' => 0, 'google_next_at' => date('Y-m-d H:i:s', time() + 120)], 'activity_id=?', [$id]); /* the page sends it right away; the cron job is the safety net */
    return true; }

  private static function over(array $a): bool { return strtotime($a['ends_at'] ?: $a['occurred_at']) <= time(); }

  /** Send a queued meeting to Google now. Returns [ok, message for the organiser]. Never throws for a Google problem. */
  public static function push(int $id): array {
    try { return Google::locked('push'.($id % 20), 12, static fn (): array => self::send($id)); }
    catch (GoogleError $e) { return [false, $e->getMessage()]; } }

  private static function send(int $id): array {
    $a = Schedule::find($id);
    if (!$a || !$a['google_state']) { return [true, '']; }
    $uid = (int) $a['google_user_id'];
    try {
      if (!$uid || !Google::row($uid)) { throw new GoogleError('Google Calendar is not connected. Connect it, then press Try again.', 'auth'); }
      if ($a['meeting_status'] === 'cancelled') {
        self::remove($uid, (string) $a['google_event_id'], trim((string) $a['google_guests']) !== '');
        DB::update('meeting_plans', ['google_event_id' => null, 'google_link' => null, 'google_guests' => null, 'google_hash' => null, 'google_state' => null, 'google_error' => null, 'google_next_at' => null] + ((int) $a['join_auto'] ? ['join_url' => null, 'join_auto' => 0] : []), 'activity_id=?', [$id]);
        return [true, 'Removed from Google Calendar.']; }
      $wait = self::upsert($a, $uid);
      return [true, $wait ? 'Google is preparing the Meet link, it appears here in a minute.' : 'Google Calendar is up to date.']; }
    catch (GoogleError $e) {
      $n = min(20, (int) $a['google_tries'] + 1);
      DB::update('meeting_plans', ['google_state' => 'error', 'google_error' => mb_substr($e->getMessage(), 0, 250), 'google_tries' => $n, 'google_next_at' => $e->temporary() && $n < 10 ? date('Y-m-d H:i:s', time() + 60 * min(240, 5 * 2 ** ($n - 1))) : null], 'activity_id=?', [$id]);
      return [false, $e->getMessage()]; } }

  private static function remove(int $uid, string $eid, bool $mail): void {
    if ($eid === '') { return; }
    try { Google::api($uid, 'DELETE', self::EVENTS.'/'.rawurlencode($eid), ['sendUpdates' => $mail ? 'all' : 'none']); }
    catch (GoogleError $e) { if ($e->kind !== 'missing') { throw $e; } } }

  /** E-mail => name of the people to invite through Google: only the groups that were ticked, never the organiser. */
  private static function guests(array $a, int $uid): array {
    if (!(int) $a['invite_team'] && !(int) $a['invite_contacts']) { return []; }
    $me = array_map('strtolower', array_filter([(string) (Google::status($uid)['email'] ?? '')])); $out = [];
    foreach (Schedule::attendees((int) $a['id']) as $p) {
      $m = strtolower(trim((string) $p['email']));
      if (!(int) $a[$p['kind'] === 'user' ? 'invite_team' : 'invite_contacts'] || ($p['kind'] === 'user' && (int) $p['id'] === $uid) || !filter_var($m, FILTER_VALIDATE_EMAIL) || in_array($m, $me, true)) { continue; }
      $out[$m] ??= (string) $p['name']; }
    return $out; }

  /** Create the event, or update it when something Google shows has changed. True while Google still prepares the Meet link. */
  private static function upsert(array $a, int $uid): bool {
    $id = (int) $a['id']; $eid = (string) $a['google_event_id']; $tz = date_default_timezone_get();
    $manual = (int) $a['join_auto'] ? null : $a['join_url'];
    $guests = self::guests($a, $uid); ksort($guests); $before = array_values(array_filter(explode(',', (string) $a['google_guests'])));
    $end = $a['ends_at'] && $a['ends_at'] > $a['occurred_at'] ? $a['ends_at'] : date('Y-m-d H:i:s', strtotime($a['occurred_at']) + 1800);
    /* the agenda goes along until notes or a summary replace it */
    $body = ['summary' => (string) $a['title'], 'description' => $a['transcript_id'] || $a['body'] === MeetingService::PENDING ? '' : mb_substr((string) $a['body'], 0, 5000), 'location' => (string) $manual,
      'start' => ['dateTime' => date('c', strtotime($a['occurred_at'])), 'timeZone' => $tz], 'end' => ['dateTime' => date('c', strtotime($end)), 'timeZone' => $tz], 'source' => ['title' => app_name(), 'url' => absolute_url('/meetings/event/'.$id)]];
    $hash = md5(json_encode([$body, array_keys($guests)]));
    $meet = static fn (): array => ['createRequest' => ['requestId' => bin2hex(random_bytes(12)), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]];
    $people = static fn (array $g): array => array_map(static fn ($m, $n) => array_filter(['email' => $m, 'displayName' => $n]), array_keys($g), $g);
    $cur = null;
    if ($eid !== '') {
      try { $cur = Google::api($uid, 'GET', self::EVENTS.'/'.rawurlencode($eid)); } catch (GoogleError $e) { if ($e->kind !== 'missing') { throw $e; } }
      if (($cur['status'] ?? '') === 'cancelled') { $cur = null; } }
    if (!$cur) {
      $eid = 'nt'.bin2hex(random_bytes(16)); /* a deleted event's id cannot be used again */
      DB::update('meeting_plans', ['google_event_id' => $eid], 'activity_id=?', [$id]);
      try { $ev = self::save($uid, 'POST', self::EVENTS, (bool) $guests, $body + ['id' => $eid, 'attendees' => $people($guests)] + ($manual ? [] : ['conferenceData' => $meet()])); }
      catch (GoogleError $e) { if ($e->kind !== 'conflict') { throw $e; } $ev = Google::api($uid, 'GET', self::EVENTS.'/'.rawurlencode($eid)); } }
    else {
      $conf = $manual ? (empty($cur['conferenceData']) ? [] : ['conferenceData' => null]) : (self::join($cur) !== null || self::pending($cur) ? [] : ['conferenceData' => $meet()]);
      $ev = $cur;
      if ($hash !== $a['google_hash'] || $conf) {
        /* the attendee list is replaced as a whole: keep the answers Google already has and guests added in Google itself, drop only people Niyanta had invited */
        $list = []; $left = $guests; $moved = strtotime((string) ($cur['start']['dateTime'] ?? '')) !== strtotime($a['occurred_at']);
        foreach ((array) ($cur['attendees'] ?? []) as $x) {
          $m = strtolower((string) ($x['email'] ?? '')); if ($moved && empty($x['self'])) { unset($x['responseStatus']); } /* a new time asks everyone again */
          if (isset($left[$m])) { unset($left[$m]); $list[] = $x; } elseif (!in_array($m, $before, true)) { $list[] = $x; } }
        $list = [...$list, ...$people($left)];
        $ev = self::save($uid, 'PATCH', self::EVENTS.'/'.rawurlencode($eid), $guests || $before, $body + ['attendees' => $list] + $conf); } }
    $url = $manual ?: self::join($ev); $wait = !$manual && !$url && self::pending($ev) && (int) $a['google_tries'] < 5;
    DB::update('meeting_plans', ['google_event_id' => $eid, 'google_link' => self::link($ev['htmlLink'] ?? null), 'google_guests' => $guests ? implode(',', array_keys($guests)) : null, 'google_hash' => $hash, 'google_state' => $wait ? 'wait' : 'ok', 'google_error' => null, 'google_tries' => $wait ? (int) $a['google_tries'] + 1 : 0,
      'google_next_at' => $wait ? date('Y-m-d H:i:s', time() + 60) : null, 'join_url' => $url, 'join_auto' => $url && !$manual ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')], 'activity_id=?', [$id]);
    return $wait; }

  private static function pending(array $ev): bool { return ($ev['conferenceData']['createRequest']['status']['statusCode'] ?? '') === 'pending'; }

  /** Insert or patch; an account that may not create Meet links still gets the event, without a link. */
  private static function save(int $uid, string $method, string $path, bool $mail, array $ev): array {
    $q = ['conferenceDataVersion' => 1, 'sendUpdates' => $mail ? 'all' : 'none'];
    try { return Google::api($uid, $method, $path, $q, $ev); }
    catch (GoogleError $e) { if ($e->kind !== 'error' || empty($ev['conferenceData']) || stripos($e->getMessage(), 'conference') === false) { throw $e; } unset($ev['conferenceData']); return Google::api($uid, $method, $path, $q, $ev); } }

  /** The video link of an event's conference (Meet, or a Zoom / Teams add-on). */
  private static function join(array $ev): ?string {
    foreach ((array) ($ev['conferenceData']['entryPoints'] ?? []) as $p) { if (is_array($p) && ($p['entryPointType'] ?? '') === 'video' && ($u = self::link($p['uri'] ?? null))) { return $u; } }
    return self::link($ev['hangoutLink'] ?? null); }

  /** Tell the member's own copy of the invitation about an answer given in Niyanta (best effort). */
  public static function answer(array $a, array $u, string $r): void {
    if (!$a['google_event_id'] || !in_array(strtolower((string) $u['email']), explode(',', (string) $a['google_guests']), true)) { return; }
    $c = Google::status((int) $u['id']);
    if (!$c || $c['state'] !== 'ok' || strcasecmp((string) $c['email'], (string) $u['email']) !== 0) { return; }
    try { Google::api((int) $u['id'], 'PATCH', self::EVENTS.'/'.rawurlencode($a['google_event_id']), ['sendUpdates' => 'none'], ['attendeesOmitted' => true, 'attendees' => [['email' => $c['email'], 'responseStatus' => array_flip(self::ANSWERS)[$r]]]]); }
    catch (GoogleError) { /* the answer is saved in Niyanta */ } }

  /* ---------- the member's own calendar ---------- */

  /** Read the member's next two weeks, and yesterday for the video links of notes that arrive later (linkAt). The window is fixed for a day, so an unchanged calendar answers with an empty 304. Throws GoogleError. */
  public static function sync(array $c, bool $force = false): string {
    $uid = (int) $c['user_id']; $day = date('Y-m-d'); $from = strtotime($day.' 00:00:00'); $now = date('Y-m-d H:i:s');
    $q = ['timeMin' => date('c', strtotime('-1 day', $from)), 'timeMax' => date('c', strtotime('+'.(self::DAYS + 1).' days', $from)), 'singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => 250,
      'fields' => 'etag,nextPageToken,items(id,status,eventType,summary,start,end,location,hangoutLink,htmlLink,conferenceData/entryPoints(entryPointType,uri),organizer(email,displayName,self),attendees(email,self,responseStatus))'];
    $items = []; $etag = null;
    try {
      for ($i = 0; $i < 3; $i++) {
        $j = Google::api($uid, 'GET', self::EVENTS, $q, null, !$force && !$i && $c['etag'] && $c['etag_day'] === $day ? ['If-None-Match: '.$c['etag']] : []);
        if (!empty($j['_unchanged'])) { DB::update('meeting_google', ['last_sync_at' => $now, 'last_error' => null, 'backoff_until' => null, 'fail_count' => 0], 'user_id=?', [$uid]); return 'unchanged'; }
        array_push($items, ...array_filter((array) ($j['items'] ?? []), 'is_array'));
        $etag = $i || !empty($j['nextPageToken']) ? null : ($j['etag'] ?? null);
        if (empty($j['nextPageToken'])) { break; }
        $q['pageToken'] = $j['nextPageToken']; } }
    catch (GoogleError $e) {
      $n = min(200, (int) $c['fail_count'] + 1);
      DB::update('meeting_google', ['last_error' => mb_substr($e->getMessage(), 0, 250), 'fail_count' => $n, 'backoff_until' => date('Y-m-d H:i:s', time() + 60 * min(360, 10 * 2 ** min(6, $n - 1)))], 'user_id=?', [$uid]);
      throw $e; }
    $rows = [];
    foreach ($items as $ev) {
      if (empty($ev['id']) || ($ev['status'] ?? '') === 'cancelled' || !in_array($ev['eventType'] ?? 'default', ['default', 'fromGmail'], true)) { continue; }
      $s = strtotime((string) ($ev['start']['dateTime'] ?? '')); $e = strtotime((string) ($ev['end']['dateTime'] ?? ''));
      if (!$s || !$e) { continue; } /* all-day entries have a date only: holidays and birthdays, not meetings */
      $mine = array_values(array_filter((array) ($ev['attendees'] ?? []), static fn ($x) => !empty($x['self'])))[0]['responseStatus'] ?? null;
      if ($mine === 'declined') { continue; }
      $org = (array) ($ev['organizer'] ?? []);
      $rows[] = ['user_id' => $uid, 'event_id' => mb_substr((string) $ev['id'], 0, 190), 'starts_at' => date('Y-m-d H:i:s', $s), 'ends_at' => date('Y-m-d H:i:s', $e), 'data_enc' => Crypto::encrypt((string) json_encode(['title' => mb_substr(trim((string) ($ev['summary'] ?? '')), 0, 190) ?: '(No title)',
        'join' => self::join($ev) ?? self::link($ev['location'] ?? null), 'link' => self::link($ev['htmlLink'] ?? null), 'by' => !empty($org['self']) ? '' : mb_substr((string) ($org['displayName'] ?? $org['email'] ?? ''), 0, 120), 'answer' => $mine], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))]; }
    DB::transaction(static function () use ($uid, $rows, $etag, $day, $now): void {
      DB::delete('meeting_google_events', 'user_id=?', [$uid]); DB::insertMany('meeting_google_events', $rows);
      DB::update('meeting_google', ['etag' => $etag ? mb_substr((string) $etag, 0, 190) : null, 'etag_day' => $day, 'last_sync_at' => $now, 'last_error' => null, 'backoff_until' => null, 'fail_count' => 0], 'user_id=?', [$uid]); });
    self::answers($uid, $items);
    return count($rows).' events'; }

  /** Answers given in Google to meetings of this organiser: client contacts always, team members only while they have not answered in Niyanta. */
  private static function answers(int $uid, array $items): void {
    $by = [];
    foreach ($items as $ev) { foreach ((array) ($ev['attendees'] ?? []) as $x) { if ($r = self::ANSWERS[$x['responseStatus'] ?? ''] ?? null) { $by[(string) ($ev['id'] ?? '')][strtolower((string) ($x['email'] ?? ''))] = $r; } } }
    if (!$by) { return; }
    $ids = array_map('strval', array_keys($by));
    $map = DB::pairs("SELECT activity_id, google_event_id FROM meeting_plans WHERE google_user_id=? AND google_event_id IN ".DB::in($ids), [$uid, ...$ids]);
    if (!$map) { return; }
    foreach (DB::all('SELECT ma.id, ma.activity_id, ma.user_id, ma.response, COALESCE(u.email, c.email) AS email FROM meeting_attendees ma LEFT JOIN users u ON u.id=ma.user_id LEFT JOIN client_contacts c ON c.id=ma.contact_id WHERE ma.activity_id IN '.DB::in($map), array_map('intval', array_keys($map))) as $m) {
      $r = $by[$map[$m['activity_id']]][strtolower((string) $m['email'])] ?? null;
      if ($r && $r !== $m['response'] && (!$m['user_id'] || !$m['response'])) { DB::update('meeting_attendees', ['response' => $r, 'responded_at' => date('Y-m-d H:i:s')], 'id=?', [$m['id']]); } } }

  /** The member's own coming events, shaped like Schedule rows. Only ever call it with the signed-in member's id. Old copies (a day without contact) are not shown, and nothing while someone else is logged in as the member. */
  public static function events(int $uid): array {
    if (!Google::personal()) { return []; }
    $rows = DB::all("SELECT e.event_id, e.starts_at, e.ends_at, e.data_enc FROM meeting_google_events e JOIN meeting_google g ON g.user_id=e.user_id AND g.last_sync_at>? WHERE e.user_id=? AND e.ends_at>? ORDER BY e.starts_at, e.id LIMIT 200", [date('Y-m-d H:i:s', time() - 86400), $uid, date('Y-m-d H:i:s')]);
    $out = [];
    foreach ($rows as $r) {
      $d = json_decode((string) Crypto::decrypt($r['data_enc']), true);
      if (is_array($d)) { $out[] = ['google' => true, 'id' => 0, 'event_id' => $r['event_id'], 'title' => (string) $d['title'], 'occurred_at' => $r['starts_at'], 'ends_at' => $r['ends_at'], 'join_url' => $d['join'] ?? null, 'link' => $d['link'] ?? null, 'owner_name' => (string) ($d['by'] ?? ''), 'answer' => $d['answer'] ?? null, 'people' => 0]; } }
    return $out; }

  /** Video link of the member's own event with this title that started around $at, or null: note-takers that do not tell the link. */
  public static function linkAt(int $uid, string $at, string $title): ?string {
    $ts = strtotime($at);
    foreach ($ts ? DB::all('SELECT data_enc FROM meeting_google_events WHERE user_id=? AND starts_at BETWEEN ? AND ? ORDER BY starts_at LIMIT 10', [$uid, date('Y-m-d H:i:s', $ts - 1200), date('Y-m-d H:i:s', $ts + 1200)]) : [] as $r) {
      $d = json_decode((string) Crypto::decrypt($r['data_enc']), true);
      if (is_array($d) && !empty($d['join']) && Parser::norm((string) $d['title']) === Parser::norm($title)) { return (string) $d['join']; } }
    return null; }

  /* ---------- scheduled job ---------- */

  /** Every 5 minutes: send what is queued or failed for a passing reason, remove events of deleted meetings, read calendars that are due. Bounded in time and number. */
  public static function run(int $seconds = 60): string {
    if (!Google::configured()) { return 'Google Calendar not set up'; }
    $end = microtime(true) + $seconds; $now = date('Y-m-d H:i:s'); $sent = 0; $bad = 0; $gone = 0; $read = 0;
    foreach (DB::all("SELECT p.activity_id, p.google_state, p.google_tries, a.occurred_at, a.ends_at, a.title, a.user_id FROM meeting_plans p JOIN client_activities a ON a.id=p.activity_id WHERE p.google_state IN ('pending','error','wait') AND p.google_next_at<=? ORDER BY p.google_next_at LIMIT 25", [$now]) as $r) {
      if (microtime(true) > $end) { break; }
      if (self::over($r)) { DB::update('meeting_plans', ['google_next_at' => null] + ($r['google_state'] === 'wait' ? ['google_state' => 'ok'] : []), 'activity_id=?', [$r['activity_id']]); continue; }
      [$ok] = self::push((int) $r['activity_id']); $ok ? $sent++ : $bad++;
      if ($ok && $r['google_state'] === 'error' && $r['user_id']) { Notify::user((int) $r['user_id'], 'Google Calendar updated: '.$r['title'], 'The meeting has reached Google Calendar now.', '/meetings/event/'.(int) $r['activity_id'], false, 'calendar'); } }
    /* the log entry was deleted: take the event off the calendar too */
    foreach (DB::all('SELECT p.activity_id, p.google_user_id, p.google_event_id, p.google_guests FROM meeting_plans p LEFT JOIN client_activities a ON a.id=p.activity_id WHERE a.id IS NULL LIMIT 25') as $r) {
      if (microtime(true) > $end) { break; }
      try { if ($r['google_event_id'] && Google::active((int) $r['google_user_id'])) { self::remove((int) $r['google_user_id'], $r['google_event_id'], (string) $r['google_guests'] !== ''); } }
      catch (GoogleError $e) { if ($e->temporary()) { continue; } }
      DB::delete('meeting_plans', 'activity_id=?', [$r['activity_id']]); $gone++; }
    foreach (DB::all("SELECT g.* FROM meeting_google g JOIN users u ON u.id=g.user_id AND u.status='active' WHERE g.state='ok' AND (g.last_sync_at IS NULL OR g.last_sync_at<?) AND (g.backoff_until IS NULL OR g.backoff_until<=?) ORDER BY g.last_sync_at LIMIT 60", [date('Y-m-d H:i:s', time() - 870), $now]) as $c) {
      if (microtime(true) > $end) { break; }
      try { self::sync($c); $read++; } catch (GoogleError) { $bad++; } }
    return "sent $sent, read $read calendars".($gone ? ", removed $gone" : '').($bad ? ", $bad waiting" : ''); } }
