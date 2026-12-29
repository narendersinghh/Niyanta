<?php
/** Google Calendar with a fake Google: company setup, connect (state, PKCE, scope), refresh, create / update / cancel, revoked access, rate limit, Google down, private events, invitations and answers, internal meetings, reminders, dashboard card. */
use Core\{Crypto, DB, Features, Settings};
use Modules\Meetings\Services\{Google, GoogleCalendar, GoogleError, Schedule, Upcoming};

/** In-memory Google: tokens and one calendar per account; every call is recorded. */
final class MgFake {
  public array $calls = []; public array $refresh = []; public array $access = []; public array $cal = []; public array $codes = [];
  public ?array $fail = null; /* [code, body] for every Calendar call; code 0: unreachable */
  public string $email = ''; public string $scope = 'openid email https://www.googleapis.com/auth/calendar.events'; public bool $pending = false; public bool $loseAnswer = false;
  public function on(string $method, string $part): array { return array_values(array_filter($this->calls, static fn ($c) => $c[0] === $method && str_contains($c[1], $part))); }
  private function out(int $code, mixed $j = null): array { return ['code' => $code, 'raw' => $j === null ? '' : (string) json_encode($j)]; }
  private function token(string $email): string { $t = 'ya29.'.bin2hex(random_bytes(6)); $this->access[$t] = $email; return $t; }
  public function __invoke(string $m, string $url, array $h, ?string $body): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $path = $p['path'];
    $this->calls[] = [$m, $path, $q, $body, $h];
    if ($url === Google::TOKEN) {
      parse_str((string) $body, $b);
      if ($b['client_secret'] !== 'shh-secret') { return $this->out(401, ['error' => 'invalid_client']); }
      if ($b['grant_type'] === 'authorization_code') {
        if (rtrim(strtr(base64_encode(hash('sha256', $b['code_verifier'], true)), '+/', '-_'), '=') !== ($this->codes[$b['code']] ?? '')) { return $this->out(400, ['error' => 'invalid_grant']); }
        unset($this->codes[$b['code']]); $r = '1//'.bin2hex(random_bytes(6)); $this->refresh[$r] = $this->email;
        $id = 'h.'.rtrim(strtr(base64_encode(json_encode(['iss' => 'https://accounts.google.com', 'aud' => $b['client_id'], 'email' => $this->email])), '+/', '-_'), '=').'.s';
        return $this->out(200, ['access_token' => $this->token($this->email), 'expires_in' => 3599, 'refresh_token' => $r, 'scope' => $this->scope, 'id_token' => $id, 'token_type' => 'Bearer']); }
      return isset($this->refresh[$b['refresh_token']]) ? $this->out(200, ['access_token' => $this->token($this->refresh[$b['refresh_token']]), 'expires_in' => 3599, 'scope' => $this->scope]) : $this->out(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']); }
    if ($url === Google::REVOKE) { parse_str((string) $body, $b); unset($this->refresh[$b['token']]); return $this->out(200, []); }
    if ($this->fail) { if (!$this->fail[0]) { throw new GoogleError('Google could not be reached. Try again in a few minutes.', 'network'); } return $this->out(...$this->fail); }
    $who = $this->access[substr($h[0], strlen('Authorization: Bearer '))] ?? null;
    if ($who === null) { return $this->out(401, ['error' => ['code' => 401, 'errors' => [['reason' => 'authError']]]]); }
    $this->cal[$who] ??= []; $cal = &$this->cal[$who]; $id = rawurldecode((string) (explode('/events/', $path)[1] ?? '')); $in = json_decode((string) $body, true) ?: [];
    if ($m === 'GET' && $id === '') {
      $etag = '"'.md5(json_encode($cal)).'"';
      if (in_array('If-None-Match: '.$etag, $h, true)) { return $this->out(304); }
      return $this->out(200, ['etag' => $etag, 'items' => array_values($cal)]); }
    if ($m === 'POST') {
      if (isset($cal[$in['id']])) { return $this->out(409, ['error' => ['code' => 409, 'errors' => [['reason' => 'duplicate']]]]); }
      $cal[$in['id']] = $this->save(['status' => 'confirmed', 'htmlLink' => 'https://www.google.com/calendar/event?eid='.$in['id'], 'organizer' => ['email' => $who, 'self' => true]] + $in);
      if ($this->loseAnswer) { $this->loseAnswer = false; throw new GoogleError('Google could not be reached. Try again in a few minutes.', 'network'); }
      return $this->out(200, $cal[$in['id']]); }
    if (!isset($cal[$id])) { return $this->out(404, ['error' => ['code' => 404, 'errors' => [['reason' => 'notFound']]]]); }
    if ($m === 'GET') { return $this->out(200, $cal[$id]); }
    if ($m === 'DELETE') { if ($cal[$id]['status'] === 'cancelled') { return $this->out(410); } $cal[$id]['status'] = 'cancelled'; return $this->out(204); }
    $cal[$id] = $this->save(array_replace($cal[$id], $in));
    return $this->out(200, $cal[$id]); }
  private function save(array $e): array {
    if (isset($e['conferenceData']['createRequest']) && empty($e['conferenceData']['entryPoints'])) {
      $e['conferenceData']['createRequest']['status'] = ['statusCode' => $this->pending ? 'pending' : 'success'];
      if (!$this->pending) { $e['hangoutLink'] = 'https://meet.google.com/abc-'.substr($e['id'] ?? 'x', -4).'-xyz'; $e['conferenceData']['entryPoints'] = [['entryPointType' => 'video', 'uri' => $e['hangoutLink']]]; } }
    if (array_key_exists('conferenceData', $e) && $e['conferenceData'] === null) { unset($e['conferenceData'], $e['hangoutLink']); }
    return $e; } }

function mg_fx(): array {
  static $f = null; \Modules\Meetings\Services\MeetingAccess::flush();
  Features::set('feature:meetings', true); unset($_SERVER['HTTP_X_REQUESTED_WITH']);
  Settings::setMany(['meetings.google_client_id' => '123-abc.apps.googleusercontent.com', 'meetings.google_client_secret' => 'shh-secret']);
  Upcoming::forgetAssets();
  $g = new MgFake(); Google::$transport = static fn (...$a) => $g(...$a);
  if (!$f) {
    $now = date('Y-m-d H:i:s');
    $mgr = make_user('manager', 'gina@gcal.test', ['name' => 'Gina Gcal']); $mate = make_user('manager', 'marc@gcal.test', ['name' => 'Marc Gcal']); $emp = make_user('employee', 'elif@gcal.test', ['name' => 'Elif Gcal']); $out = make_user('manager', 'olaf@gcal.test', ['name' => 'Olaf Gcal']);
    $c = DB::insert('clients', ['name' => 'Cara', 'company' => 'Calendar Client Co', 'email' => 'cara@calclient.example', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    DB::insert('client_managers', ['client_id' => $c, 'user_id' => $mgr]);
    $con = DB::insert('client_contacts', ['client_id' => $c, 'name' => 'Cara Contact', 'email' => 'cara.c@calclient.example']);
    \Modules\Projects\Services\ProjectAccess::flush(); \Modules\Crm\Services\ClientAccess::flush();
    $f = compact('mgr', 'mate', 'emp', 'out', 'c', 'con'); }
  DB::query('DELETE FROM meeting_google'); DB::query('DELETE FROM meeting_google_events');
  return [$f, $g]; }

function mg_post(string $path, array $post = []): Core\Response { unset($_SESSION['_flash_next']); return http('POST', $path, $post); }
function mg_toast(): string { return (string) ($_SESSION['_flash_next']['toast']['msg'] ?? ''); }
function mg_loc(Core\Response $r): string { return (string) ($r->headers()['Location'] ?? ''); }
/** Go through connect and callback like a browser. */
function mg_connect(MgFake $g, int $uid, string $email): Core\Response {
  act_as($uid); $g->email = $email;
  parse_str((string) parse_url(mg_loc(http('GET', '/meetings/google/connect?to=/account')), PHP_URL_QUERY), $q);
  $code = 'code'.bin2hex(random_bytes(4)); $g->codes[$code] = $q['code_challenge'];
  unset($_SESSION['_flash_next']);
  return http('GET', '/meetings/google/callback?state='.rawurlencode($q['state']).'&code='.$code); }
function mg_new(array $f, array $extra = []): int {
  mg_post('/meetings/new', $extra + ['title' => 'Calendar sync '.bin2hex(random_bytes(3)), 'occurred_at' => date('Y-m-d\TH:i', strtotime('+2 days 10:00')), 'duration_min' => 45, 'client_id' => $f['c'], 'users' => [$f['mate'], $f['emp']], 'contacts' => [$f['con']]]);
  assert_eq([], $_SESSION['_flash_next']['errors'] ?? [], 'form accepted');
  return (int) DB::value("SELECT MAX(id) FROM client_activities WHERE type='meeting'"); }
function mg_count(int $uid, string $like): int { return (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND title LIKE ?', [$uid, $like]); }

return [
  'not set up: friendly note for members, setup link for the Super Admin, secret stored encrypted, everything else works' => function () {
    [$f] = mg_fx(); Settings::setMany(['meetings.google_client_id' => '', 'meetings.google_client_secret' => '']);
    act_as($f['emp']); $b = (string) http('GET', '/account')->body();
    assert_true(str_contains($b, 'id="google-calendar"') && str_contains($b, 'has not switched it on yet') && !str_contains($b, '/meetings/google/connect'), 'member note');
    assert_true(str_ends_with(mg_loc(http('GET', '/meetings/google/connect?to=/account')), '/account'), 'connect goes back');
    act_as($GLOBALS['ADMIN_ID']); assert_true(str_contains((string) http('GET', '/account')->body(), '/admin/settings/meetings#google-setup'), 'admin link');
    $s = (string) http('GET', '/admin/settings/meetings')->body();
    assert_true(str_contains($s, Google::redirectUri()) && str_contains($s, 'Google client ID') && str_contains($s, 'calendar-json.googleapis.com'), 'setup help with the redirect URL');
    act_as($f['mgr']); $id = mg_new($f, ['join_url' => 'https://zoom.us/j/123456?pwd=a']); $a = Schedule::find($id);
    assert_eq('https://zoom.us/j/123456?pwd=a', $a['join_url']); assert_eq(null, $a['google_state'], 'nothing queued');
    Settings::setMany(['meetings.google_client_secret' => 'shh-secret']);
    assert_true(!str_contains((string) DB::value("SELECT value FROM settings WHERE `key`='meetings.google_client_secret'"), 'shh-secret'), 'secret encrypted at rest'); },

  'meeting link: only full http(s) addresses' => function () {
    [$f] = mg_fx(); act_as($f['mgr']);
    foreach (['javascript:alert(1)', 'data:text/html,x', 'meet.google.com/abc', 'https://user:pw@evil.example/', "https://a.example/\"onx=1", 'ftp://a.example/x'] as $bad) {
      assert_eq(null, GoogleCalendar::link($bad), $bad);
      mg_post('/meetings/new', ['title' => 'Bad link', 'occurred_at' => date('Y-m-d\TH:i', time() + 86400), 'join_url' => $bad]);
      assert_true(isset($_SESSION['_flash_next']['errors']['join_url']), 'refused: '.$bad); }
    foreach (['https://meet.google.com/abc-defg-hij' => 'Google Meet', 'https://us02web.zoom.us/j/1' => 'Zoom', 'https://teams.microsoft.com/l/x' => 'Microsoft Teams', 'http://call.example.org/room' => 'call.example.org', 'https://notzoom.us/j' => 'notzoom.us'] as $u => $n) { assert_eq($u, GoogleCalendar::link($u)); assert_eq($n, GoogleCalendar::service($u)); } },

  'connect: consent URL, state and PKCE checked, tokens encrypted, refresh when expired, disconnect revokes and deletes' => function () {
    [$f, $g] = mg_fx(); act_as($f['emp']);
    $u = mg_loc(http('GET', '/meetings/google/connect?to=https://evil.example/')); parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
    assert_true(str_starts_with($u, Google::AUTH.'?'), 'Google consent page');
    assert_eq(['code', 'offline', 'consent', 'S256', 'openid email '.Google::SCOPE, Google::redirectUri()], [$q['response_type'], $q['access_type'], $q['prompt'], $q['code_challenge_method'], $q['scope'], $q['redirect_uri']]);
    assert_true(!str_contains($u, 'gmail') && !str_contains($u, 'shh-secret'), 'no mailbox scope, no secret');
    $r = http('GET', '/meetings/google/callback?state=wrong&code=x'); assert_true(str_ends_with(mg_loc($r), '/meetings/my'), 'foreign return address ignored'); assert_true(str_contains(mg_toast(), 'expired')); assert_eq([], $g->calls, 'no request with a wrong state');
    http('GET', '/meetings/google/callback?state='.$q['state'].'&code=x'); assert_eq([], $g->calls, 'a state works once');
    $r = mg_connect($g, $f['emp'], 'elif@gcal.test'); assert_true(str_ends_with(mg_loc($r), '/account')); assert_true(str_contains(mg_toast(), 'connected as elif@gcal.test'), mg_toast());
    $row = Google::row($f['emp']);
    assert_eq('elif@gcal.test', $row['email']); assert_true(!str_contains($row['refresh_enc'].$row['access_enc'], '1//') && !str_contains($row['access_enc'], 'ya29'), 'tokens encrypted'); assert_true(!array_key_exists('refresh_enc', Google::status($f['emp'])), 'status without tokens');
    $page = (string) http('GET', '/account')->body(); assert_true(str_contains($page, 'elif@gcal.test') && str_contains($page, 'Disconnect') && !str_contains($page, 'ya29') && !str_contains($page, '1//'), 'connected card without tokens');
    DB::update('meeting_google', ['access_until' => date('Y-m-d H:i:s', time() - 10)], 'user_id=?', [$f['emp']]); $n = count($g->on('POST', '/token'));
    Google::api($f['emp'], 'GET', '/calendars/primary/events'); Google::api($f['emp'], 'GET', '/calendars/primary/events'); assert_eq($n + 1, count($g->on('POST', '/token')), 'refreshed once, then reused');
    $g->access = []; Google::api($f['emp'], 'GET', '/calendars/primary/events'); assert_eq($n + 2, count($g->on('POST', '/token')), 'a rejected access token is refreshed and the call repeated');
    mg_post('/meetings/google/disconnect'); assert_eq(null, Google::row($f['emp'])); assert_eq([], $g->refresh, 'revoked at Google'); assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM meeting_google_events WHERE user_id=?', [$f['emp']]));
    $g->scope = 'openid email'; mg_connect($g, $f['emp'], 'elif@gcal.test'); assert_eq(null, Google::row($f['emp']), 'calendar permission not ticked: not connected'); assert_true(str_contains(mg_toast(), 'tick the calendar'));
    act_as($f['emp']); parse_str((string) parse_url(mg_loc(http('GET', '/meetings/google/connect')), PHP_URL_QUERY), $q); http('GET', '/meetings/google/callback?state='.$q['state'].'&error=access_denied'); assert_true(str_contains(mg_toast(), 'not connected')); },

  'schedule: event with Meet link, team invited, client only when chosen; update, manual link, cancel, restore' => function () {
    [$f, $g] = mg_fx(); mg_connect($g, $f['mgr'], 'gina@gcal.test');
    $id = mg_new($f, ['google' => 1, 'invite_team' => 1, 'body' => 'Agenda text']); $a = Schedule::find($id); $c = $g->on('POST', '/events')[0]; $b = json_decode($c[3], true);
    assert_eq(['ok', 1], [$a['google_state'], (int) $a['join_auto']], (string) $a['google_error']); assert_true(str_starts_with($a['join_url'], 'https://meet.google.com/'), 'Meet link saved');
    assert_eq(['1', 'all'], [$c[2]['conferenceDataVersion'], $c[2]['sendUpdates']]); assert_eq('hangoutsMeet', $b['conferenceData']['createRequest']['conferenceSolutionKey']['type']); assert_true((bool) preg_match('/^[a-v0-9]{5,1024}$/', $b['id']), 'event id alphabet');
    assert_eq(['elif@gcal.test', 'marc@gcal.test'], array_column($b['attendees'], 'email'), 'team only, never the client contact or the organiser');
    assert_eq(['UTC', 'Agenda text'], [$b['start']['timeZone'], $b['description']]); assert_eq(strtotime($a['occurred_at']), strtotime($b['start']['dateTime'])); assert_eq(45 * 60, strtotime($b['end']['dateTime']) - strtotime($b['start']['dateTime']));
    $eid = $a['google_event_id']; $ev = &$g->cal['gina@gcal.test'][$eid]; $ev['attendees'][0]['responseStatus'] = 'accepted'; $ev['attendees'][] = ['email' => 'added.in@google.example'];
    $save = ['title' => $a['title'], 'occurred_at' => date('Y-m-d\TH:i', strtotime($a['occurred_at'])), 'duration_min' => 45, 'client_id' => $f['c'], 'users' => [$f['emp']], 'contacts' => [$f['con']], 'google' => 1, 'invite_team' => 1, 'invite_contacts' => 1, 'body' => 'Agenda text'];
    mg_post('/meetings/event/'.$id, $save); $p = $g->on('PATCH', $eid); assert_eq(1, count($p)); $g1 = array_column($ev['attendees'], 'responseStatus', 'email'); $mails = array_column($ev['attendees'], 'email');
    assert_true(in_array('added.in@google.example', $mails, true) && in_array('cara.c@calclient.example', $mails, true) && !in_array('marc@gcal.test', $mails, true), 'guest from Google kept, client added when chosen, removed member dropped'); assert_eq('accepted', $g1['elif@gcal.test'] ?? '', 'answer kept');
    mg_post('/meetings/event/'.$id, $save); assert_eq(1, count($g->on('PATCH', $eid)), 'nothing changed: no update, no e-mails'); assert_true(str_starts_with((string) Schedule::find($id)['join_url'], 'https://meet.google.com/'), 'Meet link stays');
    mg_post('/meetings/event/'.$id, ['occurred_at' => date('Y-m-d\TH:i', strtotime('+3 days 12:00'))] + $save); assert_eq(strtotime('+3 days 12:00'), strtotime($ev['start']['dateTime']), 'rescheduled');
    mg_post('/meetings/event/'.$id, ['join_url' => 'https://zoom.us/j/9'] + $save); assert_true(!isset($ev['conferenceData']) && $ev['location'] === 'https://zoom.us/j/9', 'own link replaces Meet'); assert_eq(['https://zoom.us/j/9', 0], [Schedule::find($id)['join_url'], (int) Schedule::find($id)['join_auto']]);
    mg_post('/meetings/event/'.$id.'/cancel'); assert_eq('cancelled', $ev['status']); assert_eq('all', $g->on('DELETE', $eid)[0][2]['sendUpdates']); assert_eq(null, Schedule::find($id)['google_event_id']);
    mg_post('/meetings/event/'.$id.'/cancel'); $a = Schedule::find($id); assert_true($a['google_event_id'] && $a['google_event_id'] !== $eid && $a['google_state'] === 'ok', 'restored as a new event');
    $id2 = mg_new($f, ['google' => 1]); assert_eq('none', $g->on('POST', '/events')[2][2]['sendUpdates'], 'no invitations ticked: Google sends nothing'); assert_eq([], json_decode($g->on('POST', '/events')[2][3], true)['attendees']);
    unset($g->cal['gina@gcal.test'][Schedule::find($id2)['google_event_id']]); mg_post('/meetings/event/'.$id2.'/google'); assert_eq('ok', Schedule::find($id2)['google_state'], 'deleted in Google: made again');
    DB::delete('client_activities', 'id=?', [$id2]); $last = DB::value('SELECT google_event_id FROM meeting_plans WHERE activity_id=?', [$id2]); GoogleCalendar::run(); assert_eq('cancelled', $g->cal['gina@gcal.test'][$last]['status'], 'log entry deleted: event removed'); assert_eq(null, DB::value('SELECT activity_id FROM meeting_plans WHERE activity_id=?', [$id2])); },

  'Google problems never lose the meeting: down, rate limit, lost answer, Meet link pending, revoked access' => function () {
    [$f, $g] = mg_fx(); mg_connect($g, $f['mgr'], 'gina@gcal.test'); $errs = (int) DB::value('SELECT COUNT(*) FROM error_logs');
    foreach ([[0], [503, ['error' => ['code' => 503]]], [429, null], [403, ['error' => ['code' => 403, 'errors' => [['reason' => 'userRateLimitExceeded']]]]]] as $x) {
      $g->fail = $x; $id = mg_new($f, ['google' => 1]); $a = Schedule::find($id);
      assert_eq('error', $a['google_state']); assert_true($a['google_next_at'] > date('Y-m-d H:i:s'), 'tried again later'); assert_true(str_contains(mg_toast(), 'Saved in Niyanta, but not in Google Calendar'), mg_toast()); }
    $page = (string) http('GET', '/meetings/event/'.$id)->body(); assert_true(str_contains($page, 'Try again') && str_contains($page, 'Not in Google Calendar yet'), 'Try again on the page');
    $g->fail = null; mg_post('/meetings/event/'.$id.'/google'); assert_eq('ok', Schedule::find($id)['google_state']);
    DB::query("UPDATE meeting_plans SET google_next_at=? WHERE google_state='error'", [date('Y-m-d H:i:s', time() - 5)]); GoogleCalendar::run(); assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM meeting_plans WHERE google_state='error'"), 'the scheduled job sends the rest'); assert_true(mg_count($f['mgr'], 'Google Calendar updated:%') === 3, 'organiser told');
    $n = count($g->cal['gina@gcal.test']); $g->loseAnswer = true; $id = mg_new($f, ['google' => 1]); assert_eq('error', Schedule::find($id)['google_state']); GoogleCalendar::push($id); assert_eq('ok', Schedule::find($id)['google_state']); assert_eq($n + 1, count($g->cal['gina@gcal.test']), 'a lost answer makes no second event');
    $g->pending = true; $id = mg_new($f, ['google' => 1]); $a = Schedule::find($id); assert_eq(['wait', null], [$a['google_state'], $a['join_url']]); $ev = &$g->cal['gina@gcal.test'][$a['google_event_id']]; $ev['hangoutLink'] = 'https://meet.google.com/late-link-abc'; GoogleCalendar::push($id); assert_eq(['ok', 'https://meet.google.com/late-link-abc'], [Schedule::find($id)['google_state'], Schedule::find($id)['join_url']]); $g->pending = false;
    $g->refresh = []; $g->access = []; $id = mg_new($f, ['google' => 1]); $a = Schedule::find($id); assert_eq(['error', null], [$a['google_state'], $a['google_next_at']], 'no automatic retry without a connection'); assert_eq('reconnect', Google::status($f['mgr'])['state']);
    GoogleCalendar::run(); GoogleCalendar::run(); try { Google::api($f['mgr'], 'GET', '/x'); } catch (GoogleError) { }
    assert_eq(1, mg_count($f['mgr'], 'Google Calendar needs to be connected again'), 'told once'); assert_eq($errs, (int) DB::value('SELECT COUNT(*) FROM error_logs'), 'nothing in the error log');
    assert_true(str_contains((string) http('GET', '/meetings/event/'.$id)->body(), 'Connect again'), 'reconnect offered');
    mg_connect($g, $f['mgr'], 'gina@gcal.test'); GoogleCalendar::run(); assert_eq('ok', Schedule::find($id)['google_state'], 'sent after reconnecting');
    Settings::setMany(['meetings.google_client_secret' => 'wrong']); DB::update('meeting_google', ['access_until' => null], 'user_id=?', [$f['mgr']]); $id = mg_new($f, ['google' => 1]); assert_true(str_contains((string) Schedule::find($id)['google_error'], 'Super Admin')); assert_eq('ok', Google::status($f['mgr'])['state'], 'a wrong company secret does not end connections'); },

  'own Google events: only for that member, no duplicates of Niyanta meetings, all-day and declined skipped, 304 and answers' => function () {
    [$f, $g] = mg_fx(); mg_connect($g, $f['mgr'], 'gina@gcal.test'); $id = mg_new($f, ['google' => 1, 'invite_team' => 1, 'title' => 'Shared sync']); $a = Schedule::find($id);
    $t = static fn (string $w, int $m = 0) => ['dateTime' => date('c', strtotime($w) + $m * 60)]; $cal = &$g->cal['gina@gcal.test'];
    $cal['dentist'] = ['id' => 'dentist', 'status' => 'confirmed', 'summary' => 'Dentist secret', 'start' => $t('+1 day 09:00'), 'end' => $t('+1 day 09:00', 30), 'htmlLink' => 'https://www.google.com/calendar/event?eid=d', 'location' => 'https://us02web.zoom.us/j/77'];
    $cal['allday'] = ['id' => 'allday', 'status' => 'confirmed', 'summary' => 'Birthday all day', 'start' => ['date' => date('Y-m-d', strtotime('+1 day'))], 'end' => ['date' => date('Y-m-d', strtotime('+2 days'))]];
    $cal['nope'] = ['id' => 'nope', 'status' => 'confirmed', 'summary' => 'Declined thing', 'start' => $t('+1 day 11:00'), 'end' => $t('+1 day 12:00'), 'attendees' => [['email' => 'gina@gcal.test', 'self' => true, 'responseStatus' => 'declined']]];
    $cal[$a['google_event_id']]['attendees'][0]['responseStatus'] = 'tentative';
    mg_post('/meetings/google/refresh'); assert_true(str_contains(mg_toast(), 'up to date'), mg_toast());
    assert_eq('maybe', array_column(Schedule::attendees($id), 'response', 'name')['Elif Gcal'], 'answer given in Google shows');
    assert_true(!str_contains((string) DB::value("SELECT data_enc FROM meeting_google_events WHERE event_id='dentist'"), 'Dentist'), 'details encrypted');
    assert_eq(['Dentist secret', 'Shared sync'], array_values(array_intersect(array_column(Upcoming::mine(DB::first('SELECT * FROM users WHERE id=?', [$f['mgr']]), 50), 'title'), ['Dentist secret', 'Shared sync', 'Birthday all day', 'Declined thing'])), 'own list: once each, in order');
    Upcoming::forgetAssets(); $b = (string) http('GET', '/meetings?tab=upcoming')->body(); assert_true(str_contains($b, 'Dentist secret') && str_contains($b, 'https://us02web.zoom.us/j/77') && substr_count($b, '>Shared sync<') === 1, 'shown to the owner');
    foreach ([$f['mate'], $GLOBALS['ADMIN_ID']] as $o) { act_as($o); foreach (['/', '/meetings?tab=upcoming', '/meetings/event/'.$id] as $u) { Upcoming::forgetAssets(); assert_true(!str_contains((string) http('GET', $u)->body(), 'Dentist'), 'never shown to others: '.$u); } }
    assert_eq('unchanged', GoogleCalendar::sync(Google::row($f['mgr'])), 'unchanged calendar: 304');
    act_as($f['mgr']); $g->fail = [503, null]; mg_post('/meetings/google/refresh'); assert_true(Google::row($f['mgr'])['backoff_until'] > date('Y-m-d H:i:s'), 'waits after a failure'); $g->fail = null;
    $reads = static fn (): int => count(array_filter($g->calls, static fn ($c) => $c[0] === 'GET' && isset($c[2]['timeMin']))); $n = $reads();
    GoogleCalendar::run(); assert_eq($n, $reads(), 'the job respects the wait');
    DB::update('meeting_google', ['backoff_until' => date('Y-m-d H:i:s', time() - 5), 'last_sync_at' => date('Y-m-d H:i:s', time() - 1000)], 'user_id=?', [$f['mgr']]); GoogleCalendar::run(); assert_eq($n + 1, $reads(), 'and reads again when it is over'); },

  'logged in as a member: their own Google events and account are not shown, connect, refresh and disconnect are refused' => function () {
    [$f, $g] = mg_fx(); mg_connect($g, $f['emp'], 'elif.private@gcal.test'); $t = static fn (int $h) => ['dateTime' => date('c', time() + $h * 3600)];
    $g->cal['elif.private@gcal.test']['x'] = ['id' => 'x', 'status' => 'confirmed', 'summary' => 'Private yoga', 'start' => $t(2), 'end' => $t(3)]; mg_post('/meetings/google/refresh');
    act_as($f['mgr']); $id = mg_new($f, ['title' => 'Visible sync', 'users' => [$f['emp']]]);
    $pages = static function (): string { $b = ''; foreach (['/', '/meetings/my', '/account'] as $p) { Upcoming::forgetAssets(); $b .= http('GET', $p)->body(); } return $b; };
    act_as($f['emp']); $b = $pages(); assert_true(substr_count($b, 'Private yoga') >= 2 && str_contains($b, 'elif.private@gcal.test'), 'the member sees them');
    $sa = (int) $GLOBALS['ADMIN_ID']; act_as($sa); http('POST', '/login-as/'.$f['emp']); $_SESSION['_csrf'] = 'test-token'; Core\Auth::forget(); Core\Gate::flush(); assert_true(Core\Auth::id() === $f['emp'] && Core\Auth::impersonator()['id'] === $sa, 'logged in as the member');
    $b = $pages(); assert_true(str_contains($b, 'Visible sync'), 'Niyanta meetings show'); assert_true(!str_contains($b, 'Private yoga') && !str_contains($b, 'elif.private@gcal.test') && !str_contains($b, '/meetings/google/') && str_contains($b, 'Google Calendar is private'), 'nothing of the Google account');
    $n = count($g->calls); foreach ([['GET', '/meetings/google/connect'], ['GET', '/meetings/google/callback?state=a&code=b'], ['POST', '/meetings/google/refresh'], ['POST', '/meetings/google/disconnect']] as [$m, $p]) { assert_eq(403, http($m, $p)->status(), $p); }
    foreach (['connections', 'connections/fathom', 'connection/1/delete'] as $p) { assert_true(Core\Auth::ownOnly('POST', '/meetings/'.$p), 'note-taker accounts: '.$p); } assert_true(!Core\Auth::ownOnly('POST', '/meetings/new'));
    assert_eq($n, count($g->calls), 'Google is not asked'); assert_eq('ok', Google::status($f['emp'])['state'], 'still connected');
    http('POST', '/login-as/end'); Core\Auth::forget(); assert_eq($sa, Core\Auth::id()); },

  'project managers: planned meetings of the team are listed, but not on their own dashboard, and the private Google events of the team never show' => function () {
    [$f, $g] = mg_fx(); mg_connect($g, $f['mate'], 'marc.private@gcal.test'); $t = static fn (int $h) => ['dateTime' => date('c', time() + $h * 3600)];
    $g->cal['marc.private@gcal.test']['x'] = ['id' => 'x', 'status' => 'confirmed', 'summary' => 'Private choir', 'start' => $t(2), 'end' => $t(3)]; mg_post('/meetings/google/refresh');
    $id = mg_new($f, ['title' => 'Team planning Marc', 'occurred_at' => date('Y-m-d\TH:i', time() + 3600), 'client_id' => '', 'users' => [$f['emp']]]); $b = (string) http('GET', '/')->body(); assert_true(str_contains($b, 'Private choir') && str_contains($b, 'Team planning Marc'), 'the member sees both');
    DB::update('users', ['manager_id' => $f['out']], 'id=?', [$f['mate']]); \Modules\Meetings\Services\MeetingAccess::flush(); act_as($f['out']); Upcoming::forgetAssets();
    $b = (string) http('GET', '/meetings?tab=upcoming')->body(); assert_true(str_contains($b, 'Team planning Marc') && !str_contains($b, 'Private choir'), 'team list'); assert_eq(200, http('GET', '/meetings/event/'.$id)->status());
    Upcoming::forgetAssets(); $b = (string) http('GET', '/')->body(); assert_true(!str_contains($b, 'Team planning Marc') && !str_contains($b, 'Private choir'), 'own dashboard: own meetings only');
    DB::update('users', ['manager_id' => null], 'id=?', [$f['mate']]); \Modules\Meetings\Services\MeetingAccess::flush(); },

  'invitations: shown to the invited, answers, organiser told about a no, limited page for people without Meetings access' => function () {
    [$f, $g] = mg_fx(); act_as($f['mgr']); $id = mg_new($f, ['title' => 'Invite check', 'join_url' => 'https://meet.google.com/aaa-bbbb-ccc', 'occurred_at' => date('Y-m-d\TH:i', time() + 300)]);
    assert_true(str_contains((string) DB::value("SELECT body FROM notifications WHERE user_id=? AND title='Meeting invite: Invite check'", [$f['emp']]), 'you are invited by Gina Gcal'), 'notification says who invited');
    act_as($f['emp']); assert_eq(403, http('GET', '/meetings')->status()); Upcoming::forgetAssets(); $b = (string) http('GET', '/meetings/my')->body();
    assert_true(str_contains($b, 'Invite check') && str_contains($b, 'You are invited by Gina Gcal') && str_contains($b, 'href="https://meet.google.com/aaa-bbbb-ccc" target="_blank" rel="noopener noreferrer"') && str_contains($b, 'mp-join live'), 'My meetings with Join, highlighted before the start');
    Upcoming::forgetAssets(); $b = (string) http('GET', '/')->body(); assert_true(str_contains($b, 'mp-hero') && str_contains($b, 'Invite check') && str_contains($b, '/meetings/event/'.$id.'/respond'), 'dashboard card for an employee'); assert_true((bool) preg_match('#<div class="stack"><div class="dw" style="order:1">#', $b) && !str_contains($b, 'mp-hero spotlight'), 'first on the right, light card');
    $b = (string) http('GET', '/meetings/event/'.$id)->body(); assert_true(str_contains($b, 'Gina Gcal invited you') && str_contains($b, 'Join') && !str_contains($b, 'href="/clients/'.$f['c'].'"') && !str_contains($b, '/clients/'.$f['c'].'#journey') && !str_contains($b, 'data-modal="mt-edit"'), 'meeting page without links the member cannot open');
    mg_post('/meetings/event/'.$id.'/respond', ['response' => 'yes']); assert_eq('yes', array_column(Schedule::attendees($id), 'response', 'name')['Elif Gcal']); assert_eq(0, mg_count($f['mgr'], "Elif Gcal can't join%"));
    mg_post('/meetings/event/'.$id.'/respond', ['response' => 'no']); mg_post('/meetings/event/'.$id.'/respond', ['response' => 'no']); assert_eq(1, mg_count($f['mgr'], "Elif Gcal can't join: Invite check"), 'organiser told once');
    assert_eq(404, mg_post('/meetings/event/'.$id.'/respond', ['response' => 'perhaps'])->status());
    act_as($f['out']); assert_eq(404, http('GET', '/meetings/event/'.$id)->status()); assert_eq(404, mg_post('/meetings/event/'.$id.'/respond', ['response' => 'yes'])->status(), 'only invited people answer');
    act_as($f['mgr']); assert_true(str_contains((string) http('GET', '/meetings/event/'.$id)->body(), "Can&#039;t join") || str_contains((string) http('GET', '/meetings/event/'.$id)->body(), "Can't join"), 'organiser sees it');
    mg_post('/meetings/event/'.$id, ['title' => 'Invite check', 'occurred_at' => date('Y-m-d\TH:i', time() + 86400), 'client_id' => $f['c'], 'users' => [$f['emp']], 'join_url' => 'https://meet.google.com/aaa-bbbb-ccc']); assert_eq(null, array_column(Schedule::attendees($id), 'response', 'name')['Elif Gcal'], 'a new time asks again'); },

  'internal meetings: no client needed, only organiser, invited and meetings managers see them' => function () {
    [$f, $g] = mg_fx(); act_as($f['mgr']); $id = mg_new($f, ['title' => 'Internal secret sync', 'client_id' => '', 'contacts' => [$f['con']], 'users' => [$f['emp']]]); $a = Schedule::find($id);
    assert_eq([null, null], [$a['client_id'], $a['project_id']]); assert_eq(['Elif Gcal'], array_column(Schedule::attendees($id), 'name'), 'no client contacts without a client');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='meetings.schedule.create' AND entity_type='meeting_log' AND entity_id=?", [$id]));
    foreach ([$f['mgr'], $f['emp'], $GLOBALS['ADMIN_ID']] as $u) { act_as($u); assert_true(str_contains((string) http('GET', '/meetings/event/'.$id)->body(), 'Internal secret sync'), 'may open: '.$u); }
    foreach ([$f['mate'], $f['out']] as $u) { act_as($u); assert_eq(404, http('GET', '/meetings/event/'.$id)->status()); foreach (['/', '/meetings?tab=upcoming', '/meetings?tab=log', '/search?q=secret+sync'] as $p) { Upcoming::forgetAssets(); assert_true(!str_contains((string) http('GET', $p)->body(), 'Internal secret sync'), 'hidden from '.$u.' on '.$p); } }
    act_as($f['mgr']); assert_true(!str_contains((string) http('GET', '/clients/'.$f['c'])->body(), 'Internal secret sync'), 'not on the client page');
    $pid = DB::insert('projects', ['name' => 'Gcal Handbook', 'client_id' => null, 'status' => 'active', 'manager_id' => $f['mate'], 'created_by' => $f['mate'], 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    assert_eq(null, Schedule::match(null, $pid, $a['occurred_at']), 'notes of an internal project never land on an internal meeting');
    mg_post('/meetings/event/'.$id.'/notes', ['mt_text' => "Gina Gcal: we agreed on the internal roadmap for spring.\nElif Gcal: I will write it down."]); $tid = (int) Schedule::find($id)['transcript_id']; assert_true($tid > 0, 'notes on an internal meeting: '.mg_toast());
    $b = http('GET', '/meetings/'.$tid); assert_eq(200, $b->status()); assert_true(!str_contains((string) $b->body(), '/projects/0'), 'no link to a missing project'); foreach ([$f['mate'], $f['emp']] as $u) { act_as($u); assert_true(http('GET', '/meetings/'.$tid)->status() !== 200, 'transcript stays with its owner'); }
    act_as($f['mgr']); assert_true(str_contains((string) http('GET', '/meetings/event/'.$id)->body(), '/meetings/'.$tid), 'the organiser gets to the notes');
    mg_post('/meetings/event/'.$id.'/cancel', ['note' => 'moved']); assert_eq('cancelled', Schedule::find($id)['meeting_status'], 'the organiser manages it');
    /* a member with meetings.use but no client rights */
    $rid = DB::insert('roles', ['name' => 'Planner', 'slug' => 'planner-gcal']); DB::insert('role_permissions', ['role_id' => $rid, 'permission' => 'meetings.use']);
    $pl = DB::insert('users', ['role_id' => $rid, 'name' => 'Pia Planner', 'email' => 'pia@gcal.test', 'password_hash' => 'x', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')]); act_as($pl);
    $b = (string) http('GET', '/meetings?tab=upcoming')->body(); assert_true(str_contains($b, 'id="mt-new"') && !str_contains($b, 'Calendar Client Co') && str_contains($b, 'Internal meeting: only you, the people'), 'plans internal meetings without seeing clients');
    mg_post('/meetings/new', ['title' => 'Planner standup', 'occurred_at' => date('Y-m-d\TH:i', time() + 7200), 'users' => [$f['emp']]]); assert_eq('Planner standup', DB::value('SELECT title FROM client_activities WHERE user_id=?', [$pl]));
    mg_post('/meetings/new', ['title' => 'Not allowed', 'occurred_at' => date('Y-m-d\TH:i', time() + 7200), 'client_id' => $f['c']]); assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM client_activities WHERE title='Not allowed'"), 'no client meeting without client rights'); },

  'reminder shortly before the start: once, not for people who said no, again after a reschedule; other callers may leave the new keys out' => function () {
    [$f] = mg_fx(); act_as($f['mgr']); $u = DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$f['mgr']]);
    $id = Schedule::create(Schedule::fields(['title' => 'Remind me', 'occurred_at' => date('Y-m-d H:i', time() + 600)]) + ['client_id' => $f['c'], 'project_id' => null, 'users' => [$f['mate'], $f['emp']], 'contacts' => []], $u);
    DB::update('meeting_attendees', ['response' => 'no'], 'activity_id=? AND user_id=?', [$id, $f['emp']]);
    Schedule::remind(); Schedule::remind();
    assert_eq([1, 1, 0], [mg_count($f['mgr'], 'Starting soon: Remind me'), mg_count($f['mate'], 'Starting soon: Remind me'), mg_count($f['emp'], 'Starting soon: Remind me')]);
    DB::update('client_activities', ['occurred_at' => date('Y-m-d H:i:s', time() + 840)], 'id=?', [$id]); Schedule::remind(); assert_eq(2, mg_count($f['mate'], 'Starting soon: Remind me'));
    Google::$transport = null; Settings::setMany(['meetings.google_client_id' => '', 'meetings.google_client_secret' => '']); },
];
