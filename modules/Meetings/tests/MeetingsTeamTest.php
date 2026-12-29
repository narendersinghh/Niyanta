<?php
/** Project managers see every meeting of their team (people who report to them at any level, members of the projects they manage), with summary and notes; nobody else does. */
use Core\{DB, Features};
use Modules\Meetings\Services\{MeetingAccess, Schedule};

function mtm_fx(): array {
  static $f = null; Features::set('feature:meetings', true); unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
  if ($f) { MeetingAccess::flush(); return $f; }
  $now = date('Y-m-d H:i:s'); $soon = date('Y-m-d H:i:s', time() + 86400); $n = static fn (string $x) => ['name' => "$x Teamunit"];
  $pm = make_user('manager', 'pm@teamunit.test', $n('Pia')); $other = make_user('manager', 'other@teamunit.test', $n('Otto')); $hr = make_user('hr', 'hr@teamunit.test', $n('Hanna'));
  $lead = make_user('employee', 'lead@teamunit.test', $n('Lea') + ['manager_id' => $pm]); $sub = make_user('employee', 'sub@teamunit.test', $n('Sam') + ['manager_id' => $lead]);
  $member = make_user('employee', 'member@teamunit.test', $n('Mia')); $far = make_user('employee', 'far@teamunit.test', $n('Finn'));
  $p = DB::insert('projects', ['name' => 'Teamunit Site', 'client_id' => null, 'status' => 'active', 'manager_id' => $pm, 'created_by' => $pm, 'created_at' => $now, 'updated_at' => $now]);
  foreach ([$pm, $member, $other, $hr] as $x) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $x]); }
  \Modules\Projects\Services\ProjectAccess::flush(); MeetingAccess::flush();
  $t = static fn (int $owner, string $title) => DB::insert('meeting_transcripts', ['owner_id' => $owner, 'source' => 'paste', 'title' => $title, 'status' => 'to_sort', 'summary_status' => 'done', 'summary' => json_encode(['overview' => "Summary of $title", 'decisions' => [], 'client_requests' => [], 'open_questions' => [], 'next_meeting' => '', 'action_items' => []]), 'transcript' => "Words of $title", 'chars' => 20, 'reasons' => '[]', 'participants' => '[]', 'created_at' => $now]);
  $a = static function (int $owner, int $guest, string $title) use ($now, $soon): int { $id = DB::insert('client_activities', ['client_id' => null, 'project_id' => null, 'user_id' => $owner, 'type' => 'meeting', 'title' => $title, 'occurred_at' => $soon, 'meeting_status' => 'scheduled', 'created_at' => $now]); DB::insert('meeting_attendees', ['activity_id' => $id, 'user_id' => $guest, 'created_at' => $now]); return $id; };
  $f = compact('pm', 'other', 'hr', 'lead', 'sub', 'member', 'far'); foreach (['lead', 'sub', 'member', 'far', 'other', 'hr'] as $k) { $f["t_$k"] = $t($f[$k], "Notes $k"); }
  return $f += ['m_guest' => $a($other, $member, 'Team guest plan'), 'm_hr' => $a($hr, $member, 'Private HR plan'), 'm_sub' => $a($sub, $far, 'Own plan of Sam'), 'm_far' => $a($far, $far, 'Far plan')]; }

return [
  'a project manager opens all meetings of the team: reports at any level and members of managed projects' => function () {
    $f = mtm_fx(); act_as($f['pm']); $u = \Core\Auth::user();
    foreach (['lead', 'sub', 'member'] as $k) { $r = http('GET', '/meetings/'.$f["t_$k"]); assert_eq(200, $r->status(), $k); assert_true(str_contains($r->body(), "Summary of Notes $k"), "summary of $k"); }
    foreach (['far', 'other', 'hr'] as $k) { assert_eq(404, http('GET', '/meetings/'.$f["t_$k"])->status(), "$k is not on the team"); }
    [$w, $p] = MeetingAccess::scope($u); $ids = array_map('intval', DB::column("SELECT mt.id FROM meeting_transcripts mt WHERE $w ORDER BY mt.id", $p));
    assert_eq([$f['t_lead'], $f['t_sub'], $f['t_member']], $ids, 'list and single page agree');
    assert_true(MeetingAccess::canEdit($u, DB::find('meeting_transcripts', $f['t_sub'])), 'may sort them'); assert_true(!MeetingAccess::canDelete($u, DB::find('meeting_transcripts', $f['t_sub'])), 'deleting stays with the owner'); },
  'planned meetings of the team are listed too, but not the ones HR or a Super Admin organises' => function () {
    $f = mtm_fx(); act_as($f['pm']); $u = \Core\Auth::user(); $ids = array_map('intval', array_column(Schedule::upcoming($u, null, null, 50), 'id'));
    foreach (['m_guest', 'm_sub'] as $k) { assert_true(in_array($f[$k], $ids, true) && Schedule::canSee($u, Schedule::find($f[$k])), $k); }
    foreach (['m_hr', 'm_far'] as $k) { assert_true(!in_array($f[$k], $ids, true) && !Schedule::canSee($u, Schedule::find($f[$k])), $k); } },
  'one list of meetings: filters by client, project, reviewed or not and who attended; To sort beside it only when needed' => function () {
    $f = mtm_fx(); $now = date('Y-m-d H:i:s'); act_as($GLOBALS['ADMIN_ID']);
    $c = DB::insert('clients', ['name' => 'Fil', 'company' => 'Filter Foods', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]); $c2 = DB::insert('clients', ['name' => 'Oth', 'company' => 'Other Filter Co', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $p = DB::insert('projects', ['name' => 'Filter Shop', 'client_id' => $c, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $act = DB::insert('client_activities', ['client_id' => $c, 'user_id' => $f['pm'], 'type' => 'meeting', 'title' => 'FL invited', 'occurred_at' => $now, 'created_at' => $now]); foreach ([[$f['member'], null], [$f['sub'], 'no']] as [$x, $r]) { DB::insert('meeting_attendees', ['activity_id' => $act, 'user_id' => $x, 'response' => $r, 'created_at' => $now]); }
    DB::insert('meeting_connections', ['user_id' => $f['lead'], 'provider' => 'fathom', 'label' => 'lea.private@mail.test', 'api_key_enc' => 'x', 'created_at' => $now]);
    $t = static fn (string $title, array $v) => DB::insert('meeting_transcripts', $v + ['owner_id' => $f['other'], 'source' => 'paste', 'title' => $title, 'status' => 'linked', 'summary_status' => 'done', 'client_id' => $c, 'participants' => json_encode([['name' => 'Guest', 'email' => 'guest@client.test']]), 'created_at' => $now]);
    $t('FL by mail', ['project_id' => $p, 'participants' => json_encode([['name' => null, 'email' => 'far@teamunit.test'], ['name' => 'Guest', 'email' => 'guest@client.test']])]);
    $t('FL by alias', ['reviewed_at' => $now, 'participants' => json_encode([['name' => 'L', 'email' => 'Lea.Private@mail.test']])]); $t('FL by name', ['client_id' => $c2, 'participants' => json_encode([['name' => 'Finn Teamunit', 'email' => null]])]);
    $t('FL invited', ['activity_id' => $act]); $t('FL recorded', ['source' => 'fireflies']); $t('FL off', ['status' => 'dismissed']); $t('FL sorting', ['status' => 'to_sort', 'client_id' => null]);
    $see = static function (string $q): array { $b = (string) http('GET', '/meetings?'.$q)->body(); preg_match_all('~<b>(FL [a-z ]+)</b>~', $b, $m); sort($m[1]); return $m[1]; };
    assert_eq(['FL by alias', 'FL by mail', 'FL by name', 'FL invited', 'FL off', 'FL recorded'], $see('tab=all&q=FL'));
    assert_eq(['FL by mail', 'FL by name', 'FL invited', 'FL recorded'], $see('tab=all&q=FL&state=new')); assert_eq(['FL by alias'], $see('tab=all&q=FL&state=done')); assert_eq(['FL off'], $see('tab=all&q=FL&state=dismissed'));
    assert_eq(['FL by name'], $see('tab=all&client='.$c2)); assert_eq(['FL by mail'], $see('tab=all&project='.$p)); assert_eq(['FL by name'], $see('tab=all&client='.$c2.'&project='.$p), 'the project of another client is dropped');
    foreach (['far' => ['FL by mail', 'FL by name'], 'lead' => ['FL by alias'], 'member' => ['FL invited'], 'pm' => ['FL invited'], 'sub' => [], 'other' => ['FL recorded']] as $k => $want) { assert_eq($want, $see('tab=all&q=FL&person='.$f[$k]), $k); }
    $b = (string) http('GET', '/meetings?tab=all&q=FL')->body(); assert_true(str_contains($b, 'id="to-sort"') && str_contains($b, 'FL sorting') && str_contains($b, 'With Finn Teamunit and 1 guest') && str_contains($b, 'With Lea Teamunit') && str_contains($b, 'Not reviewed yet <b>4</b>'));
    $b = (string) http('GET', '/meetings?tab=all&q=FL&client='.$c)->body(); assert_true(!str_contains($b, 'id="to-sort"') && str_contains($b, '>Filter Shop</option>') && str_contains($b, '>Other Filter Co</option>') && str_contains($b, 'Clear filters'));
    $id = (int) DB::value("SELECT id FROM meeting_transcripts WHERE title='FL sorting'"); $_SERVER['HTTP_REFERER'] = 'http://localhost/meetings?tab=all&q=FL&person='.$f['far'].'&evil=1'; $r = http('POST', "/meetings/$id/dismiss"); unset($_SERVER['HTTP_REFERER']);
    $loc = (string) ($r->headers()['Location'] ?? ''); assert_true(str_contains($loc, 'tab=all&q=FL&person='.$f['far']) && !str_contains($loc, 'evil'), 'back to the filtered list: '.$loc); assert_eq('dismissed', DB::value('SELECT status FROM meeting_transcripts WHERE id=?', [$id]));
    foreach (['sort', 'recent'] as $old) { assert_true(str_contains((string) http('GET', '/meetings?tab='.$old)->body(), 'aria-label="Reviewed or not"'), 'older links still open the list'); }
    $b = (string) http('GET', '/meetings?tab=upcoming&person='.$f['far'])->body(); assert_true(str_contains($b, 'Far plan') && str_contains($b, 'Own plan of Sam') && !str_contains($b, 'Team guest plan'));
    /* employees: only their own meetings, and only clients of those in the menu */
    act_as($f['member']); $b = (string) http('GET', '/meetings/my?person='.$f['other'])->body(); assert_true(str_contains($b, 'Team guest plan') && !str_contains($b, 'Private HR plan') && !str_contains($b, 'Other Filter Co') && str_contains($b, 'mt-filters'));
    act_as($f['pm']); assert_true(!str_contains((string) http('GET', '/meetings?tab=all&client='.$c2)->body(), 'Other Filter Co'), 'a client typed into the address is not named');
    DB::query("DELETE FROM meeting_transcripts WHERE title LIKE 'FL %'"); DB::delete('meeting_connections', 'user_id=?', [$f['lead']]); DB::delete('client_activities', 'id=?', [$act]); DB::query("UPDATE clients SET status='inactive' WHERE id IN (?,?)", [$c, $c2]); },
  'the list shows whose meeting it is and filters by person' => function () {
    $f = mtm_fx(); act_as($f['pm']); $b = http('GET', '/meetings?tab=recent')->body(); assert_true(str_contains($b, 'Notes sub') && str_contains($b, 'Sam Teamunit') && str_contains($b, 'name="person"') && !str_contains($b, 'Notes far'));
    $b = http('GET', '/meetings?tab=recent&person='.$f['sub'])->body(); assert_true(str_contains($b, 'Notes sub') && !str_contains($b, 'Notes lead'));
    assert_true(!str_contains(http('GET', '/meetings?tab=recent&person='.$f['far'])->body(), 'Notes far'), 'the filter opens nothing new'); },
  'team members themselves get no extra access' => function () {
    $f = mtm_fx(); foreach (['lead', 'member'] as $k) { act_as($f[$k]); assert_true(!MeetingAccess::canSee(\Core\Auth::user(), DB::find('meeting_transcripts', $f['t_sub'])), $k); }
    act_as($f['other']); assert_eq(404, http('GET', '/meetings/'.$f['t_member'])->status(), 'a member who is not the project manager'); },
];
