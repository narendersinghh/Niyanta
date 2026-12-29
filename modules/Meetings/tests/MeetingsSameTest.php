<?php
/** One meeting, one record: several people of a meeting use their own calendar and their own note-taker. Video link, time, title, people and wording; what must stay two meetings; access for everyone who recorded it. No network. */
use Core\{Crypto, DB, Features, Settings};
use Modules\Meetings\Services\{Fathom, Fireflies, GoogleCalendar, MeetingAccess, MeetingService, Notetakers, Same, Tldv, Upcoming};

function sm_fx(): array {
  static $f = null;
  Features::set('feature:meetings', true); DB::query('DELETE FROM ai_models'); Settings::setMany(['ai.enabled' => '0', 'meetings.auto_create' => '1']);
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $a = make_user('manager', 'asha@smunit.test', ['name' => 'Asha Smunit']); $b = make_user('manager', 'bela@smunit.test', ['name' => 'Bela Smunit']); $x = make_user('manager', 'xeno@smunit.test', ['name' => 'Xeno Smunit']); $l = make_user('manager', 'lead@smunit.test', ['name' => 'Lead Smunit']);
  DB::update('users', ['manager_id' => $l], 'id=?', [$b]);
  $c = DB::insert('clients', ['name' => 'Orla', 'company' => 'Orchidea Foods', 'email' => 'orla@orchidea.example', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  DB::insert('client_managers', ['client_id' => $c, 'user_id' => $b]);
  \Modules\Projects\Services\ProjectAccess::flush(); \Modules\Crm\Services\ClientAccess::flush(); MeetingAccess::flush();
  return $f = compact('a', 'b', 'x', 'l', 'c'); }
function sm_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }

/** What was said, as one tool heard it: every $n-th word differs, so no two tools write the same text. */
function sm_said(string $topic, int $n, string $tag): string {
  $w = [];
  for ($i = 0; $i < 420; $i++) { $w[] = $i % $n === $n - 1 ? $tag.$i : $topic.substr(md5($topic.$i), 0, 5); }
  $o = []; foreach (array_chunk($w, 30) as $i => $c) { $o[] = ($i % 2 ? 'Asha Smunit' : 'Orla Orchid').': '.implode(' ', $c); }
  return implode("\n", $o); }
function sm_doc(string $tool, string $id, string $title, string $at, string $text, array $x = []): array {
  return $x + ['title' => $title, 'meeting_at' => $at, 'duration_min' => 40, 'participants' => [['name' => 'Asha Smunit', 'email' => 'asha@smunit.test'], ['name' => 'Bela Smunit', 'email' => 'bela@smunit.test'], ['name' => 'Orla Orchid', 'email' => 'orla@orchidea.example']],
    'text' => $text, 'summary' => null, 'external_id' => $tool.':'.$id, 'tool' => $tool, 'format' => $tool, 'file_name' => null]; }
function sm_in(array $doc, int $uid): array { return MeetingService::ingest($doc, ['source' => $doc['tool'], 'owner_id' => $uid, 'user' => sm_user($uid), 'auto' => true]); }

return [
  'link keys: the same Meet, Zoom or Teams room in every spelling' => function () {
    foreach (['https://meet.google.com/abc-defg-hij', 'https://meet.google.com/abc-defg-hij?authuser=1', 'abc-defg-hij', 'http://MEET.google.com/abc-defg-hij#x'] as $l) { assert_eq('meet:abcdefghij', Same::link($l), $l); }
    assert_eq('zoom:82345678901', Same::link('https://us02web.zoom.us/j/82345678901?pwd=x')); assert_eq('zoom:82345678901', Same::link('https://zoom.us/wc/join/82345678901'));
    assert_true(Same::link('https://teams.microsoft.com/l/meetup-join/19%3ameeting_A/0?context=1') === Same::link('https://teams.microsoft.com/l/meetup-join/19:meeting_A/0'), 'Teams');
    foreach ([null, '', 'Office, 2nd floor', 'https://example.com/', []] as $l) { assert_eq(null, Same::link($l)); }
    assert_eq('https://meet.google.com/abc-defg-hij', Fireflies::toDoc(['id' => 'x', 'meeting_link' => 'https://meet.google.com/abc-defg-hij'])['link']);
    assert_eq('abc-defg-hij', Tldv::toDoc(['id' => 'x', 'extraProperties' => ['conferenceId' => 'abc-defg-hij']])['link']); assert_eq(null, Tldv::toDoc(['id' => 'x'])['link']); },

  'three note-takers, three people: one record, everyone keeps access, all references are remembered' => function () {
    $f = sm_fx();
    $r = sm_in(sm_doc('fathom', 'S1', 'Autumn menu tasting plan', '2026-11-03 10:02:00', sm_said('menu', 5, 'fa')), $f['a']);
    assert_true(!$r['duplicate']); assert_eq('to_sort', $r['status'], 'the first person does not know the client');
    $s = sm_in(sm_doc('fireflies', 'S2', 'Autumn menu tasting plan', '2026-11-03 10:00:00', sm_said('menu', 6, 'fi'), ['duration_min' => 44]), $f['b']);
    assert_true($s['duplicate'] && $s['id'] === $r['id'], 'other tool, other words, same meeting');
    assert_eq('linked', $s['status'], 'the copy of the colleague who knows the client sorts it'); assert_eq($f['c'], (int) $s['client_id']);
    $t = sm_in(sm_doc('tldv', 'S3', 'Meet – abc-defg-hij', '2026-11-03 10:06:00', sm_said('menu', 4, 'tl'), ['duration_min' => 31]), $f['x']);
    assert_true($t['duplicate'] && $t['id'] === $r['id'], 'a title that says nothing');
    foreach (['a', 'b', 'x'] as $k) { $u = sm_user($f[$k]); $row = DB::find('meeting_transcripts', $r['id']); [$w, $p] = MeetingAccess::scope($u, 'mt'); assert_true(MeetingAccess::canSee($u, $row) && MeetingAccess::canEdit($u, $row) && DB::value("SELECT 1 FROM meeting_transcripts mt WHERE mt.id=? AND $w", [$r['id'], ...$p]), 'access of '.$k); }
    $lead = sm_user($f['l']); [$w, $p] = MeetingAccess::scope($lead, 'mt'); assert_true(MeetingAccess::canSee($lead, DB::find('meeting_transcripts', $r['id'])) && DB::value("SELECT 1 FROM meeting_transcripts mt WHERE mt.id=? AND $w", [$r['id'], ...$p]), 'the lead of someone who recorded it');
    assert_eq(['fathom:S1' => $r['id'], 'fireflies:S2' => $r['id'], 'tldv:S3' => $r['id']], Same::known(['fathom:S1', 'fireflies:S2', 'tldv:S3', 'tldv:S4']), 'the next sync skips every copy');
    assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM client_activities WHERE title='Autumn menu tasting plan'"), 'one log');
    act_as($f['b']); assert_true(str_contains(http('GET', '/meetings/'.$r['id'])->body(), 'Also recorded by'), 'named in the details'); },

  'the video link joins copies whatever title and people say, but not two meetings in the same room' => function () {
    $f = sm_fx(); $l = ['link' => 'https://meet.google.com/kkk-room-one', 'participants' => []];
    $r = sm_in(sm_doc('fireflies', 'L1', 'Weekly', '2026-11-04 10:00:00', sm_said('week', 5, 'fi'), $l), $f['a']);
    $s = sm_in(sm_doc('tldv', 'L2', 'Orchidea catch-up', '2026-11-04 10:05:00', 'Asha Smunit: ganz andere Worte', ['link' => 'kkk-room-one'] + $l), $f['b']);
    assert_true($s['duplicate'] && $s['id'] === $r['id'], 'same link, same time');
    $n = sm_in(sm_doc('fireflies', 'L3', 'Weekly', '2026-11-04 11:00:00', sm_said('later', 5, 'fi'), $l), $f['b']); assert_true(!$n['duplicate'], 'next meeting in the same room');
    $w = sm_in(sm_doc('fireflies', 'L4', 'Weekly', '2026-11-11 10:00:00', sm_said('nextweek', 5, 'fi'), $l), $f['b']); assert_true(!$w['duplicate'], 'the same link a week later');
    assert_true(!MeetingAccess::canSee(sm_user($f['x']), DB::find('meeting_transcripts', $n['id'])), 'no access for others'); },

  'Fathom tells no link: it comes from the own Google Calendar' => function () {
    $f = sm_fx(); $at = date('Y-m-d H:00:00', strtotime('-3 hours'));
    DB::insert('meeting_google_events', ['user_id' => $f['b'], 'event_id' => 'smg1', 'starts_at' => $at, 'ends_at' => date('Y-m-d H:i:s', strtotime($at) + 3600), 'data_enc' => Crypto::encrypt(json_encode(['title' => 'Kitchen talk (Bela)', 'join' => 'https://meet.google.com/ggg-cale-ndr']))]);
    $r = sm_in(sm_doc('fireflies', 'G1', 'Orchidea kitchen', $at, sm_said('kitchen', 5, 'fi'), ['link' => 'https://meet.google.com/ggg-cale-ndr', 'participants' => []]), $f['a']);
    $d = sm_doc('fathom', 'G2', 'Kitchen talk (Bela)', date('Y-m-d H:i:s', strtotime($at) + 240), 'Bela Smunit: short note', ['participants' => []]);
    assert_eq(null, GoogleCalendar::linkAt($f['a'], $at, 'Kitchen talk (Bela)'), 'only the own calendar');
    $s = sm_in($d, $f['b']); assert_true($s['duplicate'] && $s['id'] === $r['id'], 'link from the calendar'); },

  'two meetings stay two: same time and other people, same people and another time, another talk' => function () {
    $f = sm_fx(); $day = '2026-11-05 ';
    $r = sm_in(sm_doc('fathom', 'D1', 'Recipe photo shoot', $day.'10:00:00', sm_said('photo', 5, 'fa')), $f['a']);
    $o = ['participants' => [['name' => 'Kim', 'email' => 'kim@else.example'], ['name' => 'Lou', 'email' => 'lou@else.example']]];
    assert_true(!sm_in(sm_doc('fireflies', 'D2', 'Recipe photo shoot', $day.'10:00:00', sm_said('else', 5, 'fi'), $o), $f['x'])['duplicate'], 'other people');
    assert_true(!sm_in(sm_doc('fireflies', 'D3', 'Stock levels', $day.'10:10:00', sm_said('stock', 5, 'fi')), $f['b'])['duplicate'], 'other title and other words');
    assert_true(!sm_in(sm_doc('fireflies', 'D4', 'Recipe photo shoot', $day.'11:00:00', sm_said('second', 5, 'fi')), $f['b'])['duplicate'], 'right after it');
    assert_true(!sm_in(sm_doc('fireflies', 'D5', 'Recipe photo shoot', '2026-11-06 10:00:00', sm_said('tomorrow', 5, 'fi')), $f['b'])['duplicate'], 'the next day');
    $h = "Asha Smunit: नमस्ते आज हम फोटो की बात करेंगे\nOrla Orchid: ठीक है";
    $s = sm_in(sm_doc('tldv', 'D6', 'Recipe photo shoot', $day.'10:01:00', $h), $f['b']); assert_true($s['duplicate'] && $s['id'] === $r['id'], 'another language, same title, time and people'); },

  'a file or an e-mail opens a colleague\'s record only with proof' => function () {
    $f = sm_fx(); $said = sm_said('secret', 5, 'fa');
    $r = sm_in(sm_doc('fathom', 'P1', 'Contract terms review', '2026-11-09 10:00:00', $said, ['participants' => [['name' => 'Asha Smunit', 'email' => 'asha@smunit.test'], ['name' => 'Orla Orchid', 'email' => 'orla@orchidea.example']]]), $f['a']);
    $x = sm_user($f['x']); $up = static fn (string $text, int $id) => MeetingService::ingest(['external_id' => null, 'tool' => null] + sm_doc('upload', 'none', 'Contract terms review', '2026-11-09 10:00:00', $text), ['source' => 'upload', 'owner_id' => $id, 'user' => sm_user($id)]);
    $g = $up('Asha Smunit: invented words of someone who was not there', $f['x']);
    assert_true(!$g['duplicate'], 'kept apart'); assert_true(!MeetingAccess::canSee($x, DB::find('meeting_transcripts', $r['id'])), 'no way in by guessing title and time');
    $h = $up($said, $f['x']); assert_true($h['duplicate'] && $h['id'] === $r['id'] && MeetingAccess::canSee($x, DB::find('meeting_transcripts', $r['id'])), 'the words themselves are proof'); },

  'notes join the meeting planned in Niyanta; a second note-taker finds them there' => function () {
    $f = sm_fx();
    $plan = DB::insert('client_activities', ['client_id' => $f['c'], 'type' => 'meeting', 'title' => 'Orchidea spring launch', 'body' => '', 'is_internal' => 0, 'occurred_at' => '2026-11-10 10:00:00', 'meeting_status' => 'scheduled', 'user_id' => $f['b'], 'created_at' => date('Y-m-d H:i:s')]);
    DB::insert('meeting_plans', ['activity_id' => $plan, 'join_url' => 'https://meet.google.com/ppp-lann-edd']); DB::insert('meeting_attendees', ['activity_id' => $plan, 'user_id' => $f['a'], 'created_at' => date('Y-m-d H:i:s')]);
    $r = sm_in(sm_doc('fireflies', 'N1', 'Asha and Orla', '2026-11-10 10:01:00', sm_said('launch', 5, 'fi'), ['link' => 'ppp-lann-edd', 'participants' => []]), $f['a']);
    assert_eq($plan, $r['activity_id'], 'same link');
    $s = sm_in(sm_doc('fathom', 'N2', 'Orchidea spring launch', '2026-11-10 10:03:00', 'Bela Smunit: my own words', ['participants' => []]), $f['b']);
    assert_true($s['duplicate'] && $s['id'] === $r['id'], 'same title as the plan'); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM client_activities WHERE client_id=? AND occurred_at BETWEEN '2026-11-10' AND '2026-11-11'", [$f['c']])); },

  'two members with their own keys: the second sync adds a copy, not a meeting' => function () {
    $f = sm_fx(); $m = ['title' => 'Shared team recording', 'recording_id' => 'SHARED1', 'recording_start_time' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'transcript' => [['speaker' => ['display_name' => 'Asha Smunit'], 'text' => 'Hello all']]];
    Fathom::$transport = static fn () => ['code' => 200, 'json' => ['items' => [$m]], 'raw' => ''];
    try {
      Notetakers::save($f['a'], 'fathom', 'fathom-key-aaaaaaaaaaaaaaaa', 'A'); Notetakers::save($f['b'], 'fathom', 'fathom-key-bbbbbbbbbbbbbbbb', 'B');
      $out = Notetakers::syncAll(true, 'fathom'); assert_true(str_contains($out, '1 new') && str_contains($out, '0 new, 1 already here'), $out);
      $t = DB::first("SELECT * FROM meeting_transcripts WHERE external_id='fathom:SHARED1'"); foreach (['a', 'b'] as $k) { assert_true(MeetingAccess::canSee(sm_user($f[$k]), $t), $k); } }
    finally { Fathom::$transport = null; DB::query('DELETE FROM meeting_connections WHERE user_id IN (?,?)', [$f['a'], $f['b']]); } },

  'own calendar: an event entered twice or planned in Niyanta too shows once' => function () {
    $f = sm_fx(); $at = strtotime('+1 day 10:00'); $d = static fn (int $t) => date('Y-m-d H:i:s', $t);
    Settings::setMany(['meetings.google_client_id' => 'x.apps.googleusercontent.com', 'meetings.google_client_secret' => 's']);
    DB::insert('meeting_google', ['user_id' => $f['x'], 'email' => 'xeno@smunit.test', 'refresh_enc' => Crypto::encrypt('r'), 'state' => 'ok', 'last_sync_at' => $d(time()), 'created_at' => $d(time())]);
    foreach ([['e1', 'Team sync', 0, 'https://meet.google.com/uuu-pcom-ing'], ['e2', 'Sync (Orla)', 300, 'https://meet.google.com/uuu-pcom-ing?authuser=2'], ['e3', 'Solo work', 0, null], ['e4', 'Team sync', 7200, 'https://meet.google.com/uuu-pcom-ing']] as [$id, $title, $off, $j]) {
      DB::insert('meeting_google_events', ['user_id' => $f['x'], 'event_id' => $id, 'starts_at' => $d($at + $off), 'ends_at' => $d($at + $off + 1800), 'data_enc' => Crypto::encrypt(json_encode(['title' => $title, 'join' => $j]))]); }
    act_as($f['x']);
    assert_eq(['Team sync', 'Solo work', 'Team sync'], array_column(Upcoming::withGoogle([], $f['x']), 'title'));
    assert_eq(['Call', 'Solo work', 'Team sync'], array_column(Upcoming::withGoogle([['occurred_at' => $d($at), 'ends_at' => null, 'title' => 'Call', 'join_url' => 'https://meet.google.com/uuu-pcom-ing']], $f['x']), 'title')); },

  'delete: owner or meetings manager only; the log goes only when asked; the next fetch does not bring it back, a person can' => function () {
    $f = sm_fx(); $doc = sm_doc('fireflies', 'DEL1', 'Orchidea menu proof', '2026-11-12 10:00:00', sm_said('proof', 5, 'fi'));
    $r = sm_in($doc, $f['b']); sm_in(sm_doc('fathom', 'DEL2', 'Orchidea menu proof', '2026-11-12 10:01:00', sm_said('proof', 6, 'fa')), $f['a']); assert_true($r['activity_id'] > 0);
    act_as($f['a']); assert_eq(403, http('POST', '/meetings/'.$r['id'].'/delete')->status(), 'a colleague who recorded it too'); assert_true(!str_contains(http('GET', '/meetings/'.$r['id'])->body(), 'id="mt-delete"'));
    act_as($f['b']); $h = http('GET', '/meetings/'.$r['id'])->body(); assert_true(str_contains($h, 'also for Asha Smunit') && str_contains($h, 'name="log"') && str_contains($h, 'Kept until'), 'says who loses it');
    assert_true(str_contains(http('GET', '/meetings?tab=all')->body(), '/meetings/'.$r['id'].'/delete'), 'in the list');
    http('POST', '/meetings/'.$r['id'].'/delete'); assert_eq(null, DB::find('meeting_transcripts', $r['id'])); assert_true(DB::find('client_activities', $r['activity_id']) !== null, 'the log stays');
    assert_eq(['fathom:DEL2' => 0, 'fireflies:DEL1' => 0], (static function ($k) { ksort($k); return $k; })(Same::known(['fireflies:DEL1', 'fathom:DEL2'])), 'skipped by the next fetch');
    try { sm_in(['external_id' => null] + $doc, $f['b']); assert_true(false, 'came back'); } catch (\InvalidArgumentException $e) { assert_true(str_contains($e->getMessage(), 'deleted')); }
    $n = MeetingService::ingest($doc, ['source' => 'upload', 'owner_id' => $f['b'], 'user' => sm_user($f['b']), 'client_id' => $f['c'], 'confirmed' => true]); assert_true(!$n['duplicate'] && $n['activity_id'] > 0, 'added by hand again');
    http('POST', '/meetings/'.$n['id'].'/delete', ['log' => '1']); assert_eq(null, DB::find('client_activities', $n['activity_id']), 'with its log entry'); },

  'dismissed meetings are deleted after 30 days, unless they were put back' => function () {
    $f = sm_fx(); $o = ['participants' => []]; $ids = []; foreach (['old', 'new', 'back'] as $i => $k) { $ids[$k] = sm_in(sm_doc('tldv', 'Z'.$i, 'Nothing for a client '.$k, '2026-11-1'.(3 + $i).' 09:00:00', 'Note: '.$k, $o), $f['a'])['id']; }
    act_as($f['a']); foreach (['old', 'new', 'back', 'back'] as $k) { DB::update('users', ['status' => 'active'], 'id=?', [$f['a']]); http('POST', '/meetings/'.$ids[$k].'/dismiss'); }
    assert_eq(null, DB::value('SELECT dismissed_at FROM meeting_transcripts WHERE id=?', [$ids['back']])); assert_true(DB::value('SELECT dismissed_at FROM meeting_transcripts WHERE id=?', [$ids['new']]) !== null);
    assert_true(str_contains(http('GET', '/meetings?tab=all&state=dismissed')->body(), 'Dismissed · deleted '), 'the list says when');
    DB::update('meeting_transcripts', ['dismissed_at' => date('Y-m-d H:i:s', strtotime('-31 days'))], 'id=?', [$ids['old']]);
    assert_true(str_contains(MeetingService::retention(), 'deleted 1 dismissed')); assert_eq([$ids['new'], $ids['back']], array_map('intval', DB::column('SELECT id FROM meeting_transcripts WHERE id IN (?,?,?) ORDER BY id', array_values($ids)))); },

  'planned meetings: deleted from their page; internal ones go with the keep time, client ones stay in the log' => function () {
    $f = sm_fx(); $new = static fn (string $t, string $at, ?int $c) => DB::insert('client_activities', ['client_id' => $c, 'type' => 'meeting', 'title' => $t, 'body' => '', 'is_internal' => 0, 'occurred_at' => $at, 'meeting_status' => 'scheduled', 'user_id' => $f['b'], 'created_at' => $at]);
    $soon = $new('Soon', date('Y-m-d H:i:s', strtotime('+2 days')), $f['c']); DB::insert('meeting_attendees', ['activity_id' => $soon, 'user_id' => $f['a'], 'created_at' => date('Y-m-d H:i:s')]);
    act_as($f['a']); assert_eq(403, http('POST', '/meetings/event/'.$soon.'/delete')->status(), 'guests cannot');
    act_as($f['b']); assert_true(str_contains(http('GET', '/meetings/event/'.$soon)->body(), '/meetings/event/'.$soon.'/delete')); http('POST', '/meetings/event/'.$soon.'/delete'); assert_eq(null, DB::find('client_activities', $soon));
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND title LIKE '%Soon%'", [$f['a']]), 'guests hear about it');
    $old = date('Y-m-d H:i:s', strtotime('-200 days')); $in = $new('Old internal', $old, null); $cl = $new('Old with client', $old, $f['c']);
    MeetingService::retention(); assert_eq(null, DB::find('client_activities', $in)); assert_true(DB::find('client_activities', $cl) !== null); },
];
