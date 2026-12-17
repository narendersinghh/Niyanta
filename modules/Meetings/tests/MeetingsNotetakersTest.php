<?php
/** Meeting note-takers: Fathom and tl;dv mapping and sync with fake transports (pagination, dedupe by external id, back-off on 429 / 5xx / bad keys), several accounts per person, Connections routes and the admin overview. No network. */
use Core\{DB, Features, Settings};
use Modules\Meetings\Services\{Fathom, Notetakers, Tldv};

function nt_fx(): array {
  static $f = null;
  Features::set('feature:meetings', true);
  unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
  DB::query('DELETE FROM ai_models'); Settings::setMany(['ai.enabled' => '0', 'meetings.auto_create' => '1']);
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $mgr = make_user('manager', 'nora@ntunit.test', ['name' => 'Nora Ntunit']);
  $other = make_user('manager', 'omar@ntunit.test', ['name' => 'Omar Ntunit']);
  $c = DB::insert('clients', ['name' => 'Lena', 'company' => 'Lumora Gardens', 'email' => 'lena@lumora.example', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('client_contacts', ['client_id' => $c, 'name' => 'Lena Lumora', 'email' => 'lena@lumora.example']);
  DB::insert('client_managers', ['client_id' => $c, 'user_id' => $mgr]);
  $p = DB::insert('projects', ['name' => 'Lumora Webshop', 'client_id' => $c, 'status' => 'active', 'manager_id' => $mgr, 'created_by' => $mgr, 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('project_members', ['project_id' => $p, 'user_id' => $mgr]);
  \Modules\Projects\Services\ProjectAccess::flush(); \Modules\Crm\Services\ClientAccess::flush();
  return $f = compact('mgr', 'other', 'c', 'p'); }

function nt_iso(string $rel): string { return gmdate('Y-m-d\TH:i:s\Z', strtotime($rel)); }
function nt_fathom_meeting(string $id, string $title, string $start, array $extra = []): array {
  return $extra + ['title' => $title, 'meeting_title' => 'Calendar: '.$title, 'recording_id' => $id, 'url' => 'https://fathom.video/calls/'.$id, 'share_url' => 'https://fathom.video/share/'.$id, 'created_at' => $start,
    'recording_start_time' => $start, 'recording_end_time' => gmdate('Y-m-d\TH:i:s\Z', strtotime($start) + 1800), 'calendar_invitees' => [['name' => 'Lena Lumora', 'email' => 'lena@lumora.example']], 'recorded_by' => ['name' => 'Nora Ntunit', 'email' => 'nora@ntunit.test'],
    'transcript' => [['speaker' => ['display_name' => 'Lena Lumora'], 'text' => 'The checkout needs a gift wrap option.', 'timestamp' => '00:00:05'], ['speaker' => ['display_name' => 'Lena Lumora'], 'text' => 'And PayPal.', 'timestamp' => '00:00:09'], ['speaker' => ['display_name' => 'Nora Ntunit'], 'text' => 'We will add both to the next sprint.', 'timestamp' => '00:00:15']],
    'default_summary' => ['template_name' => 'General', 'markdown_formatted' => '## Summary'."\n".'Checkout changes agreed.'], 'action_items' => [['description' => 'Add gift wrap to checkout', 'assignee' => ['name' => 'Nora Ntunit', 'email' => 'nora@ntunit.test']], ['description' => 'Enable PayPal']]]; }

return [
  'Fathom: a meeting maps to title, time, duration, people, merged transcript, summary and action items; missing fields are tolerated' => function () {
    $d = Fathom::toDoc(nt_fathom_meeting('REC42', 'Lumora Webshop checkout review', '2026-11-20T10:00:00Z'));
    assert_eq('Lumora Webshop checkout review', $d['title']); assert_eq('2026-11-20 10:00:00', $d['meeting_at']); assert_eq(30, $d['duration_min']);
    assert_eq('fathom:REC42', $d['external_id']); assert_eq('fathom', $d['tool']);
    assert_eq("Lena Lumora: The checkout needs a gift wrap option. And PayPal.\nNora Ntunit: We will add both to the next sprint.", $d['text'], 'speakers merged');
    assert_true(str_contains((string) $d['summary'], 'Checkout changes agreed.') && str_contains((string) $d['summary'], "Action items:\n- Add gift wrap to checkout (Nora Ntunit)\n- Enable PayPal"), 'summary + action items');
    $emails = array_column($d['participants'], 'email');
    assert_true(in_array('lena@lumora.example', $emails, true) && in_array('nora@ntunit.test', $emails, true), 'invitees and recorder');
    $e = Fathom::toDoc(['meeting_title' => 'Only a calendar title', 'id' => 7, 'transcript' => 'not a list', 'default_summary' => 'Plain summary']);
    assert_eq('Only a calendar title', $e['title']); assert_eq('fathom:7', $e['external_id']); assert_eq('', $e['text']); assert_eq('Plain summary', $e['summary']); assert_eq(null, $e['meeting_at']); assert_eq(null, $e['duration_min']);
    $z = Fathom::toDoc([]);
    assert_eq('Fathom meeting', $z['title']); assert_eq(null, $z['external_id']); },

  'Fathom sync with a fake transport: X-Api-Key, created_after and includes, cursor pagination, auto log, dedupe on the next run' => function () {
    $f = nt_fx(); $calls = [];
    Fathom::$transport = static function (string $url, array $h, ?array $body) use (&$calls): array {
      $calls[] = $url;
      assert_true($h === ['X-Api-Key: fathom-key-1234567890abcd'] && $body === null, 'GET with the key header');
      parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
      assert_true(str_starts_with($url, Fathom::URL.'/meetings') && ($q['include_transcript'] ?? '') === 'true' && ($q['include_summary'] ?? '') === 'true' && ($q['include_action_items'] ?? '') === 'true' && !empty($q['created_after']), 'query: '.$url);
      if (empty($q['cursor'])) { return ['code' => 200, 'json' => ['limit' => 1, 'next_cursor' => 'page2', 'items' => [nt_fathom_meeting('RECB', 'Lumora Webshop checkout review', nt_iso('-2 hours'))]], 'raw' => '']; }
      assert_eq('page2', $q['cursor'], 'second page asks for the cursor');
      return ['code' => 200, 'json' => ['limit' => 1, 'next_cursor' => null, 'items' => [nt_fathom_meeting('RECA', 'Internal retro', nt_iso('-1 day'), ['calendar_invitees' => [], 'action_items' => []])]], 'raw' => '']; };
    try {
      $id = Notetakers::save($f['mgr'], 'fathom', 'fathom-key-1234567890abcd', 'Work');
      assert_true(str_starts_with((string) DB::value('SELECT api_key_enc FROM meeting_connections WHERE id=?', [$id]), 'enc:'), 'key stored encrypted');
      $out = Notetakers::syncAll(false, 'fathom');
      assert_true(str_contains($out, 'Fathom user '.$f['mgr'].': OK, 2 new, 1 logged'), $out);
      assert_eq(2, count($calls), 'two pages');
      $t = DB::first("SELECT * FROM meeting_transcripts WHERE external_id='fathom:RECB'");
      assert_eq('fathom', $t['source']); assert_eq('fathom', $t['tool']); assert_eq($f['mgr'], (int) $t['owner_id']); assert_eq('linked', $t['status']); assert_eq($f['p'], (int) $t['project_id'], 'client contact + project in the title');
      assert_eq('to_sort', DB::value("SELECT status FROM meeting_transcripts WHERE external_id='fathom:RECA'"));
      $c = DB::find('meeting_connections', $id);
      assert_eq('ok', $c['state']); assert_true($c['synced_until'] !== null && $c['last_sync_at'] !== null);
      assert_true(str_contains(Notetakers::syncAll(false, 'fathom'), 'synced recently') && count($calls) === 2, 'minimum interval');
      $out = Notetakers::syncAll(true, 'fathom');
      assert_true(str_contains($out, 'OK, 0 new, 2 already here'), 'deduped by external id: '.$out);
      assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM meeting_transcripts WHERE external_id='fathom:RECB'"), 'one record');
      assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM client_activities WHERE project_id=?', [$f['p']]), 'one log'); }
    finally { Fathom::$transport = null; DB::delete('meeting_connections', 'user_id=?', [$f['mgr']]); } },

  'tl;dv sync with a fake transport: x-api-key, list pages stop at older meetings, transcript + notes per new meeting, processing ones skipped, no detail calls for known ones' => function () {
    $f = nt_fx(); $calls = [];
    Tldv::$transport = static function (string $url, array $h, ?array $body) use (&$calls): array {
      $calls[] = $path = (string) parse_url($url, PHP_URL_PATH);
      assert_true($h === ['x-api-key: tldv-key-abcdef1234567890'] && $body === null, 'GET with the key header');
      parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
      if ($path === '/v1alpha1/meetings') {
        assert_eq('1', $q['page'] ?? null, 'stops after the page with older meetings');
        return ['code' => 200, 'json' => ['page' => 1, 'pages' => 3, 'total' => 120, 'pageSize' => 50, 'results' => [
          ['id' => 'tl1', 'name' => 'Lumora Webshop launch plan', 'happenedAt' => nt_iso('-3 hours'), 'duration' => 2400, 'organizer' => ['name' => 'Nora Ntunit', 'email' => 'nora@ntunit.test'], 'invitees' => [['name' => 'Lena Lumora', 'email' => 'lena@lumora.example']]],
          ['id' => 'tl2', 'name' => 'Still processing', 'happenedAt' => nt_iso('-1 hour')],
          ['id' => 'tl0', 'name' => 'Ancient call', 'happenedAt' => nt_iso('-60 days')]]], 'raw' => '']; }
      if ($path === '/v1alpha1/meetings/tl1/transcript') { return ['code' => 200, 'json' => ['id' => 'tr1', 'meetingId' => 'tl1', 'data' => [['speaker' => 'Lena Lumora', 'text' => 'Launch on the first of the month.', 'startTime' => 1], ['speaker' => 'Nora Ntunit', 'text' => 'Agreed, staging is ready.', 'startTime' => 6]]], 'raw' => '']; }
      if ($path === '/v1alpha1/meetings/tl1/notes') { return ['code' => 200, 'json' => ['meetingId' => 'tl1', 'markdownContent' => "- Launch date agreed\n- Staging ready"], 'raw' => '']; }
      if (str_starts_with($path, '/v1alpha1/meetings/tl2/')) { return ['code' => 404, 'json' => ['message' => 'Transcript not found'], 'raw' => '']; }
      throw new RuntimeException('unexpected '.$url); };
    try {
      Notetakers::save($f['other'], 'tldv', 'tldv-key-abcdef1234567890');
      $out = Notetakers::syncAll(false, 'tldv');
      assert_true(str_contains($out, 'tl;dv user '.$f['other'].': OK, 1 new'), $out);
      assert_eq(['/v1alpha1/meetings', '/v1alpha1/meetings/tl1/transcript', '/v1alpha1/meetings/tl1/notes', '/v1alpha1/meetings/tl2/transcript', '/v1alpha1/meetings/tl2/notes'], $calls, 'one list page, details of new meetings only');
      $t = DB::first("SELECT * FROM meeting_transcripts WHERE external_id='tldv:tl1'");
      assert_eq('Lumora Webshop launch plan', $t['title']); assert_eq(40, (int) $t['duration_min']); assert_eq('tldv', $t['source']); assert_eq($f['other'], (int) $t['owner_id']);
      assert_true(str_contains($t['transcript'], 'Lena Lumora: Launch on the first of the month.') && str_contains((string) $t['source_summary'], 'Launch date agreed'), 'transcript + notes');
      assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM meeting_transcripts WHERE external_id IN ('tldv:tl2','tldv:tl0')"), 'processing and old meetings skipped');
      $calls = [];
      $out = Notetakers::syncAll(true, 'tldv');
      assert_true(str_contains($out, 'OK, 0 new, 1 already here'), $out);
      assert_eq(['/v1alpha1/meetings', '/v1alpha1/meetings/tl2/transcript', '/v1alpha1/meetings/tl2/notes'], $calls, 'known meeting not fetched again'); }
    finally { Tldv::$transport = null; DB::delete('meeting_connections', 'user_id=?', [$f['other']]); } },

  'back-off: 429 waits, 5xx backs off exponentially, a rejected key stops syncing and tells the owner; saving the key again resets it' => function () {
    $f = nt_fx(); $code = 429; $calls = 0;
    Fathom::$transport = static function () use (&$code, &$calls): array { $calls++; return ['code' => $code, 'json' => ['message' => 'nope'], 'raw' => '']; };
    try {
      $id = Notetakers::save($f['mgr'], 'fathom', 'fathom-key-backoff-123456');
      assert_true(str_contains(Notetakers::syncAll(true, 'fathom'), 'rate limiting'));
      $c = DB::find('meeting_connections', $id);
      assert_eq('rate', $c['state']); assert_true(strtotime($c['backoff_until']) > time() + 1500, '30 minutes');
      assert_true(str_contains(Notetakers::syncAll(true, 'fathom'), 'waiting after rate limit') && $calls === 1, 'no request while waiting');
      DB::update('meeting_connections', ['backoff_until' => null], 'id=?', [$id]); $code = 503;
      assert_true(str_contains(Notetakers::syncAll(true, 'fathom'), 'temporarily unavailable'));
      $c = DB::find('meeting_connections', $id);
      assert_eq('server', $c['state']); assert_eq(2, (int) $c['fail_count']); $b1 = strtotime($c['backoff_until']) - time();
      DB::update('meeting_connections', ['backoff_until' => null], 'id=?', [$id]);
      Notetakers::syncAll(true, 'fathom');
      $b2 = strtotime(DB::value('SELECT backoff_until FROM meeting_connections WHERE id=?', [$id])) - time();
      assert_true($b2 > $b1 + 600, 'longer back-off after another failure');
      DB::update('meeting_connections', ['backoff_until' => null], 'id=?', [$id]); $code = 401;
      assert_true(str_contains(Notetakers::syncAll(true, 'fathom'), 'rejected the API key'));
      $c = DB::find('meeting_connections', $id);
      assert_eq('auth', $c['state']); assert_true(strtotime($c['backoff_until']) > time() + 3600 * 5, 'six hours');
      assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND title='Fathom stopped syncing'", [$f['mgr']]), 'owner told once');
      assert_true(str_contains(Notetakers::syncAll(true, 'fathom'), 'API key was rejected'));
      assert_eq($id, Notetakers::save($f['mgr'], 'fathom', 'fathom-key-backoff-123456'), 'same key: same connection');
      $c = DB::find('meeting_connections', $id);
      assert_true($c['state'] === null && $c['backoff_until'] === null && (int) $c['fail_count'] === 0, 'reset'); }
    finally { Fathom::$transport = null; DB::delete('meeting_connections', 'user_id=?', [$f['mgr']]); } },

  'Connections: several accounts per person, test on connect, only own connections, legacy Fireflies routes, admin overview' => function () {
    $f = nt_fx(); $mode = 'ok';
    Fathom::$transport = static function (string $url, array $h) use (&$mode): array {
      if ($mode === 'auth' || $h[0] === 'X-Api-Key: fathom-bad-key-00000000') { return ['code' => 401, 'json' => ['message' => 'Unauthorized'], 'raw' => '']; }
      return ['code' => 200, 'json' => ['items' => [nt_fathom_meeting('RECZ'.substr(md5($h[0]), 0, 6), 'Some call', nt_iso('-30 days'))], 'next_cursor' => null], 'raw' => '']; };
    try {
      act_as($f['mgr']);
      assert_eq(302, http('POST', '/meetings/connections/fathom', ['api_key' => 'fathom-key-one-1234567890'])->status());
      assert_eq('nora@ntunit.test', DB::value("SELECT label FROM meeting_connections WHERE user_id=? AND provider='fathom'", [$f['mgr']]), 'account name from the API');
      http('POST', '/meetings/connections/fathom', ['api_key' => 'fathom-key-two-1234567890', 'label' => 'Second workspace']);
      http('POST', '/meetings/connections/fathom', ['api_key' => 'fathom-key-one-1234567890']);
      assert_eq(2, (int) DB::value("SELECT COUNT(*) FROM meeting_connections WHERE user_id=? AND provider='fathom'", [$f['mgr']]), 'two accounts, the same key not added twice');
      http('POST', '/meetings/connections/fathom', ['api_key' => 'fathom-bad-key-00000000']);
      assert_eq(2, (int) DB::value("SELECT COUNT(*) FROM meeting_connections WHERE user_id=? AND provider='fathom'", [$f['mgr']]), 'rejected key not saved');
      assert_eq(404, http('POST', '/meetings/connections/otter', ['api_key' => 'whatever-key-1234567890'])->status(), 'unknown provider');
      $b = (string) http('GET', '/meetings?tab=connections')->body();
      assert_true(str_contains($b, 'Second workspace') && str_contains($b, 'tl;dv') && str_contains($b, 'Fireflies') && str_contains($b, 'Settings › API Access'), 'cards with hints');
      $id = (int) DB::value("SELECT id FROM meeting_connections WHERE user_id=? AND label='Second workspace'", [$f['mgr']]);
      assert_eq(302, http('POST', '/meetings/connection/'.$id.'/fetch')->status());
      assert_true(DB::value('SELECT last_sync_at FROM meeting_connections WHERE id=?', [$id]) !== null, 'fetched now');
      assert_eq(302, http('POST', '/meetings/connection/'.$id.'/test')->status());
      act_as($f['other']);
      assert_eq(404, http('POST', '/meetings/connection/'.$id.'/delete')->status(), 'not their connection');
      assert_eq(404, http('POST', '/meetings/connection/'.$id.'/fetch')->status());
      assert_true(!str_contains((string) http('GET', '/meetings?tab=connections')->body(), 'Second workspace'), 'others do not see it');
      act_as($f['mgr']);
      $mode = 'auth';
      http('POST', '/meetings/connection/'.$id.'/test');
      assert_eq('auth', DB::value('SELECT state FROM meeting_connections WHERE id=?', [$id]), 'test marks a rejected key');
      act_as($GLOBALS['ADMIN_ID']);
      $s = (string) http('GET', '/admin/settings/meetings')->body();
      assert_true(str_contains($s, 'Connected note-takers') && str_contains($s, '<b>Fathom</b>: 1 person (2 accounts)') && str_contains($s, 'name="s[meetings.tldv_key]"'), 'admin overview and company keys');
      act_as($f['mgr']);
      assert_eq(302, http('POST', '/meetings/connection/'.$id.'/delete')->status());
      assert_eq(302, http('POST', '/meetings/connections/fathom/delete')->status(), 'legacy-style delete of all accounts');
      assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM meeting_connections WHERE user_id=? AND provider='fathom'", [$f['mgr']])); }
    finally { Fathom::$transport = null; DB::delete('meeting_connections', 'user_id IN (?,?)', [$f['mgr'], $f['other']]); } },
];
