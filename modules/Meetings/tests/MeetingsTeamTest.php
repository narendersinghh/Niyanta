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
  'the Recent tab shows whose meeting it is and filters by person' => function () {
    $f = mtm_fx(); act_as($f['pm']); $b = http('GET', '/meetings?tab=recent')->body(); assert_true(str_contains($b, 'Notes sub') && str_contains($b, 'Sam Teamunit') && str_contains($b, 'name="person"') && !str_contains($b, 'Notes far'));
    $b = http('GET', '/meetings?tab=recent&person='.$f['sub'])->body(); assert_true(str_contains($b, 'Notes sub') && !str_contains($b, 'Notes lead'));
    assert_true(!str_contains(http('GET', '/meetings?tab=recent&person='.$f['far'])->body(), 'Notes far'), 'the filter opens nothing new'); },
  'team members themselves get no extra access' => function () {
    $f = mtm_fx(); foreach (['lead', 'member'] as $k) { act_as($f[$k]); assert_true(!MeetingAccess::canSee(\Core\Auth::user(), DB::find('meeting_transcripts', $f['t_sub'])), $k); }
    act_as($f['other']); assert_eq(404, http('GET', '/meetings/'.$f['t_member'])->status(), 'a member who is not the project manager'); },
];
